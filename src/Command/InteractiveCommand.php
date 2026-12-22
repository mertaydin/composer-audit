<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\LiveOutput;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Prompt;
use ComposerAudit\Cli\ScanHeader;
use ComposerAudit\Cli\Text;
use ComposerAudit\Config\Config;
use ComposerAudit\Php\PhpSwitcher;
use ComposerAudit\Process\Process;
use ComposerAudit\Process\ProcessResult;
use ComposerAudit\Process\RunningProcess;
use ComposerAudit\Project\Project;
use ComposerAudit\Project\ProjectFinder;
use ComposerAudit\Report\Report;
use ComposerAudit\Runner\Signals;
use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;

/**
 * run (formerly: interactive mode with no arguments)
 *
 * Projects are processed one by one; for each project:
 *   1. composer audit (asked); if vulnerabilities are found, "run update?"
 *   2. if none are found, an update check (dry-run); if updates are
 *      available, "run update?"
 *   3. if the update succeeded and the project is a git repository: commit
 *      (editable message) and push of the changed composer.json /
 *      composer.lock are offered.
 *
 * Auto answers (--yes, --quiet, no terminal): audit "Y", update "Y" only
 * with --yes, commit/push always "N".
 */
final class InteractiveCommand implements Command
{
    /** Maximum number of package operation lines shown in the update check */
    private const MAX_SHOWN = 10;

    private const OPERATIONS = '/^\s*- (Upgrading|Installing|Removing|Downgrading)/';

    private Output $out;
    private Config $config;
    private Report $report;
    private Prompt $prompt;
    private PhpSwitcher $switcher;
    private bool $assumeYes = false;

    /** Frame and color of the project currently being processed */
    private Frame $frame;
    private string $border = 'cyan';

    /** @var list<array{0: string, 1: string, 2: string}> [project, operation, result] */
    private array $results = [];

    private int $commitOk = 0;
    private int $commitFail = 0;
    private int $pushOk = 0;
    private int $pushFail = 0;

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $this->out = $out;
        $this->config = $config;
        $this->report = $report;
        $this->assumeYes = $args->has('yes');
        $this->prompt = new Prompt($out, $args->has('yes') || $args->has('quiet') || !stream_isatty(STDIN));
        $this->switcher = new PhpSwitcher($config, $out);

        $list = (new ProjectFinder($config))->find($args->only(), $args->has('favorites'));

        foreach ($list->notFound as $name) {
            $out->error("Project not found (no composer.json or no directory): {$name}");
        }

        if ($list->count() === 0) {
            $out->error("No project with a composer.json matching the selection found in {$config->baseDir()}.");
            return 2;
        }

        $mode = match (true) {
            $this->assumeYes         => 'Automatic (--yes: audit + update, no questions)',
            $this->prompt->isAuto()  => 'Automatic (audit + check, no update)',
            default                  => 'Interactive (audit + update)',
        };

        $report->mode = $mode;
        $report->filter = ScanHeader::filter($args);
        $report->projectCount = $list->count();

        Signals::install();

        // ---------------- header ----------------

        if ($out->isTty()) {
            $out->write("\033[H\033[2J");
        }

        $header = new Frame($out);
        ScanHeader::render($header, 'COMPOSER SECURITY AUDIT & UPDATE', $mode, $config, $list, $args, null);
        $header->bottom();

        foreach ($list->missingFavorites as $name) {
            $out->colored('yellow', "  ! Favorite project not found: {$name}");
        }

        // ---------------- projects ----------------

        $total = $list->count();
        $favorites = $list->favoriteCount();
        $previous = null;

        foreach ($list->projects as $n => $p) {

            if ($p->favorite !== $previous) {
                $p->favorite
                    ? $this->banner('magenta', "★ FAVORITE PROJECTS ({$favorites})")
                    : $this->banner('cyan', 'OTHER PROJECTS (' . ($total - $favorites) . ')');
                $previous = $p->favorite;
            }

            $this->switcher->switchTo($p);
            $this->processProject($p, $n + 1, $total);
            $this->switcher->back();
        }

        $out->line();

        $this->printResults();
        $this->printSummary();

        $out->colored('green', "\n✓ All operations completed.\n");

        return 0;
    }

    // ============================================================
    // PROJECT
    // ============================================================

    private function processProject(Project $p, int $index, int $total): void
    {
        $start = microtime(true);

        $this->border = $p->favorite ? 'magenta' : 'cyan';
        $this->frame = new Frame($this->out, $this->border);
        $f = $this->frame;

        $title = ($p->favorite ? '★ ' : '· ') . $p->name;
        $badge = ($p->favorite ? 'FAVORITE  ' : '') . "{$index}/{$total}";

        $this->out->line();
        $f->top();
        $f->leftRight($title, $badge, $this->border);
        $f->middle();
        $f->line("Dir   : {$p->dir}", 'gray');

        if ($this->switcher->active() !== null) {
            $f->line("PHP   : {$this->switcher->active()} (system PHP switched temporarily, then {$this->switcher->restoreTo()})", 'gray');
        } elseif ($p->phpBinary !== null) {
            $f->line("PHP   : {$p->phpBinary} (project_php)", 'gray');
        }

        // ---------------- 1. audit ----------------

        $f->section('1. COMPOSER AUDIT');

        $updateOffered = false;
        $answer = $this->prompt->key($f, 'Run composer audit? (y/n): ', 'Y');

        if ($answer === 'Y') {

            $r = $this->stream($p, 'Audit', 'audit', '--format=plain', '--no-interaction', '--no-ansi');
            $output = $r->stdout;

            // composer audit's exit code depends on the version (before 2.7:
            // number of advisories; 2.7+: 1 = vulnerable, 2 = abandoned, 3 = both).
            // So the result is read from the output text.

            if ($r->timedOut) {
                $f->line('! Audit timed out.', 'yellow');
                $this->result($p, 'AUDIT', 'TIMEOUT');
            } elseif (preg_match('/found [0-9]+ security vulnerability advisor/i', $output)) {
                $f->line('✗ Security advisories found.', 'red');
                $this->result($p, 'AUDIT', 'VULNERABLE');
                $this->offerUpdate($p, '2. COMPOSER UPDATE', 'Update packages because of the security advisories?');
                $updateOffered = true;
            } elseif ($r->exitCode === 0 || stripos($output, 'no security vulnerability') !== false) {
                stripos($output, 'abandoned') !== false
                    ? $f->line('! Abandoned packages reported (no vulnerabilities).', 'yellow')
                    : $f->line('✓ No vulnerabilities found.', 'green');
                $this->result($p, 'AUDIT', 'CLEAN');    // no update is offered for a clean project
            } else {
                $f->line("✗ Audit could not be run (code: {$r->exitCode}).", 'red');
                $this->result($p, 'AUDIT', 'ERROR');
            }

        } elseif ($answer === 'N') {
            $f->line('- Audit skipped.', 'yellow');
            $this->result($p, 'AUDIT', 'SKIPPED');
        } else {
            $f->line('- Invalid choice. Audit skipped.', 'yellow');
            $this->result($p, 'AUDIT', 'SKIPPED');
        }

        // ---------------- 2. update check ----------------
        // Not asked again if the audit found vulnerabilities and update was already offered.

        if (!$updateOffered) {
            $this->checkUpdates($p);
        }

        $f->middle();
        $f->leftRight('Project done.', self::duration(microtime(true) - $start), 'gray');
        $f->bottom();
    }

    private function checkUpdates(Project $p): void
    {
        $f = $this->frame;

        $f->section('2. UPDATE CHECK');
        $f->line('Running composer update --dry-run (no files are changed)...', 'gray');

        $r = $this->silent(
            Composer::command($p, $this->out, 'update', '--dry-run', '--no-interaction', '--no-ansi', '--no-scripts'),
            $p->dir,
            'checking for updates',
        );

        if ($r->timedOut) {
            $f->line('! Update check timed out.', 'yellow');
            $this->result($p, 'CHECK', 'TIMEOUT');
            return;
        }

        $lines = preg_split('/\R/', $r->stdout) ?: [];

        if ($r->exitCode !== 0) {
            $f->line("✗ Update check failed (code: {$r->exitCode}). Last lines:", 'red');
            $live = new LiveOutput($f);
            foreach (array_slice(array_filter($lines, static fn ($l) => trim($l) !== ''), -5) as $line) {
                $live->line($line);
            }
            $this->result($p, 'CHECK', 'ERROR');
            return;
        }

        $count = count(preg_grep('/^\s*- Upgrading/', $lines) ?: []);

        if ($count === 0) {
            $f->line('✓ No updates. Packages are up to date.', 'green');
            $this->result($p, 'CHECK', 'UP TO DATE');
            return;
        }

        $f->line("↑ Updates available: {$count} package(s) can be updated.", 'yellow');

        $ops = array_values(preg_grep(self::OPERATIONS, $lines) ?: []);
        $live = new LiveOutput($f);

        foreach (array_slice($ops, 0, self::MAX_SHOWN) as $line) {
            $live->line($line);
        }

        if (count($ops) > self::MAX_SHOWN) {
            $f->line('... and ' . (count($ops) - self::MAX_SHOWN) . ' more line(s)', 'gray');
        }

        $this->result($p, 'CHECK', 'UPDATES AVAILABLE');
        $this->offerUpdate($p);
    }

    private function offerUpdate(Project $p, ?string $section = null, ?string $message = null): void
    {
        $f = $this->frame;

        if ($section !== null) {
            $f->section($section);
        }

        if ($message !== null) {
            $f->line($message, 'white');
        }

        $answer = $this->prompt->key($f, 'Run composer update? (y/n): ', $this->assumeYes ? 'Y' : 'N');

        if ($answer === 'Y') {

            $r = $this->stream($p, 'Composer update', 'update', '--no-interaction', '--no-ansi');

            if ($r->ok()) {
                $f->line('✓ Composer update completed.', 'green');
                $this->result($p, 'UPDATE', 'SUCCESS');
                $this->offerGitCommit($p);
            } elseif ($r->timedOut) {
                $f->line('! Update timed out.', 'yellow');
                $this->result($p, 'UPDATE', 'TIMEOUT');
            } else {
                $f->line('✗ Composer update failed.', 'red');
                $this->result($p, 'UPDATE', 'ERROR');
            }

        } elseif ($answer === 'N') {
            $f->line('- Update skipped.', 'yellow');
            $this->result($p, 'UPDATE', 'SKIPPED');
        } else {
            $f->line('- Invalid choice. Update skipped.', 'yellow');
            $this->result($p, 'UPDATE', 'SKIPPED');
        }
    }

    // ============================================================
    // GIT COMMIT / PUSH
    // Only composer.json and composer.lock are committed; other changes in
    // the project (including staged ones) are left untouched.
    // ============================================================

    private function offerGitCommit(Project $p): void
    {
        if (Process::which('git') === null) {
            return;
        }

        $f = $this->frame;
        $git = static fn (array $args, int $timeout = 30): ProcessResult => Process::run(['git', ...$args], $p->dir, $timeout);

        if (!$git(['rev-parse', '--is-inside-work-tree'])->ok()) {
            $f->line('- Not a git repository, commit not offered.', 'gray');
            return;
        }

        $files = [];

        foreach (['composer.json', 'composer.lock'] as $file) {
            if (trim($git(['status', '--porcelain', '--', $file])->stdout) !== '') {
                $files[] = $file;
            }
        }

        if ($files === []) {
            $f->line('- composer.json / composer.lock unchanged, no commit needed.', 'gray');
            return;
        }

        $f->line('Changed: ' . implode(' ', $files), 'light');

        if ($this->prompt->key($f, "Commit these files? (y/n): ", 'N') !== 'Y') {
            $f->line('- Commit skipped.', 'yellow');
            return;
        }

        $message = $this->prompt->line($f, 'Commit message: ', 'composer update (' . date('Y-m-d') . ')', $this->border);

        $add = $git(['add', '--', ...$files]);
        $commit = $add->ok() ? $git(['commit', '-q', '-m', $message, '--', ...$files]) : $add;

        if (!$commit->ok()) {
            $f->line('✗ Commit failed: ' . ErrorSummary::of($commit->stderr . "\n" . $commit->stdout), 'red');
            $this->result($p, 'COMMIT', 'ERROR');
            $this->commitFail++;
            return;
        }

        $hash = trim($git(['rev-parse', '--short', 'HEAD'])->stdout);
        $f->line("✓ Committed: {$hash} {$message}", 'green');
        $this->result($p, 'COMMIT', 'SUCCESS');
        $this->commitOk++;

        $this->offerGitPush($p);
    }

    private function offerGitPush(Project $p): void
    {
        $f = $this->frame;
        $git = static fn (array $args): ProcessResult => Process::run(['git', ...$args], $p->dir, 30);

        $branch = trim($git(['symbolic-ref', '--quiet', '--short', 'HEAD'])->stdout);

        if ($branch === '') {
            $f->line('- Detached HEAD: push not offered.', 'yellow');
            return;
        }

        $up = $git(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
        $upstream = $up->ok() ? trim($up->stdout) : '';

        if ($upstream !== '') {
            $args = ['push'];
            $target = $upstream;
        } else {
            $remotes = array_values(array_filter(array_map('trim', explode("\n", $git(['remote'])->stdout))));

            if ($remotes === []) {
                $f->line('- No remote configured, push not offered.', 'gray');
                return;
            }

            $remote = in_array('origin', $remotes, true) ? 'origin' : $remotes[0];
            $args = ['push', '-u', $remote, $branch];
            $target = "{$remote}/{$branch}";
            $upstream = "{$target} (new)";
        }

        if ($this->prompt->key($f, "Push? → {$upstream} (y/n): ", 'N') !== 'Y') {
            $f->line('- Push skipped.', 'yellow');
            return;
        }

        // Never hang on a password/credential prompt: fail instead if one is needed.
        $env = [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_SSH_COMMAND'     => (getenv('GIT_SSH_COMMAND') ?: 'ssh') . ' -o BatchMode=yes',
        ];

        $r = $this->silent(['git', ...$args], $p->dir, 'git push', $env);

        if ($r->ok()) {
            $f->line("✓ Pushed: {$branch} → {$target}", 'green');
            $this->result($p, 'PUSH', 'SUCCESS');
            $this->pushOk++;
        } elseif ($r->timedOut) {
            $f->line('! Push timed out.', 'yellow');
            $this->result($p, 'PUSH', 'TIMEOUT');
            $this->pushFail++;
        } else {
            $f->line('✗ Push failed: ' . ErrorSummary::of($r->stdout), 'red');
            $this->result($p, 'PUSH', 'ERROR');
            $this->pushFail++;
        }
    }

    // ============================================================
    // COMMAND EXECUTION
    // ============================================================

    /** Runs a composer command and shows its output live inside the frame. */
    private function stream(Project $p, string $label, string ...$args): ProcessResult
    {
        $f = $this->frame;
        $start = microtime(true);

        $f->line("Starting {$label}... (max {$this->config->timeout()}s)", 'gray');
        $f->line(str_repeat('─', 40), 'gray');

        $proc = RunningProcess::start(
            Composer::command($p, $this->out, ...$args),
            $p->dir,
            $this->config->timeout(),
            null,
            null,
            true,   // 2>&1: keep output order
        );

        $live = new LiveOutput($f);
        $shown = 0;

        while (true) {

            if (Signals::interrupted()) {
                $proc->terminate();
                Signals::exitCancelled($this->out);
            }

            $read = $proc->streams();

            if ($read !== []) {
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
                    $proc->read();
                }
            } else {
                usleep(100_000);
            }

            $done = $proc->poll();

            $output = $proc->output();
            $live->feed(substr($output, $shown));
            $shown = strlen($output);

            if ($done) {
                break;
            }
        }

        $live->flush();

        if ($live->hiddenDeprecations > 0) {
            $f->line("({$live->hiddenDeprecations} composer deprecation notices hidden; permanent fix:", 'gray');
            $f->line(' sudo composer self-update)', 'gray');
        }

        $f->line(str_repeat('─', 40), 'gray');
        $f->line('Time: ' . self::duration(microtime(true) - $start), 'gray');

        return $proc->result();
    }

    /**
     * Runs a command without showing its output (stdout + stderr returned together);
     * a progress line is shown on the terminal.
     *
     * @param list<string> $command
     * @param array<string, string>|null $env
     */
    private function silent(array $command, string $cwd, string $label, ?array $env = null): ProcessResult
    {
        $proc = RunningProcess::start($command, $cwd, $this->config->timeout(), $env, null, true);
        $frames = ['|', '/', '-', '\\'];
        $tick = 0;

        while (true) {

            if (Signals::interrupted()) {
                $proc->terminate();
                Signals::exitCancelled($this->out);
            }

            if ($this->out->isTty()) {
                $this->out->write(sprintf(
                    "\r\033[K%s  %s %s %s%ds%s",
                    $this->out->c('yellow'),
                    $frames[$tick++ % 4],
                    $label,
                    $this->out->c('gray'),
                    (int) $proc->seconds(),
                    $this->out->c('reset'),
                ));
            }

            $read = $proc->streams();

            if ($read !== []) {
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 150_000) > 0) {
                    $proc->read();
                }
            } else {
                usleep(150_000);
            }

            if ($proc->poll()) {
                break;
            }
        }

        if ($this->out->isTty()) {
            $this->out->write("\r\033[K");
        }

        return $proc->result();
    }

    // ============================================================
    // RESULTS
    // ============================================================

    private function result(Project $p, string $operation, string $status): void
    {
        $this->results[] = [$p->name, $operation, $status];
    }

    private function printResults(): void
    {
        $f = new Frame($this->out);

        $f->header('AUDIT / UPDATE RESULTS');
        $f->row([['gray', 28, 'PROJECT'], ['gray', 12, 'OPERATION'], ['gray', 30, 'RESULT']]);
        $f->thin();

        if ($this->results === []) {
            $f->line('No entries.', 'gray');
        }

        foreach ($this->results as [$project, $operation, $status]) {

            [$icon, $color] = match ($status) {
                'CLEAN', 'SUCCESS', 'UP TO DATE' => ['✓', 'green'],
                'VULNERABLE', 'ERROR'            => ['✗', 'red'],
                'UPDATES AVAILABLE'              => ['↑', 'yellow'],
                'TIMEOUT'                        => ['!', 'yellow'],
                default                          => ['-', 'yellow'],
            };

            $f->row([['white', 28, $project], ['light', 12, $operation], [$color, 30, "{$icon} {$status}"]]);

            $this->report->add($project, $operation, $status);
        }

        $f->bottom();
    }

    private function printSummary(): void
    {
        $count = function (string $operation, ?string $status = null): int {
            return count(array_filter(
                $this->results,
                static fn (array $r) => ($r[1] === $operation || $operation === '*')
                    && ($status === null || $r[2] === $status)
            ));
        };

        $f = new Frame($this->out);

        $summary = function (string $color, string $label, int $value, int $total) use ($f): void {
            $f->summary($color, $label, $value, $total);
            $this->report->summary($label, $value, $total);
        };

        $audit = $count('AUDIT');
        $check = $count('CHECK');
        $update = $count('UPDATE');
        $all = count($this->results);
        $warnings = $count('AUDIT', 'VULNERABLE');

        $f->header('SUMMARY');

        $summary('green', 'Clean projects', $count('AUDIT', 'CLEAN'), $audit);
        $summary('red', 'Vulnerable', $warnings, $audit);
        if ($count('AUDIT', 'ERROR') > 0) {
            $summary('red', 'Audit errors', $count('AUDIT', 'ERROR'), $audit);
        }

        $f->thin();
        $summary('green', 'Packages up to date', $count('CHECK', 'UP TO DATE'), $check);
        $summary('yellow', 'Updates pending', $count('CHECK', 'UPDATES AVAILABLE'), $check);
        if ($count('CHECK', 'ERROR') > 0) {
            $summary('red', 'Check errors', $count('CHECK', 'ERROR'), $check);
        }

        $f->thin();
        $summary('green', 'Successful updates', $count('UPDATE', 'SUCCESS'), $update);
        $summary('red', 'Failed updates', $count('UPDATE', 'ERROR'), $update);

        $commits = $this->commitOk + $this->commitFail;
        $pushes = $this->pushOk + $this->pushFail;

        if ($commits > 0) {
            $f->thin();
            $summary('green', 'Commits made', $this->commitOk, $commits);
            if ($this->commitFail > 0) {
                $summary('red', 'Commit errors', $this->commitFail, $commits);
            }
            if ($pushes > 0) {
                $summary('green', 'Pushes made', $this->pushOk, $pushes);
            }
            if ($this->pushFail > 0) {
                $summary('red', 'Push errors', $this->pushFail, $pushes);
            }
        }

        $f->thin();
        $summary('yellow', 'Skipped operations', $count('*', 'SKIPPED'), $all);
        $summary('yellow', 'Timeouts', $count('*', 'TIMEOUT'), $all);

        $f->middle();
        $f->line('Total time: ' . $this->report->duration(), 'gray');
        $f->bottom();

        $this->report->alert($warnings, "vulnerabilities in {$warnings} project(s)");
    }

    // ============================================================

    /** Frameless section banner: ━━ TITLE ━━━━━━ */
    private function banner(string $color, string $title): void
    {
        $o = $this->out;
        $fill = max(2, Frame::WIDTH - Text::width($title));

        $o->line();
        $o->line($o->c($color) . '━━ ' . $o->c('white') . $title . ' ' . $o->c($color) . str_repeat('━', $fill) . $o->c('reset'));
    }

    private static function duration(float $seconds): string
    {
        $s = (int) round($seconds);

        return $s >= 60 ? intdiv($s, 60) . 'm ' . ($s % 60) . 's' : "{$s}s";
    }
}
