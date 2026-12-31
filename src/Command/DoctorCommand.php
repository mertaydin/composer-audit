<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\AuditState;
use ComposerAudit\Audit\Severity;
use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Text;
use ComposerAudit\Config\Config;
use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Notify\MailConfig;
use ComposerAudit\Notify\Webhook;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\RunLog;
use ComposerAudit\Tools\Scanners;
use ComposerAudit\Process\Process;
use ComposerAudit\Project\ProjectFinder;

/**
 * Installation and configuration check. Changes nothing.
 * ✓ ok, ! warning (works but incomplete), ✗ error (does not work) → exit code 1.
 */
final class DoctorCommand implements Command
{
    private Frame $frame;
    private int $errors = 0;
    private int $warnings = 0;
    private bool $firstSection = true;
    private int $pythonProjects = 0;
    private int $goProjects = 0;

    public function __construct(private string $version)
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $this->frame = new Frame($out);
        $this->frame->header('COMPOSER-AUDIT DOCTOR', "version {$this->version}");

        $this->checkPhp();
        $this->checkConfig($config);
        $this->checkProjects($config);
        $composer = $this->checkComposer($config);
        $this->checkProjectPhp($config, $composer);
        $this->checkTools();
        $this->checkPhpSwitch($config);
        $this->checkMail();
        $this->checkAdvisoryFilters($config);
        $this->checkLaravelCalendar($config);
        $this->checkSchedule();
        $this->checkTerminal();

        $this->frame->middle();

        if ($this->errors > 0) {
            $this->frame->line("✗ {$this->errors} errors, {$this->warnings} warnings", 'red');
        } elseif ($this->warnings > 0) {
            $this->frame->line("! {$this->warnings} warnings (the tool still works)", 'yellow');
        } else {
            $this->frame->line('✓ Everything is ready.', 'green');
        }

        $this->frame->bottom();

        return $this->errors > 0 ? 1 : 0;
    }

    // ------------------------------------------------------------

    private function checkPhp(): void
    {
        $this->section('PHP');
        $this->ok('Version', PHP_VERSION . ' (' . PHP_BINARY . ')');
    }

    private function checkConfig(Config $config): void
    {
        $this->section('Configuration');

        if ($config->files === []) {
            $this->info('Config file', 'none, using defaults (' . Config::userFile() . ')');
        }

        foreach ($config->files as $file) {
            $this->ok('Loaded', $file);
        }

        $this->info('Parallel jobs', (string) $config->jobs());
        $this->info('Timeout', $config->timeout() . 's per command');
    }

    private function checkProjects(Config $config): void
    {
        $this->section('Projects');

        $base = $config->baseDir();

        if (!is_dir($base)) {
            $this->fail('base_dir', "directory not found: {$base}");
            return;
        }

        $list = (new ProjectFinder($config, ['requirements.txt', 'go.mod']))->find();

        if ($list->count() === 0) {
            $this->fail('base_dir', "no project with a composer.json, requirements.txt or go.mod in {$base}");
        } else {
            $this->ok('base_dir', "{$base}  ({$list->count()} projects, ★ {$list->favoriteCount()} favorites)");
        }

        foreach ($list->projects as $p) {
            $this->pythonProjects += $p->hasRequirements() ? 1 : 0;
            $this->goProjects += $p->hasGoMod() ? 1 : 0;
        }

        if ($this->pythonProjects + $this->goProjects > 0) {
            $this->info('Other languages', "{$this->pythonProjects} Python (requirements.txt), {$this->goProjects} Go (go.mod)");
        }

        foreach ($list->missingFavorites as $name) {
            $this->warn('Favorite', "not found: {$name}");
        }
    }

    /** @return string|null path to composer */
    private function checkComposer(Config $config): ?string
    {
        $this->section('Composer');

        $path = Process::which('composer');

        if ($path === null) {
            $this->fail('composer', 'not in PATH');
            return null;
        }

        $r = Process::run([$path, '--version', '--no-ansi'], null, 30, ['COMPOSER_NO_INTERACTION' => '1']);

        if (!preg_match('/Composer (?:version )?(\d+)\.(\d+)\.(\d+)/', $r->stdout . $r->stderr, $m)) {
            $this->fail('composer', "could not read version ({$path})");
            return $path;
        }

        $version = "{$m[1]}.{$m[2]}.{$m[3]}";

        if (version_compare($version, '2.4.0', '<')) {
            $this->fail('composer', "{$version} is too old: 'composer audit' requires 2.4 → sudo composer self-update");
        } else {
            $this->ok('composer', "{$version} ({$path})");
        }

        return $path;
    }

    private function checkProjectPhp(Config $config, ?string $composer): void
    {
        $map = $config->projectPhp();

        if ($map === []) {
            return;
        }

        $this->section('Per-project PHP');

        $tested = [];

        foreach (array_keys($map) as $project) {

            $bin = (string) $config->phpBinaryFor($project);

            if (!is_file($bin) || !is_executable($bin)) {
                $this->fail($project, "{$bin} not found");
                continue;
            }

            $this->ok($project, $bin);

            // An old composer prints deprecation notices on a newer PHP; try it once.
            if ($composer !== null && !isset($tested[$bin])) {

                $tested[$bin] = true;

                $r = Process::run([$bin, $composer, '--version', '--no-ansi'], null, 30);

                if (str_contains($r->stdout . $r->stderr, 'Deprecat')) {
                    $this->warn('', "composer prints deprecation notices with {$bin} → sudo composer self-update");
                }
            }
        }
    }

    private function checkTools(): void
    {
        $this->section('Other tools');

        foreach (['npm' => 'npm audit unavailable', 'git' => 'commit/push unavailable'] as $tool => $impact) {
            $path = Process::which($tool);
            $path !== null ? $this->ok($tool, $path) : $this->warn($tool, "not found ({$impact})");
        }

        $scanners = [
            ['pip-audit', Scanners::pipAudit(), $this->pythonProjects, 'Python',
                'pipx install pip-audit  (or: pip install --user pip-audit)'],
            ['govulncheck', Scanners::govulncheck(), $this->goProjects, 'Go',
                'go install golang.org/x/vuln/cmd/govulncheck@latest'],
        ];

        foreach ($scanners as [$tool, $path, $count, $language, $install]) {
            if ($path !== null) {
                $this->ok($tool, $path);
            } elseif ($count > 0) {
                $this->warn($tool, "not found: {$count} {$language} projects are not checked → {$install}");
            } else {
                $this->info($tool, "not found (only needed for {$language} projects)");
            }
        }

        if (Scanners::govulncheck() !== null && Scanners::go() === null) {
            $this->warn('go', 'not found; govulncheck needs the Go toolchain → install Go (go.dev/dl)');
        }
    }

    private function checkPhpSwitch(Config $config): void
    {
        if (!$config->phpSwitch() || $config->projectPhp() === []) {
            return;
        }

        $this->section('System PHP switch (update-alternatives)');

        if (Process::which('update-alternatives') === null) {
            $this->warn('update-alternatives', 'not found; only composer runs with the project PHP');
            return;
        }

        $q = Process::run(['update-alternatives', '--query', 'php'], null, 10);

        if (preg_match('/^Value:\s*(\S+)/m', $q->stdout, $m)) {
            $this->ok('Current php', $m[1]);
        } else {
            $this->warn('Current php', 'could not read (update-alternatives --query php)');
        }

        $s = Process::run(['sudo', '-n', 'true'], null, 10);

        $s->ok()
            ? $this->ok('sudo -n', 'works without a password')
            : $this->warn('sudo -n', 'asks for a password; PHP switch unavailable (only composer runs with the project PHP)');

        $back = $config->phpSwitchBack();

        if ($back === '') {
            $this->info('Switch back', 'automatic (the PHP active before the switch)');
        } else {
            is_executable($back)
                ? $this->ok('Switch back', $back)
                : $this->warn('Switch back', "php_switch_back not found: {$back}");
        }
    }

    private function checkMail(): void
    {
        $this->section('Notifications (--notify, test-email, test-webhook)');

        $file = MailConfig::path();

        if (!is_file($file)) {
            $this->info('mail.conf', "not found ({$file}); --notify works only with --notify-email and sendmail");
        } else {
            $perm = @fileperms($file);
            ($perm !== false && ($perm & 0o077) !== 0)
                ? $this->warn('mail.conf', "readable by others → chmod 600 {$file}")
                : $this->ok('mail.conf', $file);
        }

        $mail = MailConfig::load(null);   // permission warning already shown above
        $this->checkWebhook($mail);

        $to = $mail->get('NOTIFY_EMAIL');
        $to !== '' ? $this->ok('NOTIFY_EMAIL', $to) : $this->info('NOTIFY_EMAIL', 'not set');

        if ($mail->get('SMTP_URL') !== '') {
            Process::which('curl') !== null
                ? $this->ok('SMTP', $mail->get('SMTP_URL') . ' (curl)')
                : $this->fail('SMTP', 'SMTP_URL is set but curl is missing → sudo apt install curl');
            return;
        }

        $sendmail = Process::which('sendmail')
            ?? (is_executable('/usr/sbin/sendmail') ? '/usr/sbin/sendmail' : null)
            ?? (is_executable('/usr/lib/sendmail') ? '/usr/lib/sendmail' : null);

        $sendmail !== null
            ? $this->ok('sendmail', $sendmail)
            : $this->warn('sendmail', 'not found and SMTP_URL is not set; e-mail cannot be sent');
    }

    private function checkWebhook(MailConfig $mail): void
    {
        $hook = new Webhook($mail, new Output(true, false));   // only reads the settings

        if (!$hook->configured() && $hook->invalid() === []) {
            $this->info('WEBHOOK_URL', 'not set');
            return;
        }

        foreach ($hook->targets() as $t) {
            str_starts_with($t['url'], 'https://')
                ? $this->ok('Webhook', $t['format'] . ' → ' . Webhook::mask($t['url']))
                : $this->warn('Webhook', $t['format'] . ' → ' . Webhook::mask($t['url']) . ' (not https: the URL travels unencrypted)');
        }

        foreach ($hook->invalid() as $entry) {
            $this->fail('Webhook', 'not an http(s) URL in WEBHOOK_URL: ' . (strlen($entry) > 24 ? substr($entry, 0, 24) . '…' : $entry));
        }

        if (Process::which('curl') === null) {
            $this->fail('curl', 'WEBHOOK_URL is set but curl is missing → sudo apt install curl');
        }
    }

    private function checkAdvisoryFilters(Config $config): void
    {
        $this->section('Audit filters and --notify-new');

        $min = $config->minSeverity();
        $this->info('min_severity', $min !== '' ? Severity::label($min) . ' (lower severities are muted)' : 'not set (every advisory counts)');

        $ignores = $config->ignores();
        $today = date('Y-m-d');
        $expired = array_filter($ignores, static fn (string $until) => $until !== '' && $until < $today);
        $endless = array_filter($ignores, static fn (string $until) => $until === '');

        if ($ignores === []) {
            $this->info('[ignore]', 'empty');
        } else {
            $this->ok('[ignore]', count($ignores) . ' entries'
                . ($endless !== [] ? ', ' . count($endless) . ' without an end date' : ''));
        }

        foreach ($expired as $id => $until) {
            $this->warn('Expired', "{$id} (until {$until}): counted again; extend or remove it");
        }

        $file = AuditState::file();
        is_file($file)
            ? $this->ok('State file', $file . ' (updated ' . date('d.m.Y H:i', (int) filemtime($file)) . ')')
            : $this->info('State file', 'none yet; written by the first audit --notify-new run');
    }

    private function checkLaravelCalendar(Config $config): void
    {
        $this->section('Support calendars (audit, laravel, php)');

        $builtin = 'built-in list from ' . SupportCalendar::date(SupportCalendar::BUILTIN_CHECKED);

        foreach ([
            ['Laravel', SupportCalendar::LARAVEL, $config->laravelCalendarUrl(), 'laravel_calendar_url'],
            ['PHP', SupportCalendar::PHP, $config->phpCalendarUrl(), 'php_calendar_url'],
        ] as [$name, $product, $url, $key]) {

            $cache = SupportCalendar::readCache($product);

            $url !== ''
                ? $this->info("{$name} source", $url)
                : $this->info("{$name} source", "downloads disabled ({$key} is empty); cache or {$builtin}");

            if ($cache === null) {
                $this->info("{$name} cache", $url !== ''
                    ? "not downloaded yet; the next audit/laravel/php run downloads it ({$builtin} until then)"
                    : "none; using the {$builtin}");
                continue;
            }

            $age = intdiv(time() - $cache['fetched_at'], 86400);
            $text = 'updated ' . SupportCalendar::date(date('Y-m-d', $cache['fetched_at'])) . " ({$age} days ago), "
                . count($cache['releases']) . ' versions';

            if ($url !== '' && time() - $cache['fetched_at'] >= SupportCalendar::CACHE_TTL) {
                $text .= '; refreshed on the next run';
            }

            $this->ok("{$name} cache", $text);
        }
    }

    private function checkSchedule(): void
    {
        $this->section('Scheduled runs (systemd timer)');

        $unit = null;

        foreach (['/usr/lib/systemd/system', '/lib/systemd/system'] as $dir) {
            if (is_file("{$dir}/composer-audit@.timer")) {
                $unit = "{$dir}/composer-audit@.timer";
                break;
            }
        }

        if ($unit === null) {
            $this->info('Timer', 'unit not installed (not running from the package)');
            return;
        }

        $enabled = glob('/etc/systemd/system/timers.target.wants/composer-audit@*.timer') ?: [];

        if ($enabled === []) {
            $user = getenv('USER') ?: 'USER';
            $this->info('Timer', "not enabled; daily run: sudo systemctl enable --now composer-audit@{$user}.timer");
            return;
        }

        foreach ($enabled as $link) {
            $this->ok('Timer', basename($link) . ' enabled (systemctl list-timers \'composer-audit@*\')');
        }

        $digest = glob('/etc/systemd/system/timers.target.wants/composer-audit-digest@*.timer') ?: [];

        if ($digest === []) {
            $user = getenv('USER') ?: 'USER';
            $this->info('Weekly digest', "not enabled; sudo systemctl enable --now composer-audit-digest@{$user}.timer");
        }

        foreach ($digest as $link) {
            $this->ok('Weekly digest', basename($link) . ' enabled (Monday 08:00; composer-audit digest)');
        }
    }

    // ------------------------------------------------------------

    private function checkTerminal(): void
    {
        $this->section('Terminal (status, shell-hook)');

        $log = RunLog::default();
        $run = $log->last()[0] ?? null;

        if ($run === null) {
            $this->info('Last run', 'none recorded yet (every audit run writes a line to the run log)');
        } else {
            $age = time() - (int) strtotime($run['time']);
            $text = date('d.m.Y H:i', (int) strtotime($run['time'])) . ' (' . $run['scope'] . ')';
            $age > 86400
                ? $this->warn('Last run', $text . ', more than a day ago')
                : $this->ok('Last run', $text);
        }

        $rc = (getenv('HOME') ?: '/root') . '/.bashrc';
        $hooked = is_readable($rc) && str_contains((string) file_get_contents($rc), 'composer-audit shell-hook');

        $hooked
            ? $this->ok('Shell hook', "enabled in {$rc}")
            : $this->info('Shell hook', "not enabled; add to ~/.bashrc: eval \"\$(composer-audit shell-hook)\"");
    }

    private function section(string $title): void
    {
        // The header already ends with a separator line
        if (!$this->firstSection) {
            $this->frame->thin();
        }

        $this->firstSection = false;
        $this->frame->line("» {$title}", 'white');
    }

    private function ok(string $label, string $text): void
    {
        $this->item('green', '✓', $label, $text);
    }

    private function warn(string $label, string $text): void
    {
        $this->warnings++;
        $this->item('yellow', '!', $label, $text);
    }

    private function fail(string $label, string $text): void
    {
        $this->errors++;
        $this->item('red', '✗', $label, $text);
    }

    private function info(string $label, string $text): void
    {
        $this->item('gray', '-', $label, $text);
    }

    private const LABEL_WIDTH = 20;

    private function item(string $color, string $icon, string $label, string $text): void
    {
        // Text::pad counts characters (sprintf %-Ns counts bytes and misaligns multibyte text)
        $prefix = $icon . ' ' . Text::pad($label, self::LABEL_WIDTH) . ' ';
        $indent = str_repeat(' ', Text::width($prefix));

        // Text that does not fit wraps, aligned after the label
        foreach (Text::wrap($text, Frame::WIDTH - Text::width($prefix)) ?: [''] as $i => $line) {
            $this->frame->line(($i === 0 ? $prefix : $indent) . $line, $color);
        }
    }
}
