<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\Advisory;
use ComposerAudit\Audit\AdvisoryFilter;
use ComposerAudit\Audit\BlockedUpdate;
use ComposerAudit\Audit\ComposerAudit;
use ComposerAudit\Audit\Json;
use ComposerAudit\Audit\Severity;
use ComposerAudit\Audit\UpdateCheck;
use ComposerAudit\Audit\Version;
use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Prompt;
use ComposerAudit\Config\Config;
use ComposerAudit\Php\PhpSwitcher;
use ComposerAudit\Process\Process;
use ComposerAudit\Process\ProcessResult;
use ComposerAudit\Project\Project;
use ComposerAudit\Project\ProjectFinder;
use ComposerAudit\Report\Report;
use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;

/**
 * fix: finds how to get rid of the composer advisories of each project.
 *
 * For every vulnerable package (after the [ignore] list and min_severity):
 *
 *   update     `composer update PKG --with-all-dependencies` reaches a version
 *              outside every affected range (checked with a dry run)
 *   require    no fixed version fits the constraint in composer.json: raise it
 *              to the first fixed release (`composer require PKG:^X.Y.Z`);
 *              marked "major" when that is a new major version
 *   held back  an indirect dependency that another package keeps on an
 *              affected version (`composer depends PKG` names it)
 *   no fix     no release outside the affected ranges exists yet
 *
 * Without --yes only the plan is shown (nothing is changed); in a terminal
 * each project is asked about. --yes applies updates and same-major
 * requires, then runs composer audit again and the project's "test" script
 * (if composer.json defines one). Major version changes are never applied
 * automatically.
 *
 * npm advisories are not handled (npm audit fix does that).
 *
 * Exit code: 0 = nothing left to fix, 1 = advisories remain, 2 = a check failed.
 */
final class FixCommand implements Command
{
    /** Longer timeout for commands that change files and for tests */
    private const APPLY_TIMEOUT = 900;

    private Output $out;
    private Config $config;
    private Report $report;
    private Frame $frame;
    private AdvisoryFilter $filter;

    private int $clean = 0, $fixed = 0, $remaining = 0, $failed = 0;

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $this->out = $out;
        $this->config = $config;
        $this->report = $report;
        $this->frame = new Frame($out);
        $this->filter = AdvisoryFilter::fromConfig($config, $args->value('min-severity'));

        $list = (new ProjectFinder($config))->find($args->only(), $args->has('favorites'));

        foreach ($list->notFound as $name) {
            $out->error("Project not found (no composer.json or no directory): {$name}");
        }

        if ($list->count() === 0) {
            $out->error($list->emptyReason($config->baseDir(), $args->has('favorites'), $args->only() !== []));
            return 2;
        }

        $apply = $args->has('yes');
        $ask = !$apply && $out->isTty() && stream_isatty(STDIN) && !$args->has('quiet');
        $prompt = new Prompt($out, false);
        $switcher = new PhpSwitcher($config, $out);

        $report->mode = 'Fix';
        $report->projectCount = $list->count();

        $this->frame->header('COMPOSER FIX', match (true) {
            $apply  => 'apply updates (--yes)',
            $ask    => 'plan, then ask per project',
            default => 'plan only: nothing is changed (apply with --yes)',
        });
        $this->frame->line("Base dir: {$config->baseDir()}", 'gray');
        $this->frame->line('Projects: ' . $list->count() . '   ·   npm advisories: use npm audit fix', 'gray');
        $this->frame->bottom();

        foreach ($list->projects as $p) {

            $switched = $switcher->needsSwitch($p) && $switcher->switchTo($p);

            $plan = $this->analyse($p);

            if ($plan !== null && $plan !== []) {
                $this->remaining++;
                $this->render($p, $plan);

                $actions = self::applicable($plan);

                if ($actions !== []) {
                    $go = $apply;

                    if ($ask) {
                        $f = $this->frame->withBorder('yellow');
                        $f->top();
                        $go = $prompt->key($f, 'Apply ' . count($actions) . ' change(s) to ' . $p->name . '? [y/N] ', 'N') === 'Y';
                        $f->bottom();
                    }

                    if ($go) {
                        $this->apply($p, $plan, $actions);
                    }
                }
            }

            if ($switched) {
                $switcher->back();
            }
        }

        $this->summary();

        if ($this->failed > 0 && $this->remaining === 0) {
            return 2;
        }

        return $this->remaining > 0 ? 1 : 0;
    }

    // ============================================================
    // ANALYSIS
    // ============================================================

    /**
     * @return list<array{package: string, current: string, ids: list<string>, top: string, action: string, target: string, major: bool, dev: bool, detail: string}>|null
     */
    private function analyse(Project $p): ?array
    {
        $r = $this->composer($p, ['audit', '--format=json', '--no-interaction', '--no-ansi']);
        $audit = ComposerAudit::parse($r->stdout, $r->exitCode, $r->stderr);

        if ($audit === null) {
            $this->fail($p, 'composer audit failed: ' . ErrorSummary::of($r->stderr . "\n" . $r->stdout));
            return null;
        }

        $counted = $this->filter->split($audit->advisories)['counted'];

        if ($counted === []) {
            $this->clean++;
            $this->out->colored('green', "  ✓ {$p->shownName()}: no composer advisories");
            $this->report->add($p->name, 'fix', 'CLEAN');
            return [];
        }

        /** @var array<string, list<Advisory>> $byPackage */
        $byPackage = [];
        foreach ($counted as $a) {
            $byPackage[$a->package][] = $a;
        }

        $installed = self::installed($p->dir);
        $root = self::rootRequires($p->dir);

        // Where `composer update` of these packages would take them (blocking off:
        // the dry run is only used to read target versions)
        $dry = $this->composer($p, [
            'update', ...array_keys($byPackage), '--with-all-dependencies', '--dry-run',
            '--no-interaction', '--no-ansi', '--no-scripts',
        ], BlockedUpdate::ENV);

        $targets = [];
        $dryError = '';

        if ($dry->ok()) {
            foreach (UpdateCheck::parse($dry->stdout . "\n" . $dry->stderr)->packages as $u) {
                $targets[$u['name']] = $u['to'];
            }
        } else {
            $dryError = ErrorSummary::of($dry->stderr . "\n" . $dry->stdout);
        }

        $plan = [];

        foreach ($byPackage as $package => $advisories) {

            $ranges = array_values(array_unique(array_filter(array_map(static fn (Advisory $a) => $a->affected, $advisories))));
            $top = '';
            foreach ($advisories as $a) {
                if (Severity::rank($a->severity) > Severity::rank($top)) {
                    $top = $a->severity;
                }
            }

            $entry = [
                'package' => $package,
                'current' => $installed[$package] ?? '?',
                'ids'     => array_values(array_unique(array_map(static fn (Advisory $a) => $a->id, $advisories))),
                'top'     => $top,
                'action'  => '',
                'target'  => '',
                'major'   => false,
                'dev'     => ($root[$package]['dev'] ?? false),
                'detail'  => '',
            ];

            $target = $targets[$package] ?? null;

            if ($target !== null && Version::inAnyRange($target, $ranges) === false) {
                $entry['action'] = 'update';
                $entry['target'] = $target;
                $entry['major'] = Version::kind($entry['current'], $target) === 'major';
                $plan[] = $entry;
                continue;
            }

            [$safe, $sameMajor] = $this->firstFixed($p, $package, $entry['current'], $ranges);

            if ($safe === null) {
                $entry['action'] = 'none';
                $entry['detail'] = $dryError !== '' ? $dryError : 'no release outside the affected versions ('
                    . implode(' | ', $ranges) . ')';
            } elseif (isset($root[$package])) {
                $entry['action'] = 'require';
                $entry['target'] = $safe;
                $entry['major'] = !$sameMajor;
                $entry['detail'] = "composer.json allows {$root[$package]['constraint']}";
            } else {
                $entry['action'] = 'held';
                $entry['target'] = $safe;
                $entry['major'] = !$sameMajor;
                $entry['detail'] = $this->heldBy($p, $package);
            }

            $plan[] = $entry;
        }

        return $plan;
    }

    /**
     * Lowest stable release newer than $current that is outside every affected
     * range; one with the same major version is preferred.
     *
     * @param list<string> $ranges
     * @return array{0: ?string, 1: bool} [version, same major as $current]
     */
    private function firstFixed(Project $p, string $package, string $current, array $ranges): array
    {
        if ($ranges === []) {
            return [null, false];
        }

        $r = $this->composer($p, ['show', $package, '--all', '--format=json', '--no-interaction', '--no-ansi'], BlockedUpdate::ENV);
        $data = Json::decode($r->stdout);
        $versions = is_array($data['versions'] ?? null) ? $data['versions'] : [];

        $candidates = array_values(array_filter(array_map('strval', $versions), static fn (string $v) =>
            Version::isStable($v)
            && ($current === '?' || Version::compare($v, $current) > 0)
            && Version::inAnyRange($v, $ranges) === false));

        usort($candidates, [Version::class, 'compare']);

        if ($candidates === []) {
            return [null, false];
        }

        $major = Version::major($current);

        foreach ($candidates as $v) {
            if ($major !== null && Version::major($v) === $major) {
                return [ltrim($v, 'vV'), true];
            }
        }

        return [ltrim($candidates[0], 'vV'), false];
    }

    /** "held back by laravel/framework (^9.0)" from `composer depends` */
    private function heldBy(Project $p, string $package): string
    {
        $r = $this->composer($p, ['depends', $package, '--no-interaction', '--no-ansi']);
        $by = [];

        foreach (preg_split('/\R/', $r->stdout) ?: [] as $line) {
            if (preg_match('/^(\S+)\s+\S+\s+requires\s+\S+\s+\((.*)\)/', trim($line), $m) && $m[1] !== '__root__') {
                $by[] = "{$m[1]} ({$m[2]})";
            }
        }

        return $by === []
            ? "indirect dependency: see composer why {$package}"
            : 'held back by ' . implode(', ', array_slice($by, 0, 3)) . (count($by) > 3 ? ' …' : '');
    }

    // ============================================================
    // OUTPUT
    // ============================================================

    /** @param list<array<string, mixed>> $plan */
    private function render(Project $p, array $plan): void
    {
        if ($plan === []) {
            return;
        }

        $f = $this->frame->withBorder('red');
        $f->top();
        $f->line($p->shownName() . '  ·  ' . count($plan) . ' vulnerable package(s)', 'white');
        $f->thin();

        $commands = [];

        foreach ($plan as $e) {

            $sev = $e['top'] !== '' ? ', ' . Severity::label($e['top']) : '';
            $f->line("{$e['package']} {$e['current']}  (" . count($e['ids']) . " advisories{$sev})", 'light');

            $dev = $e['dev'] ? ' --dev' : '';

            switch ($e['action']) {
                case 'update':
                    $f->line("   ✓ fixed by update → {$e['target']}", $e['major'] ? 'yellow' : 'green');
                    $commands['update'][] = $e['package'];
                    break;
                case 'require':
                    $f->line("   ↑ raise the constraint → ^{$e['target']}", 'yellow');
                    $f->wrap("({$e['detail']}; every allowed version is affected)", 'gray', 5);
                    $commands['require'][] = "composer require{$dev} {$e['package']}:^{$e['target']} --update-with-all-dependencies";
                    break;
                case 'held':
                    $f->line("   ! first fixed release {$e['target']}", 'yellow');
                    $f->wrap($e['detail'] . ': update that package first', 'gray', 5);
                    break;
                default:
                    $f->line('   ✗ no fixed release yet', 'red');
                    $f->wrap($e['detail'], 'gray', 5);
                    $f->wrap('Consider an [ignore] entry with a date until a fix is released.', 'gray', 5);
                    break;
            }

            if ($e['major']) {
                $f->line('     ⚠ new major version: read the upgrade notes; not applied by --yes', 'yellow');
            }

            $this->report->add($p->name, 'fix', strtoupper($e['action'] === 'held' ? 'held back' : $e['action']), $e['package'],
                trim("{$e['current']} → " . ($e['target'] !== '' ? $e['target'] : '-') . ($e['major'] ? ' (major)' : '') . ' ' . $e['detail']));
        }

        if ($commands !== []) {
            $f->thin();
            $f->line('Commands:', 'gray');
            if (isset($commands['update'])) {
                $f->wrap('composer update ' . implode(' ', $commands['update']) . ' --with-all-dependencies', 'light', 3);
            }
            foreach ($commands['require'] ?? [] as $c) {
                $f->wrap($c, 'light', 3);
            }
        }

        $f->bottom();
    }

    private function summary(): void
    {
        $f = $this->frame;
        $f->top();
        $f->line('SUMMARY', 'white');
        $f->thin();
        $f->line("No advisories:        {$this->clean}", 'green');
        if ($this->fixed > 0) {
            $f->line("Fixed now:            {$this->fixed}", 'green');
        }
        $f->line("Advisories remain:    {$this->remaining}", $this->remaining > 0 ? 'red' : 'green');
        if ($this->failed > 0) {
            $f->line("Could not be checked: {$this->failed}", 'yellow');
        }
        $f->bottom();

        $this->report->summary('No advisories', $this->clean);
        $this->report->summary('Fixed', $this->fixed);
        $this->report->summary('Advisories remain', $this->remaining);
        $this->report->summary('Could not be checked', $this->failed);
        $this->report->alert($this->remaining, "advisories remain in {$this->remaining} project(s)");
    }

    // ============================================================
    // APPLY
    // ============================================================

    /**
     * Changes that are applied: updates, and requires within the same major
     * version. Major version changes stay manual.
     *
     * @param list<array<string, mixed>> $plan
     * @return list<array<string, mixed>>
     */
    private static function applicable(array $plan): array
    {
        return array_values(array_filter($plan, static fn (array $e) =>
            ($e['action'] === 'update' && !$e['major']) || ($e['action'] === 'require' && !$e['major'])));
    }

    /**
     * @param list<array<string, mixed>> $plan
     * @param list<array<string, mixed>> $actions
     */
    private function apply(Project $p, array $plan, array $actions): void
    {
        $f = $this->frame->withBorder('yellow');
        $f->top();
        $f->line("Applying to {$p->name} ...", 'white');

        $updates = array_map(static fn (array $e) => $e['package'], array_filter($actions, static fn (array $e) => $e['action'] === 'update'));
        $ok = true;

        if ($updates !== []) {
            $ok = $this->step($f, 'composer update ' . implode(' ', $updates),
                ['update', ...$updates, '--with-all-dependencies', '--no-interaction', '--no-ansi'], $p) && $ok;
        }

        foreach ($actions as $e) {
            if ($e['action'] === 'require') {
                $args = ['require', "{$e['package']}:^{$e['target']}", '--update-with-all-dependencies', '--no-interaction', '--no-ansi'];
                if ($e['dev']) {
                    $args[] = '--dev';
                }
                $ok = $this->step($f, "composer require {$e['package']}:^{$e['target']}", $args, $p) && $ok;
            }
        }

        // What is left
        $r = $this->composer($p, ['audit', '--format=json', '--no-interaction', '--no-ansi']);
        $audit = ComposerAudit::parse($r->stdout, $r->exitCode, $r->stderr);
        $left = $audit === null ? null : count($this->filter->split($audit->advisories)['counted']);
        $before = array_sum(array_map(static fn (array $e) => count($e['ids']), $plan));

        if ($left === null) {
            $f->line('! composer audit failed after the changes', 'yellow');
        } elseif ($left === 0) {
            $f->line("✓ advisories: {$before} → 0", 'green');
            $this->fixed++;
            $this->remaining--;
        } else {
            $f->line("! advisories: {$before} → {$left} (the rest needs a manual change, see above)", 'yellow');
        }

        $this->report->add($p->name, 'fix', 'APPLIED', '', $left === null ? 'audit failed afterwards' : "advisories {$before} → {$left}");

        // Tests, if the project defines them
        if ($ok && self::hasTestScript($p->dir)) {
            $this->step($f, 'composer test', ['run-script', 'test', '--no-interaction', '--no-ansi'], $p, false);
        }

        if (is_dir($p->dir . '/.git')) {
            $f->wrap("Review: git -C {$p->dir} diff composer.json composer.lock", 'gray');
        }

        $f->bottom();
    }

    /** Runs one composer command of the fix and prints ✓ / ✗ */
    private function step(Frame $f, string $label, array $args, Project $p, bool $noBlocking = true): bool
    {
        $f->line("   {$label} ...", 'gray');
        $r = $this->composer($p, $args, $noBlocking ? BlockedUpdate::ENV : null, self::APPLY_TIMEOUT);

        if ($r->ok()) {
            $f->line("   ✓ {$label}", 'green');
            return true;
        }

        $f->line("   ✗ {$label}" . ($r->timedOut ? ' (timed out)' : " (code {$r->exitCode})"), 'red');
        $f->wrap(ErrorSummary::of($r->stderr . "\n" . $r->stdout), 'light', 5);
        $this->report->add($p->name, 'fix', 'ERROR', '', "{$label}: " . ErrorSummary::of($r->stderr . "\n" . $r->stdout));

        return false;
    }

    // ============================================================
    // HELPERS
    // ============================================================

    /** @param array<string, string>|null $env */
    private function composer(Project $p, array $args, ?array $env = null, ?int $timeout = null): ProcessResult
    {
        return Process::run(Composer::command($p, $this->out, ...$args), $p->dir, $timeout ?? $this->config->timeout(), $env);
    }

    private function fail(Project $p, string $reason): void
    {
        $this->failed++;
        $f = $this->frame->withBorder('yellow');
        $f->top();
        $f->line("! {$p->shownName()}: could not be checked", 'yellow');
        $f->wrap($reason, 'light', 3);
        $f->bottom();
        $this->report->add($p->name, 'fix', 'ERROR', '', $reason);
    }

    /** @return array<string, string> package => installed version (composer.lock) */
    private static function installed(string $dir): array
    {
        $lock = Json::decode((string) @file_get_contents("{$dir}/composer.lock")) ?? [];
        $out = [];

        foreach (['packages', 'packages-dev'] as $key) {
            foreach ((array) ($lock[$key] ?? []) as $pkg) {
                if (is_array($pkg) && isset($pkg['name'], $pkg['version'])) {
                    $out[(string) $pkg['name']] = (string) $pkg['version'];
                }
            }
        }

        return $out;
    }

    /** @return array<string, array{constraint: string, dev: bool}> direct requirements in composer.json */
    private static function rootRequires(string $dir): array
    {
        $json = Json::decode((string) @file_get_contents("{$dir}/composer.json")) ?? [];
        $out = [];

        foreach (['require' => false, 'require-dev' => true] as $key => $dev) {
            foreach ((array) ($json[$key] ?? []) as $name => $constraint) {
                $out[strtolower((string) $name)] = ['constraint' => (string) $constraint, 'dev' => $dev];
            }
        }

        return $out;
    }

    private static function hasTestScript(string $dir): bool
    {
        $json = Json::decode((string) @file_get_contents("{$dir}/composer.json")) ?? [];

        return isset($json['scripts']['test']);
    }
}
