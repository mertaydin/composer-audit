<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Project\Project;
use ComposerAudit\Runner\Task;
use ComposerAudit\Tools\Composer;

/**
 * update-check (formerly: --fast-update)
 *
 * Runs `composer update --dry-run` in each project (no files are changed)
 * and only reports whether updates are available.
 *
 * Exit code: 1 = updates available, 2 = some could not be checked, 0 = all up to date.
 */
final class UpdateCheckCommand extends ScanCommand
{
    private int $pos = 0;
    private int $neg = 0;
    private int $fail = 0;

    protected function title(): string
    {
        return 'COMPOSER UPDATE CHECK';
    }

    protected function mode(): string
    {
        return 'Fast update check (any updates?)';
    }

    protected function tileSize(): array
    {
        return [22, 1];
    }

    protected function tableHeader(): array
    {
        return [
            ['gray', 30, 'PROJECT'],
            ['gray', 34, 'RESULT'],
            ['gray', 6, '  TIME'],
        ];
    }

    protected function tasksFor(int $index, Project $p): array
    {
        return [
            new Task($index, 'composer-dryrun',
                Composer::command($p, $this->out, 'update', '--dry-run', '--no-interaction', '--no-ansi', '--no-scripts'),
                $p->dir),
        ];
    }

    protected function renderProject(int $i): void
    {
        $p = $this->projects[$i];
        $r = $this->result($i, 'composer-dryrun');

        [$state, $count, $error] = $this->readUpdateCheck($p, $r);

        // [table color, table text, tile color, tile text]
        switch ($state) {
            case 'timeout':
                $this->fail++;
                [$color, $text, $tColor, $tText] = ['yellow', '! Timeout', 'yellow', '! timeout'];
                break;
            case 'error':
                $this->fail++;
                $this->errors[] = [$p->name, $error];
                [$color, $text, $tColor, $tText] = ['yellow', "! Check failed (code: {$r->exitCode})", 'yellow', '! check failed'];
                break;
            case 'pending':
                $this->pos++;
                [$color, $text, $tColor, $tText] = ['red', "↑ Updates available ({$count} pkg)", 'yellow', "↑ {$count} packages"];
                break;
            default:
                $this->neg++;
                [$color, $text, $tColor, $tText] = ['green', '✓ No updates', 'green', '✓ up to date'];
        }

        if ($this->tiles !== null) {
            $this->tiles->add($tColor, $this->tileTitle($p), $this->runner->elapsed($i), [[$tColor, $tText]]);
            return;
        }

        $this->frame->row([
            ['white', 30, $p->shownName()],
            [$color, 34, $text],
            ['gray', 6, $this->elapsed($i, 6)],
        ]);
    }

    protected function finish(): int
    {
        $total = count($this->projects);

        $this->summary('red', 'Updates available', $this->pos, $total);
        $this->summary('green', 'No updates', $this->neg, $total);
        $this->summary('yellow', 'Unchecked', $this->fail, $total);

        $this->closeSummary();
        $this->printErrors();

        $this->out->line();

        if ($this->pos > 0) {
            return 1;
        }

        return $this->fail > 0 ? 2 : 0;
    }
}
