<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\Advisory;
use ComposerAudit\Audit\ComposerAudit;
use ComposerAudit\Audit\NpmAudit;
use ComposerAudit\Audit\Severity;
use ComposerAudit\Process\Process;
use ComposerAudit\Process\ProcessResult;
use ComposerAudit\Project\Project;
use ComposerAudit\Runner\Task;
use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;

/**
 * audit (formerly: --fast-audit)
 *
 * In each project, in parallel:
 *   composer audit --format=json
 *   composer update --dry-run          (update check, no files are changed)
 *   npm audit --package-lock-only      (if package-lock.json exists)
 *
 * Exit code: 1 = vulnerabilities found, 2 = some could not be checked, 0 = clean.
 * Pending updates do not affect the exit code.
 */
final class AuditCommand extends ScanCommand
{
    /** Advisories shown per package in the details section */
    private const PER_PACKAGE = 3;

    private bool $skipNpm = false;
    private bool $npmInstalled = false;

    // Counters: Pos = problem found, Neg = clean, Fail = could not be checked
    private int $cPos = 0, $cNeg = 0, $cFail = 0;
    private int $nPos = 0, $nNeg = 0, $nFail = 0, $nSkip = 0;
    private int $uPos = 0, $uNeg = 0, $uFail = 0;

    /** @var list<array{0: string, 1: string}> vulnerability details: [color|'THIN', text] */
    private array $details = [];

    protected function prepare(): void
    {
        $this->skipNpm = $this->args->has('no-npm');
        $this->npmInstalled = Process::which('npm') !== null;
    }

    protected function title(): string
    {
        return $this->skipNpm ? 'COMPOSER AUDIT & UPDATE CHECK' : 'COMPOSER + NPM AUDIT & UPDATE CHECK';
    }

    protected function mode(): string
    {
        return $this->skipNpm
            ? 'Fast audit (composer) + update check'
            : 'Fast audit (composer + npm) + update check';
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
            ['gray', 16, 'NPM AUDIT'],
            ['gray', 11, 'UPDATES'],
            ['gray', 5, ' TIME'],
        ];
    }

    protected function tasksFor(int $index, Project $p): array
    {
        $tasks = [
            new Task($index, 'composer-audit',
                Composer::command($p, $this->out, 'audit', '--format=json', '--no-interaction', '--no-ansi'),
                $p->dir),
            new Task($index, 'composer-dryrun',
                Composer::command($p, $this->out, 'update', '--dry-run', '--no-interaction', '--no-ansi', '--no-scripts'),
                $p->dir),
        ];

        if (!$this->skipNpm && $this->npmInstalled && $p->hasPackageLock()) {
            $tasks[] = new Task($index, 'npm-audit', ['npm', 'audit', '--package-lock-only', '--json'], $p->dir);
        }

        return $tasks;
    }

    // ============================================================
    // PROJECT ROW / TILE
    // ============================================================

    protected function renderProject(int $i): void
    {
        $p = $this->projects[$i];

        [$cState, $cText, $cColor, $cAdvisories, $cTile] = $this->composerPart($p, $this->result($i, 'composer-audit'));
        [$nState, $nText, $nColor, $nAdvisories, $nTile] = $this->npmPart($p, $this->result($i, 'npm-audit'));
        [$uState, $uText, $uColor, $uTile] = $this->updatePart($p, $this->result($i, 'composer-dryrun'));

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
                    [self::tileColor($nState), 'npm      ' . $nTile],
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

        $adv = count($audit->advisories);
        $abn = count($audit->abandoned);

        if ($adv > 0) {
            $this->cPos++;
            $this->report->add($p->name, 'composer-audit', 'VULNERABLE', '', "{$adv} advisories, {$audit->packageCount} packages");
            $this->reportAdvisories($p, $audit->advisories);
            return ['problem', "✗ {$adv} vuln/{$audit->packageCount} pkg", 'red', $audit->advisories,
                "✗ {$adv} vuln/{$audit->packageCount} pkg"];
        }

        $this->cNeg++;
        $this->report->add($p->name, 'composer-audit', 'CLEAN', '', $abn > 0 ? "{$abn} abandoned packages" : '');

        return $abn > 0
            ? ['ok', "✓ OK, {$abn} abandoned", 'green', [], "✓ {$abn} abandoned"]
            : ['ok', '✓ No vulns', 'green', [], '✓ no vulns'];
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

        if ($audit->total > 0) {
            $this->nPos++;
            $this->report->add($p->name, 'npm-audit', 'VULNERABLE', '',
                "{$audit->total} vulnerable packages (critical: {$audit->critical}, high: {$audit->high}, "
                . "moderate: {$audit->moderate}, low: {$audit->low})");
            $this->reportAdvisories($p, $audit->advisories);
            return ['problem', "✗ {$audit->total} pkg ({$audit->top()})", 'red', $audit->advisories,
                "✗ {$audit->total} pkg, {$audit->top()}"];
        }

        $this->nNeg++;
        $this->report->add($p->name, 'npm-audit', 'CLEAN');

        return ['ok', '✓ No vulns', 'green', [], '✓ no vulns'];
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function updatePart(Project $p, ProcessResult $r): array
    {
        [$state, $count, $error] = $this->readUpdateCheck($p, $r);

        switch ($state) {
            case 'timeout':
                $this->uFail++;
                return ['fail', '! Timed out', 'yellow', '! timeout'];
            case 'error':
                $this->uFail++;
                $this->errors[] = ["{$p->name} (composer update)", $error];
                return ['fail', '! Error', 'yellow', '! error'];
            case 'pending':
                $this->uPos++;
                return ['problem', "↑ {$count} pkg", 'red', "↑ {$count} packages"];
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

        $this->summary('red', 'Composer: vulnerable', $this->cPos, $total);
        $this->summary('green', 'Composer: clean', $this->cNeg, $total);
        if ($this->cFail > 0) {
            $this->summary('yellow', 'Composer: unchecked', $this->cFail, $total);
        }

        $npmTotal = $this->nPos + $this->nNeg + $this->nFail + $this->nSkip;

        if ($npmTotal > 0) {
            $f->thin();
            $this->summary('red', 'npm: vulnerable', $this->nPos, $npmTotal);
            $this->summary('green', 'npm: clean', $this->nNeg, $npmTotal);
            if ($this->nFail > 0) {
                $this->summary('yellow', 'npm: unchecked', $this->nFail, $npmTotal);
            }
            if ($this->nSkip > 0) {
                $this->summary('gray', 'npm: no lock file', $this->nSkip, $npmTotal);
            }
        }

        $f->thin();
        $this->summary('yellow', 'Updates available', $this->uPos, $total);
        $this->summary('green', 'No updates', $this->uNeg, $total);
        if ($this->uFail > 0) {
            $this->summary('yellow', 'Updates: unchecked', $this->uFail, $total);
        }

        $this->report->alert(
            $this->cPos + $this->nPos,
            "vulnerabilities: composer {$this->cPos} project(s), npm {$this->nPos} project(s)",
        );

        $this->closeSummary();
        $this->printDetails();
        $this->printErrors();

        $this->out->line();

        if ($this->cPos + $this->nPos > 0) {
            return 1;
        }

        return $this->cFail + $this->nFail + $this->uFail > 0 ? 2 : 0;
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

            $this->details[] = ['red', " {$g['source']} › {$g['package']}  ({$count} advisories{$top})"];
            $lines++;
            $shown++;

            foreach (array_slice($g['items'], 0, self::PER_PACKAGE) as $a) {
                $sev = $a->severity !== '' ? ' [' . Severity::label($a->severity) . ']' : '';
                $this->details[] = ['light', "     {$a->id}{$sev}  {$a->title}"];
                $lines++;
            }

            if ($count > self::PER_PACKAGE) {
                $this->details[] = ['gray', '     + ' . ($count - self::PER_PACKAGE) . ' more advisories'];
                $lines++;
            }
        }

        if ($shown < count($groups)) {
            $this->details[] = ['gray', ' ... and ' . (count($groups) - $shown) . ' more packages (all in the --report file)'];
        }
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
