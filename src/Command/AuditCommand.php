<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\Advisory;
use ComposerAudit\Audit\AdvisoryFilter;
use ComposerAudit\Audit\BlockedUpdate;
use ComposerAudit\Audit\ComposerAudit;
use ComposerAudit\Audit\GoVulnCheck;
use ComposerAudit\Audit\NpmAudit;
use ComposerAudit\Audit\PipAudit;
use ComposerAudit\Audit\Severity;
use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Php\PhpVersion;
use ComposerAudit\Process\Process;
use ComposerAudit\Project\ComposerMeta;
use ComposerAudit\Process\ProcessResult;
use ComposerAudit\Project\Project;
use ComposerAudit\Report\Digest;
use ComposerAudit\Report\RunLog;
use ComposerAudit\Runner\Task;
use ComposerAudit\Support\EndOfSupport;
use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;
use ComposerAudit\Tools\Scanners;

/**
 * audit (formerly: --fast-audit)
 *
 * In each project, in parallel:
 *   composer audit --format=json
 *   composer update --dry-run          (update check, no files are changed)
 *   npm audit --package-lock-only      (if package-lock.json exists)
 *   pip-audit -r requirements.txt      (if requirements.txt exists, 0.12.0)
 *   govulncheck -json ./...            (if go.mod exists, 0.12.0)
 *
 * A directory with only a requirements.txt or go.mod is a project too (no
 * composer checks). pip-audit and govulncheck give no severity, so their
 * advisories always count.
 *
 * Exit code: 1 = vulnerabilities found, 2 = some could not be checked, 0 = clean.
 * Pending updates do not affect the exit code. Advisories in the [ignore] list
 * or below min_severity are shown as "muted" and do not count.
 *
 * End of support (0.10.0): each project's Laravel version and the PHP it runs
 * with are checked against the support calendars; ended or soon-ending ones
 * are listed after the summary. They do not affect the exit code either.
 */
final class AuditCommand extends ScanCommand
{
    /** Advisories shown per package in the details section */
    private const PER_PACKAGE = 3;

    private bool $skipNpm = false;
    private bool $npmInstalled = false;
    private bool $skipPip = false;
    private bool $skipGo = false;
    private ?string $pipAudit = null;
    private ?string $govulncheck = null;
    private AdvisoryFilter $filter;

    /** Muted advisories in this run */
    private int $ignored = 0, $below = 0;

    /**
     * For the run log (status, shell hook)
     *
     * @var array<string, int> project => counted advisories
     */
    private array $logVulnerable = [];
    /** @var array<string, int> project => packages to update */
    private array $logUpdates = [];
    /** @var list<string> */
    private array $logUnchecked = [];
    /** @var array<string, array<string, int>> project => update kinds */
    private array $logKinds = [];
    /** @var list<string> projects whose update check was blocked by advisories */
    private array $logBlocked = [];
    /** @var list<array{project: string, label: string, level: string, until: string}> end of support */
    private array $logSupport = [];

    private ?SupportCalendar $laravelCalendar = null;
    private ?SupportCalendar $phpCalendar = null;

    // Counters: Pos = problem found, Neg = clean, Fail = could not be checked
    private int $cPos = 0, $cNeg = 0, $cFail = 0;
    private int $nPos = 0, $nNeg = 0, $nFail = 0, $nSkip = 0;
    private int $pPos = 0, $pNeg = 0, $pFail = 0, $pMissing = 0;
    private int $gPos = 0, $gNeg = 0, $gFail = 0, $gMissing = 0;
    private int $uPos = 0, $uNeg = 0, $uFail = 0, $uBlocked = 0;

    /** @var list<array{0: string, 1: string}> vulnerability details: [color|'THIN', text] */
    private array $details = [];

    protected function prepare(): void
    {
        $this->skipNpm = $this->args->has('no-npm');
        $this->npmInstalled = Process::which('npm') !== null;
        $this->skipPip = $this->args->has('no-pip');
        $this->skipGo = $this->args->has('no-go');
        $this->pipAudit = $this->skipPip ? null : Scanners::pipAudit();
        $this->govulncheck = $this->skipGo ? null : Scanners::govulncheck();
        $this->filter = AdvisoryFilter::fromConfig($this->config, $this->args->value('min-severity'));
        $this->report->tracksVulnerabilities = true;
    }

    protected function otherMarkers(): array
    {
        return array_values(array_filter([
            $this->args->has('no-pip') ? '' : 'requirements.txt',
            $this->args->has('no-go') ? '' : 'go.mod',
        ]));
    }

    /**
     * Ecosystems in this scan: composer, npm (unless --no-npm), pip and go (when a project has them)
     *
     * @return list<string>
     */
    private function ecosystems(): array
    {
        $list = [];
        $projects = $this->projects;

        if (array_filter($projects, static fn (Project $p) => $p->hasComposer()) !== []) {
            $list[] = 'composer';
        }
        if (!$this->skipNpm) {
            $list[] = 'npm';
        }
        if (!$this->skipPip && array_filter($projects, static fn (Project $p) => $p->hasRequirements()) !== []) {
            $list[] = 'pip';
        }
        if (!$this->skipGo && array_filter($projects, static fn (Project $p) => $p->hasGoMod()) !== []) {
            $list[] = 'go';
        }

        return $list;
    }

    protected function title(): string
    {
        return strtoupper(implode(' + ', $this->ecosystems())) . ' AUDIT & UPDATE CHECK';
    }

    protected function mode(): string
    {
        $mode = 'Fast audit (' . implode(' + ', $this->ecosystems()) . ') + update check';

        $min = $this->filter->minSeverity();

        return $min !== '' ? "{$mode}, min severity: {$min}" : $mode;
    }

    protected function tileSize(): array
    {
        return [24, 3];
    }

    protected function tableHeader(): array
    {
        return [
            ['gray', 19, 'PROJECT'],
            ['gray', 17, 'COMPOSER AUDIT'],
            ['gray', 16, $this->otherHeader()],
            ['gray', 11, 'UPDATES'],
            ['gray', 5, ' TIME'],
        ];
    }

    /** Second column: NPM AUDIT, or NPM/PIP/GO AUDIT when Python or Go projects are scanned */
    private function otherHeader(): string
    {
        $names = array_values(array_diff($this->ecosystems(), ['composer']));

        return $names === [] ? 'OTHER AUDIT' : strtoupper(implode('/', $names)) . ' AUDIT';
    }

    protected function tasksFor(int $index, Project $p): array
    {
        $tasks = [];

        if ($p->hasComposer()) {
            $tasks[] = new Task($index, 'composer-audit',
                Composer::command($p, $this->out, 'audit', '--format=json', '--no-interaction', '--no-ansi'),
                $p->dir);
            $tasks[] = new Task($index, 'composer-dryrun',
                Composer::command($p, $this->out, 'update', '--dry-run', '--no-interaction', '--no-ansi', '--no-scripts'),
                $p->dir);
        }

        if (!$this->skipNpm && $this->npmInstalled && $p->hasPackageLock()) {
            $tasks[] = new Task($index, 'npm-audit', ['npm', 'audit', '--package-lock-only', '--json'], $p->dir);
        }

        if ($this->pipAudit !== null && $p->hasRequirements()) {
            $tasks[] = new Task($index, 'pip-audit',
                Scanners::pipAuditCommand($this->pipAudit, $p->dir . '/requirements.txt'), $p->dir);
        }

        if ($this->govulncheck !== null && $p->hasGoMod()) {
            $tasks[] = new Task($index, 'go-audit', [$this->govulncheck, '-json', './...'], $p->dir, Scanners::goEnv());
        }

        return $tasks;
    }

    // ============================================================
    // PROJECT ROW / TILE
    // ============================================================

    protected function renderProject(int $i): void
    {
        $p = $this->projects[$i];

        $none = ['none', '-', 'gray', [], '-'];
        $composer = $this->result($i, 'composer-audit');
        $dryRun = $this->result($i, 'composer-dryrun');

        [$cState, $cText, $cColor, $cAdvisories, $cTile] = $composer !== null ? $this->composerPart($p, $composer) : $none;
        [$uState, $uText, $uColor, $uTile] = $dryRun !== null ? $this->updatePart($p, $dryRun) : ['none', '-', 'gray', '-'];

        $parts = [
            'npm' => $this->npmPart($p, $this->result($i, 'npm-audit')),
            'pip' => $this->pipPart($p, $this->result($i, 'pip-audit')),
            'go'  => $this->goPart($p, $this->result($i, 'go-audit')),
        ];
        [$nState, $nText, $nColor, $nAdvisories, $nTile, $nLabel] = self::combine($parts);

        if ($this->tiles !== null) {

            // green: no vulnerabilities and no updates; yellow: vulnerabilities / updates found or check failed
            $states = [$cState, $nState, $uState];
            $problem = in_array('problem', $states, true) || in_array('fail', $states, true);

            $this->tiles->add(
                $problem ? 'yellow' : 'green',
                $this->tileTitle($p),
                $this->runner->elapsed($i),
                [
                    [self::tileColor($cState), 'composer ' . $cTile],
                    [self::tileColor($nState), str_pad($nLabel, 9) . $nTile],
                    [self::tileColor($uState), 'update   ' . $uTile],
                ],
            );

        } else {

            $this->frame->row([
                ['white', 19, $p->shownName()],
                [$cColor, 17, $cText],
                [$nColor, 16, $nText],
                [$uColor, 11, $uText],
                ['gray', 5, $this->elapsed($i, 5)],
            ]);
        }

        $this->addDetails($p, array_merge($cAdvisories, $nAdvisories));

        if ($p->hasComposer()) {
            $this->checkSupport($p);
        }

        $counted = count($cAdvisories) + count($nAdvisories);
        if ($counted > 0) {
            $this->logVulnerable[$p->name] = $counted;
        }
        if (in_array('fail', [$cState, $uState, ...array_column($parts, 0)], true)) {
            $this->logUnchecked[] = $p->name;
        }

        // For --notify-new: what counts in this project, and whether every check finished
        $found = [];

        foreach (array_merge($cAdvisories, $nAdvisories) as $a) {
            $found[$a->key()] = self::label($a);
        }

        $this->report->vulnerabilities[$p->name] = [
            'complete' => $cState !== 'fail' && !in_array('fail', array_column($parts, 0), true),
            'found'    => $found,
        ];
    }

    /** Laravel and PHP end of support: report rows, and the items for the box and the run log */
    private function checkSupport(Project $p): void
    {
        $meta = ComposerMeta::read($p->dir);
        $php = PhpVersion::forProject($p);

        if ($meta->laravelMajor() !== null) {
            $this->laravelCalendar ??= SupportCalendar::load($this->config);
        }
        if ($php !== '') {
            $this->phpCalendar ??= SupportCalendar::loadPhp($this->config);
        }

        $today = date('Y-m-d');

        foreach (EndOfSupport::check($meta, $php, $this->laravelCalendar, $this->phpCalendar, $today) as $item) {

            $this->report->add($p->name, 'support', EndOfSupport::reportStatus($item), '', EndOfSupport::describe($item, $today));

            if ($item['level'] !== '') {
                $this->logSupport[] = [
                    'project' => $p->name,
                    'label'   => $item['label'],
                    'level'   => $item['level'],
                    'until'   => (string) $item['status']->until,
                ];
            }
        }
    }

    /** One-line description of an advisory (email, state file) */
    private static function label(Advisory $a): string
    {
        $sev = $a->severity !== '' ? ' [' . Severity::label($a->severity) . ']' : '';

        return "{$a->source} › {$a->package}  {$a->id}{$sev}  {$a->title}";
    }

    /**
     * Applies the ignore list and the severity threshold; muted advisories go
     * to the report only.
     *
     * @param list<Advisory> $advisories
     * @return array{0: list<Advisory>, 1: int} [counted, muted count]
     */
    private function filter(Project $p, array $advisories): array
    {
        $split = $this->filter->split($advisories);

        foreach ($split['ignored'] as [$a, $reason]) {
            $this->ignored++;
            $this->report->add($p->name, "{$a->source}-audit", 'IGNORED', $a->package, "{$a->id} – {$reason}");
        }

        foreach ($split['below'] as $a) {
            $this->below++;
            $this->report->add($p->name, "{$a->source}-audit", 'BELOW MIN SEVERITY', $a->package,
                "{$a->id} [" . Severity::label($a->severity) . "] – {$a->title}");
        }

        return [$split['counted'], count($split['ignored']) + count($split['below'])];
    }

    /** @param list<Advisory> $advisories */
    private static function packageCount(array $advisories): int
    {
        return count(array_unique(array_map(static fn (Advisory $a) => $a->package, $advisories)));
    }

    /** @param list<Advisory> $advisories */
    private static function topSeverity(array $advisories): string
    {
        $top = '';

        foreach ($advisories as $a) {
            if ($top === '' || Severity::rank($a->severity) > Severity::rank($top)) {
                $top = $a->severity;
            }
        }

        return $top !== '' ? Severity::label($top) : 'unknown';
    }

    /** Tiles: problem and error yellow, clean green, not applicable gray */
    private static function tileColor(string $state): string
    {
        return match ($state) {
            'problem', 'fail' => 'yellow',
            'ok'              => 'green',
            default           => 'gray',
        };
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string}
     *         [state, table text, table color, advisories, tile text]
     */
    private function composerPart(Project $p, ProcessResult $r): array
    {
        if (self::timedOut($r)) {
            $this->cFail++;
            $this->report->add($p->name, 'composer-audit', 'TIMEOUT');
            return ['fail', '! Timeout', 'yellow', [], '! timeout'];
        }

        $audit = ComposerAudit::parse($r->stdout, $r->exitCode, $r->stderr);

        if ($audit === null) {
            $this->cFail++;
            $error = ErrorSummary::of($r->stderr . "\n" . $r->stdout);
            $this->errors[] = ["{$p->name} (composer audit)", $error];
            $this->report->add($p->name, 'composer-audit', 'ERROR', '', $error);
            return ['fail', '! Error (below)', 'yellow', [], '! error'];
        }

        [$counted, $muted] = $this->filter($p, $audit->advisories);
        $adv = count($counted);
        $pkg = self::packageCount($counted);
        $abn = count($audit->abandoned);

        if ($adv > 0) {
            $this->cPos++;
            $this->report->add($p->name, 'composer-audit', 'VULNERABLE', '', Digest::plural($adv, 'advisory') . ', ' . Digest::plural($pkg, 'package')
                . ($muted > 0 ? ", {$muted} muted" : ''));
            $this->reportAdvisories($p, $counted);
            return ['problem', "✗ {$adv} vuln/{$pkg} pkg", 'red', $counted, "✗ {$adv} vuln/{$pkg} pkg"];
        }

        $this->cNeg++;
        $this->report->add($p->name, 'composer-audit', 'CLEAN', '', implode(', ', array_filter([
            $muted > 0 ? "{$muted} muted advisories" : '',
            $abn > 0 ? "{$abn} abandoned packages" : '',
        ])));

        return match (true) {
            $muted > 0 => ['ok', "✓ OK, {$muted} muted", 'green', [], "✓ {$muted} muted"],
            $abn > 0   => ['ok', "✓ OK, {$abn} abandoned", 'green', [], "✓ {$abn} abandoned"],
            default    => ['ok', '✓ No vulns', 'green', [], '✓ no vulns'],
        };
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string}
     */
    private function npmPart(Project $p, ?ProcessResult $r): array
    {
        if ($r === null) {
            // no npm task: why?
            if ($this->skipNpm) {
                return ['none', '- skipped', 'gray', [], '- skipped'];
            }
            if (!$p->hasPackageJson()) {
                return ['none', '-', 'gray', [], '-'];
            }
            if (!$this->npmInstalled) {
                return ['none', '- no npm', 'gray', [], '- no npm'];
            }
            $this->nSkip++;
            $this->report->add($p->name, 'npm-audit', 'SKIPPED', '', 'no package-lock.json');
            return ['none', '- no lock', 'gray', [], '- no lock'];
        }

        if (self::timedOut($r)) {
            $this->nFail++;
            $this->report->add($p->name, 'npm-audit', 'TIMEOUT');
            return ['fail', '! Timeout', 'yellow', [], '! timeout'];
        }

        $audit = NpmAudit::parse($r->stdout);

        if ($audit === null || $audit->error !== null) {
            $this->nFail++;
            $error = $audit?->error ?? ErrorSummary::of($r->stderr);
            $this->errors[] = ["{$p->name} (npm audit)", $error];
            $this->report->add($p->name, 'npm-audit', 'ERROR', '', $error);
            return ['fail', '! Error (below)', 'yellow', [], '! error'];
        }

        [$counted, $muted] = $this->filter($p, $audit->advisories);
        $total = self::packageCount($counted);

        if ($total > 0) {
            $top = self::topSeverity($counted);
            $this->nPos++;
            $this->report->add($p->name, 'npm-audit', 'VULNERABLE', '',
                "{$total} vulnerable packages (highest: {$top})" . ($muted > 0 ? ", {$muted} muted" : ''));
            $this->reportAdvisories($p, $counted);
            return ['problem', "✗ {$total} pkg ({$top})", 'red', $counted, "✗ {$total} pkg, {$top}"];
        }

        $this->nNeg++;
        $this->report->add($p->name, 'npm-audit', 'CLEAN', '', $muted > 0 ? "{$muted} muted advisories" : '');

        return $muted > 0
            ? ['ok', "✓ OK, {$muted} muted", 'green', [], "✓ {$muted} muted"]
            : ['ok', '✓ No vulns', 'green', [], '✓ no vulns'];
    }

    /**
     * The npm, pip and go results in one column: a single one as it is, several
     * summed up (vulnerable packages, or the first error).
     *
     * @param array<string, array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string}> $parts
     * @return array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string, 5: string}
     *         [state, table text, color, advisories, tile text, tile label]
     */
    private static function combine(array $parts): array
    {
        $shown = array_filter($parts, static fn (array $part) => $part[1] !== '-');

        if ($shown === []) {
            return ['none', '-', 'gray', [], '-', 'npm'];
        }

        $label = count($shown) === 3 ? 'npm+pip+go' : implode('+', array_keys($shown));

        if (count($shown) === 1) {
            return [...array_values($shown)[0], $label];
        }

        $advisories = array_merge(...array_values(array_map(static fn (array $part) => $part[3], $shown)));
        $states = array_column($shown, 0);

        if (in_array('problem', $states, true)) {
            $pkg = self::packageCount($advisories);
            return ['problem', "✗ {$pkg} pkg (" . implode('+', array_keys(array_filter($shown,
                static fn (array $part) => $part[0] === 'problem'))) . ')', 'red', $advisories, "✗ {$pkg} vulnerable pkg", $label];
        }

        if (in_array('fail', $states, true)) {
            return ['fail', '! Error (below)', 'yellow', [], '! error', $label];
        }

        if (in_array('ok', $states, true)) {
            return ['ok', '✓ No vulns', 'green', [], '✓ no vulns', $label];
        }

        return [...array_values($shown)[0], $label];
    }

    /**
     * pip-audit for requirements.txt
     *
     * @return array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string}
     */
    private function pipPart(Project $p, ?ProcessResult $r): array
    {
        if ($r === null) {
            if (!$p->hasRequirements() || $this->skipPip) {
                return ['none', '-', 'gray', [], '-'];
            }
            $this->pMissing++;
            $this->report->add($p->name, 'pip-audit', 'SKIPPED', '', 'pip-audit is not installed');
            return ['none', '- no pip-audit', 'gray', [], '- no pip-audit'];
        }

        if (self::timedOut($r)) {
            $this->pFail++;
            $this->report->add($p->name, 'pip-audit', 'TIMEOUT');
            return ['fail', '! Timeout', 'yellow', [], '! timeout'];
        }

        $audit = PipAudit::parse($r->stdout);

        if ($audit === null) {
            $this->pFail++;
            $error = ErrorSummary::of($r->stderr . "\n" . $r->stdout);
            $this->errors[] = ["{$p->name} (pip-audit)", $error];
            $this->report->add($p->name, 'pip-audit', 'ERROR', '', $error);
            return ['fail', '! Error (below)', 'yellow', [], '! error'];
        }

        foreach ($audit->skipped as $skipped) {
            $this->report->add($p->name, 'pip-audit', 'NOT CHECKED', '', $skipped);
        }

        return $this->countedPart($p, 'pip', $audit->advisories, $this->pPos, $this->pNeg,
            Digest::plural($audit->dependencies, 'package') . ' checked');
    }

    /**
     * govulncheck for go.mod
     *
     * @return array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string}
     */
    private function goPart(Project $p, ?ProcessResult $r): array
    {
        if ($r === null) {
            if (!$p->hasGoMod() || $this->skipGo) {
                return ['none', '-', 'gray', [], '-'];
            }
            $this->gMissing++;
            $this->report->add($p->name, 'go-audit', 'SKIPPED', '', 'govulncheck is not installed');
            return ['none', '- no govulncheck', 'gray', [], '- no govulncheck'];
        }

        if (self::timedOut($r)) {
            $this->gFail++;
            $this->report->add($p->name, 'go-audit', 'TIMEOUT');
            return ['fail', '! Timeout', 'yellow', [], '! timeout'];
        }

        $audit = GoVulnCheck::parse($r->stdout);

        if ($audit === null || ($r->exitCode !== 0 && $audit->advisories === [] && trim($r->stderr) !== '')) {
            $this->gFail++;
            $error = ErrorSummary::of($r->stderr . "\n" . $r->stdout);
            $this->errors[] = ["{$p->name} (govulncheck)", $error];
            $this->report->add($p->name, 'go-audit', 'ERROR', '', $error);
            return ['fail', '! Error (below)', 'yellow', [], '! error'];
        }

        $imported = count($audit->imported);

        return $this->countedPart($p, 'go', $audit->advisories, $this->gPos, $this->gNeg,
            $imported > 0 ? "{$imported} more in imported code that is not called: "
                . implode(', ', array_slice($audit->imported, 0, 5)) . ($imported > 5 ? ', …' : '') : '');
    }

    /**
     * Shared end of pipPart / goPart: ignore list, counters, report rows.
     *
     * @param list<Advisory> $advisories
     * @return array{0: string, 1: string, 2: string, 3: list<Advisory>, 4: string}
     */
    private function countedPart(Project $p, string $source, array $advisories, int &$pos, int &$neg, string $note): array
    {
        [$counted, $muted] = $this->filter($p, $advisories);
        $total = self::packageCount($counted);
        $extra = implode(', ', array_filter([$note, $muted > 0 ? "{$muted} muted" : '']));

        if ($total > 0) {
            $pos++;
            $adv = count($counted);
            $this->report->add($p->name, "{$source}-audit", 'VULNERABLE', '',
                Digest::plural($adv, 'advisory') . ', ' . Digest::plural($total, 'package') . ($extra !== '' ? "; {$extra}" : ''));
            $this->reportAdvisories($p, $counted);
            return ['problem', "✗ {$adv} vuln/{$total} pkg", 'red', $counted, "✗ {$adv} vuln/{$total} pkg"];
        }

        $neg++;
        $this->report->add($p->name, "{$source}-audit", 'CLEAN', '', $extra);

        return $muted > 0
            ? ['ok', "✓ OK, {$muted} muted", 'green', [], "✓ {$muted} muted"]
            : ['ok', '✓ No vulns', 'green', [], '✓ no vulns'];
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function updatePart(Project $p, ProcessResult $r): array
    {
        $u = $this->readUpdateCheck($p, $r);
        $count = $u['count'];
        $major = $u['kinds']['major'] ?? 0;

        if ($count > 0) {
            $this->logUpdates[$p->name] = $count;
            $this->logKinds[$p->name] = $u['kinds'];
        }

        switch ($u['state']) {
            case 'timeout':
                $this->uFail++;
                return ['fail', '! Timed out', 'yellow', '! timeout'];
            case 'error':
                $this->uFail++;
                $this->errors[] = ["{$p->name} (composer update)", $u['error']];
                return ['fail', '! Error', 'yellow', '! error'];
            case 'blocked':
                $this->uBlocked++;
                $this->logBlocked[] = $p->name;
                return ['problem', '! Blocked', 'yellow', '! blocked: ' . BlockedUpdate::names($u['blocked'])];
            case 'pending':
                $this->uPos++;
                return $major > 0
                    ? ['problem', "↑ {$count} ({$major} maj)", 'red', "↑ {$count} packages, {$major} major"]
                    : ['problem', "↑ {$count} pkg", 'yellow', "↑ {$count} packages"];
            default:
                $this->uNeg++;
                return ['ok', '✓ Current', 'green', '✓ up to date'];
        }
    }

    /** @param list<Advisory> $advisories */
    private function reportAdvisories(Project $p, array $advisories): void
    {
        foreach ($advisories as $a) {
            $sev = $a->severity !== '' ? ' [' . Severity::label($a->severity) . ']' : '';
            $this->report->add($p->name, "{$a->source}-audit", 'ADVISORY', $a->package,
                "{$a->id}{$sev} – {$a->title}"
                . ($a->affected !== '' ? " (affected: {$a->affected})" : '')
                . ($a->link !== '' ? " {$a->link}" : ''));
        }
    }

    // ============================================================
    // SUMMARY
    // ============================================================

    protected function finish(): int
    {
        $f = $this->frame;
        $total = count($this->projects);
        $composerTotal = count(array_filter($this->projects, static fn (Project $p) => $p->hasComposer()));
        $first = true;

        // A thin rule between the groups (not before the first one)
        $group = function () use ($f, &$first): void {
            if (!$first) {
                $f->thin();
            }
            $first = false;
        };

        if ($composerTotal > 0) {
            $group();
            $this->summary('red', 'Composer: vulnerable', $this->cPos, $composerTotal);
            $this->summary('green', 'Composer: clean', $this->cNeg, $composerTotal);
            if ($this->cFail > 0) {
                $this->summary('yellow', 'Composer: unchecked', $this->cFail, $composerTotal);
            }
        }

        $npmTotal = $this->nPos + $this->nNeg + $this->nFail + $this->nSkip;

        if ($npmTotal > 0) {
            $group();
            $this->summary('red', 'npm: vulnerable', $this->nPos, $npmTotal);
            $this->summary('green', 'npm: clean', $this->nNeg, $npmTotal);
            if ($this->nFail > 0) {
                $this->summary('yellow', 'npm: unchecked', $this->nFail, $npmTotal);
            }
            if ($this->nSkip > 0) {
                $this->summary('gray', 'npm: no lock file', $this->nSkip, $npmTotal);
            }
        }

        foreach ([
            ['pip', $this->pPos, $this->pNeg, $this->pFail, $this->pMissing, 'pip-audit'],
            ['go', $this->gPos, $this->gNeg, $this->gFail, $this->gMissing, 'govulncheck'],
        ] as [$name, $pos, $neg, $fail, $missing, $tool]) {
            $sum = $pos + $neg + $fail + $missing;
            if ($sum === 0) {
                continue;
            }
            $group();
            if ($pos + $neg + $fail > 0) {
                $this->summary('red', "{$name}: vulnerable", $pos, $sum);
                $this->summary('green', "{$name}: clean", $neg, $sum);
            }
            if ($fail > 0) {
                $this->summary('yellow', "{$name}: unchecked", $fail, $sum);
            }
            if ($missing > 0) {
                $this->summary('gray', "{$name}: no {$tool}", $missing, $sum);
            }
        }

        if ($composerTotal > 0) {
            $group();
            $this->summary('yellow', 'Updates available', $this->uPos, $composerTotal);
            $this->summary('green', 'No updates', $this->uNeg, $composerTotal);
            if ($this->uBlocked > 0) {
                $this->summary('yellow', 'Updates: blocked', $this->uBlocked, $composerTotal);
            }
            if ($this->uFail > 0) {
                $this->summary('yellow', 'Updates: unchecked', $this->uFail, $composerTotal);
            }
        }

        $support = EndOfSupport::group($this->logSupport, date('Y-m-d'));

        if ($support[EndOfSupport::ENDED] !== [] || $support[EndOfSupport::ENDING] !== []) {
            $f->thin();
            $this->summary('red', 'Support ended', EndOfSupport::projectCount([$support[EndOfSupport::ENDED]]), $total);
            $this->summary('yellow', 'Support ends ≤ ' . EndOfSupport::SOON_DAYS . ' days',
                EndOfSupport::projectCount([$support[EndOfSupport::ENDING]]), $total);
        }

        if ($this->ignored + $this->below > 0) {
            $min = $this->filter->minSeverity();
            $muted = implode(', ', array_filter([
                $this->ignored > 0 ? "{$this->ignored} ignored" : '',
                $this->below > 0 ? "{$this->below} below {$min}" : '',
            ]));
            $f->thin();
            $f->line("Muted advisories (not counted): {$muted}", 'gray');
            $this->report->summary('Muted advisories', $muted);
        }

        $vulnerable = $this->cPos + $this->nPos + $this->pPos + $this->gPos;

        $this->report->alert(
            $vulnerable,
            'vulnerabilities: ' . implode(', ', array_filter([
                "composer {$this->cPos} project(s)",
                "npm {$this->nPos} project(s)",
                $this->pPos + $this->pNeg + $this->pFail > 0 ? "pip {$this->pPos} project(s)" : '',
                $this->gPos + $this->gNeg + $this->gFail > 0 ? "go {$this->gPos} project(s)" : '',
            ])),
        );

        $this->closeSummary();
        $this->printDetails();
        $this->printUpdateNotes();
        $this->printSupport($support);
        $this->printExpired();
        $this->printErrors();
        $this->writeRunLog();

        $this->out->line();

        if ($vulnerable > 0) {
            return 1;
        }

        return $this->cFail + $this->nFail + $this->pFail + $this->gFail + $this->uFail > 0 ? 2 : 0;
    }

    // ============================================================
    // VULNERABILITY DETAILS (grouped by package, most severe first)
    // ============================================================

    /** @param list<Advisory> $advisories */
    private function addDetails(Project $p, array $advisories): void
    {
        if ($advisories === []) {
            return;
        }

        /** @var array<string, array{source: string, package: string, items: list<Advisory>, top: string}> $groups */
        $groups = [];

        foreach ($advisories as $a) {

            $key = $a->source . "\x1f" . $a->package;
            $groups[$key] ??= ['source' => $a->source, 'package' => $a->package, 'items' => [], 'top' => ''];
            $groups[$key]['items'][] = $a;

            if (Severity::rank($a->severity) > Severity::rank($groups[$key]['top'])) {
                $groups[$key]['top'] = $a->severity;
            }
        }

        $groups = array_values($groups);

        // By highest severity (usort is stable: ties keep their order)
        usort($groups, static fn ($a, $b) => Severity::rank($b['top']) <=> Severity::rank($a['top']));

        if ($this->details !== []) {
            $this->details[] = ['THIN', ''];
        }

        $this->details[] = ['white', $p->shownName()];

        $lines = 0;
        $shown = 0;

        foreach ($groups as $g) {

            if ($lines >= $this->config->detailMax()) {
                break;
            }

            $count = count($g['items']);
            $top = $g['top'] !== '' ? ', highest: ' . Severity::label($g['top']) : '';

            $this->details[] = ['red', " {$g['source']} › {$g['package']}  (" . Digest::plural($count, 'advisory') . "{$top})"];
            $lines++;
            $shown++;

            foreach (array_slice($g['items'], 0, self::PER_PACKAGE) as $a) {
                $sev = $a->severity !== '' ? ' [' . Severity::label($a->severity) . ']' : '';
                $this->details[] = ['light', "     {$a->id}{$sev}  {$a->title}"];
                $lines++;
            }

            if ($count > self::PER_PACKAGE) {
                $this->details[] = ['gray', '     + ' . ($count - self::PER_PACKAGE) . ($count - self::PER_PACKAGE === 1 ? ' more advisory' : ' more advisories')];
                $lines++;
            }
        }

        if ($shown < count($groups)) {
            $this->details[] = ['gray', ' ... and ' . (count($groups) - $shown) . ' more packages (all in the --report file)'];
        }
    }

    /** One line in the run log, read by `status` and the shell hook */
    private function writeRunLog(): void
    {
        $scope = match (true) {
            $this->args->only() !== []    => 'only:' . implode(',', $this->args->only()),
            $this->args->has('favorites') => 'favorites',
            default                       => 'all',
        };

        $log = RunLog::default();

        if (!$log->append($scope, count($this->projects), $this->logVulnerable, $this->logUpdates, $this->logUnchecked,
            $this->logKinds, $this->logBlocked, $this->logSupport)) {
            $this->out->colored('yellow', '! Could not write the run log: ' . $log->path());
        }
    }

    /**
     * Laravel / PHP versions whose security fixes have ended or end soon.
     *
     * @param array{ended: array<string, array{until: string, projects: list<string>}>, ending: array<string, array{until: string, projects: list<string>}>} $groups
     */
    private function printSupport(array $groups): void
    {
        if ($groups[EndOfSupport::ENDED] === [] && $groups[EndOfSupport::ENDING] === []) {
            return;
        }

        $today = date('Y-m-d');
        $f = $this->frame->withBorder($groups[EndOfSupport::ENDED] !== [] ? 'red' : 'yellow');
        $f->header('END OF SUPPORT', 'no more security fixes for these versions');

        foreach ($groups[EndOfSupport::ENDED] as $label => $g) {
            $f->line("✗ {$label}: security fixes ended" . ($g['until'] !== '' ? ' ' . SupportCalendar::date($g['until']) : ''), 'red');
            $f->wrap(EndOfSupport::names($g['projects'], count($this->projects)), 'light', 3);
        }

        foreach ($groups[EndOfSupport::ENDING] as $label => $g) {
            $f->line("! {$label}: security fixes end " . SupportCalendar::date($g['until'])
                . ' (' . EndOfSupport::inDays(EndOfSupport::daysLeft($g['until'], $today)) . ')', 'yellow');
            $f->wrap(EndOfSupport::names($g['projects'], count($this->projects)), 'light', 3);
        }

        $f->thin();
        $f->wrap('PHP: the version that runs composer for the project (project_php or php). '
            . 'Schedules: composer-audit laravel · composer-audit php', 'gray');

        foreach ([$this->laravelCalendar, $this->phpCalendar] as $calendar) {
            if ($calendar?->warning !== null) {
                $f->line("! {$calendar->name()} calendar: {$calendar->warning} ({$calendar->describe()})", 'yellow');
            }
        }

        $f->bottom();
    }

    /** [ignore] entries whose date has passed: the advisory counts again */
    private function printExpired(): void
    {
        $expired = $this->filter->expired();

        if ($expired === []) {
            return;
        }

        $f = $this->frame->withBorder('yellow');
        $f->header('IGNORE LIST');

        foreach ($expired as $id => $until) {
            $f->line("! {$id}: ignored until {$until}, counted again", 'yellow');
            $this->report->add('-', 'ignore-list', 'EXPIRED', '', "{$id} – ignored until {$until}");
        }

        $f->line('Extend the date or remove the entry in the [ignore] section.', 'gray');
        $f->bottom();
    }

    private function printDetails(): void
    {
        if ($this->details === []) {
            return;
        }

        $f = $this->frame;
        $f->header('VULNERABILITY DETAILS');

        foreach ($this->details as [$color, $text]) {
            if ($color === 'THIN') {
                $f->thin();
            } else {
                $f->line($text, $color);
            }
        }

        $f->bottom();
    }
}
