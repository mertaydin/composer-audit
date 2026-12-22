<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\Outdated;
use ComposerAudit\Audit\OutdatedPackage;
use ComposerAudit\Cli\Text;
use ComposerAudit\Project\Project;
use ComposerAudit\Runner\Task;
use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;

/**
 * outdated (formerly: --outdated)
 *
 * `composer outdated --direct`: for packages listed in composer.json only, how
 * many versions each is behind and whether the gap is major / minor / patch.
 *
 * Exit code: 1 = outdated packages found, 2 = some projects could not be checked, 0 = all up to date.
 */
final class OutdatedCommand extends ScanCommand
{
    private int $behind = 0;
    private int $current = 0;
    private int $fail = 0;
    private int $major = 0;
    private int $minor = 0;
    private int $patch = 0;

    /** @var list<array{0: string, 1: list<OutdatedPackage>}> [project name, packages] */
    private array $details = [];

    protected function title(): string
    {
        return 'COMPOSER OUTDATED PACKAGES';
    }

    protected function mode(): string
    {
        return 'Outdated direct dependencies';
    }

    protected function tileSize(): array
    {
        return [25, 2];
    }

    protected function tableHeader(): array
    {
        return [
            ['gray', 26, 'PROJECT'],
            ['gray', 7, Text::lpad('MAJOR', 5)],
            ['gray', 7, Text::lpad('MINOR', 5)],
            ['gray', 7, Text::lpad('PATCH', 5)],
            ['gray', 21, 'STATUS'],
        ];
    }

    protected function tasksFor(int $index, Project $p): array
    {
        return [
            new Task($index, 'composer-outdated',
                Composer::command($p, $this->out, 'outdated', '--direct', '--format=json', '--no-interaction', '--no-ansi'),
                $p->dir),
        ];
    }

    protected function renderProject(int $i): void
    {
        $p = $this->projects[$i];
        $r = $this->result($i, 'composer-outdated');
        $maj = $min = $pat = 0;
        $count = 0;
        $failed = false;

        if (self::timedOut($r)) {

            $this->fail++;
            $failed = true;
            $this->report->add($p->name, 'outdated', 'TIMEOUT');
            [$color, $text] = ['yellow', '! Timeout'];

        } elseif (($outdated = Outdated::parse($r->stdout)) === null) {

            $this->fail++;
            $failed = true;
            $error = ErrorSummary::of($r->stderr . "\n" . $r->stdout);
            $this->errors[] = [$p->name, $error];
            $this->report->add($p->name, 'outdated', 'ERROR', '', $error);
            [$color, $text] = ['yellow', '! Error (see below)'];

        } else {

            $count = count($outdated->packages);
            $maj = $outdated->count(OutdatedPackage::MAJOR);
            $min = $outdated->count(OutdatedPackage::MINOR);
            $pat = $outdated->count(OutdatedPackage::PATCH);

            if ($count === 0) {
                $this->current++;
                $this->report->add($p->name, 'outdated', 'UP TO DATE');
                [$color, $text] = ['green', '✓ Up to date'];
            } else {
                $this->behind++;
                [$color, $text] = [$maj > 0 ? 'red' : 'yellow', "↑ {$count} packages behind"];
                $this->details[] = [$p->shownName(), $outdated->packages];
                $this->report->add($p->name, 'outdated', 'OUTDATED', '', "major: {$maj}, minor: {$min}, patch: {$pat}");

                foreach ($outdated->packages as $pkg) {
                    $this->report->add($p->name, 'outdated', $pkg->kind, $pkg->name,
                        "{$pkg->version} → {$pkg->latest}"
                        . ($pkg->diff !== null ? " (+{$pkg->diff})" : '')
                        . match ($pkg->abandoned) {
                            ''      => '',
                            'yes'   => ' · abandoned',
                            default => " · abandoned (use: {$pkg->abandoned})",
                        });
                }
            }
        }

        $this->major += $maj;
        $this->minor += $min;
        $this->patch += $pat;

        if ($this->tiles !== null) {
            $this->addTile($i, $p, $failed, $count, $maj, $min, $pat, $text);
            return;
        }

        $this->frame->row([
            ['white', 26, $p->shownName()],
            [$maj > 0 ? 'red' : 'gray', 7, Text::lpad((string) $maj, 5)],
            [$min > 0 ? 'yellow' : 'gray', 7, Text::lpad((string) $min, 5)],
            [$pat > 0 ? 'green' : 'gray', 7, Text::lpad((string) $pat, 5)],
            [$color, 21, $text],
        ]);
    }

    /** green: up to date; yellow: outdated packages or could not be checked */
    private function addTile(int $i, Project $p, bool $failed, int $count, int $maj, int $min, int $pat, string $text): void
    {
        if ($failed) {
            $color = 'yellow';
            $rows = [['yellow', str_contains($text, 'Timeout') ? '! timeout' : '! not checked'], ['gray', '']];
        } elseif ($count === 0) {
            $color = 'green';
            $rows = [['green', '✓ up to date'], ['gray', 'major 0  minor 0  patch 0']];
        } else {
            $color = 'yellow';
            $counts = "major {$maj}  minor {$min}  patch {$pat}";
            if (Text::width($counts) > 25) {
                $counts = "major {$maj} minor {$min} patch {$pat}";
            }
            $rows = [['yellow', "↑ {$count} packages behind"], ['light', $counts]];
        }

        $this->tiles->add($color, $this->tileTitle($p), $this->runner->elapsed($i), $rows);
    }

    protected function finish(): int
    {
        $f = $this->frame;
        $total = count($this->projects);

        $this->summary('yellow', 'With outdated packages', $this->behind, $total);
        $this->summary('green', 'Fully up to date', $this->current, $total);
        if ($this->fail > 0) {
            $this->summary('yellow', 'Unchecked', $this->fail, $total);
        }

        $f->thin();
        $f->line("Total behind: {$this->major} major · {$this->minor} minor · {$this->patch} patch");

        $this->report->summary('Total major', $this->major);
        $this->report->summary('Total minor', $this->minor);
        $this->report->summary('Total patch', $this->patch);

        $this->closeSummary(false);
        $this->printDetails();
        $this->printErrors();

        $this->out->line();

        if ($this->behind > 0) {
            return 1;
        }

        return $this->fail > 0 ? 2 : 0;
    }

    private function printDetails(): void
    {
        if ($this->details === []) {
            return;
        }

        $f = $this->frame;
        $f->header('PACKAGE DETAILS');
        $f->row([['gray', 34, '  PACKAGE'], ['gray', 23, 'INSTALLED → LATEST'], ['gray', 13, 'GAP']]);

        foreach ($this->details as [$name, $packages]) {

            $f->thin();
            $f->line($name, 'white');

            foreach ($packages as $pkg) {

                [$kColor, $kText] = match ($pkg->kind) {
                    OutdatedPackage::MAJOR => ['red', "MAJOR +{$pkg->diff}"],
                    OutdatedPackage::MINOR => ['yellow', "minor +{$pkg->diff}"],
                    OutdatedPackage::PATCH => ['green', "patch +{$pkg->diff}"],
                    OutdatedPackage::DEV   => ['gray', 'dev'],
                    default                => ['gray', 'other'],
                };

                if ($pkg->abandoned !== '') {
                    $kText .= ' · ABAND';
                }

                $f->row([
                    ['light', 34, "  {$pkg->name}"],
                    ['light', 23, "{$pkg->version} → {$pkg->latest}"],
                    [$kColor, 13, $kText],
                ]);
            }
        }

        $f->bottom();
    }
}
