<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\ScanHeader;
use ComposerAudit\Cli\Tiles;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Php\PhpSwitcher;
use ComposerAudit\Audit\UpdateCheck;
use ComposerAudit\Process\ProcessResult;
use ComposerAudit\Project\Project;
use ComposerAudit\Project\ProjectFinder;
use ComposerAudit\Runner\ParallelRunner;
use ComposerAudit\Runner\Task;
use ComposerAudit\Tools\ErrorSummary;

/**
 * Shared flow of the commands that scan projects in parallel:
 *
 *   find projects → header → table header (or --square) → run in parallel,
 *   renderProject() as each project finishes → open summary frame → finish()
 *
 * Subclasses define the tasks, the row/tile and the summary.
 */
abstract class ScanCommand implements Command
{
    protected Args $args;
    protected Output $out;
    protected Config $config;
    protected Report $report;
    protected Frame $frame;
    protected ParallelRunner $runner;
    protected ?Tiles $tiles = null;

    /** @var list<Project> */
    protected array $projects = [];

    /** @var array<int, array<string, Task>> project index => kind => task */
    protected array $tasks = [];

    /** @var list<array{0: string, 1: string}> unchecked: [title, reason] */
    protected array $errors = [];

    abstract protected function title(): string;

    abstract protected function mode(): string;

    /** @return array{0: int, 1: int} --square: [tile inner width, line count] */
    abstract protected function tileSize(): array;

    /** @return list<array{0: string, 1: int, 2: string}> table header [color, width, text] */
    abstract protected function tableHeader(): array;

    /** @return list<Task> */
    abstract protected function tasksFor(int $index, Project $project): array;

    abstract protected function renderProject(int $index): void;

    /** The summary frame arrives open; closes it, prints extra sections, returns the exit code. */
    abstract protected function finish(): int;

    /** Called before tasks are created (e.g. to read options) */
    protected function prepare(): void
    {
    }

    /** Table view: extra lines between the header frame and the table header */
    protected function beforeTable(): void
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $this->args = $args;
        $this->out = $out;
        $this->config = $config;
        $this->report = $report;
        $this->frame = new Frame($out);

        $list = (new ProjectFinder($config))->find($args->only(), $args->has('favorites'));

        foreach ($list->notFound as $name) {
            $out->error("Project not found (no composer.json or no directory): {$name}");
        }

        if ($list->count() === 0) {
            $out->error("No project with a composer.json matching the selection found in {$config->baseDir()}.");
            return 2;
        }

        $this->projects = $list->projects;
        $jobs = (int) ($args->value('jobs') ?? $config->jobs());

        $this->runner = new ParallelRunner($out, $jobs, $config->timeout(), new PhpSwitcher($config, $out));

        $this->prepare();

        $report->mode = $this->mode();
        $report->filter = ScanHeader::filter($args);
        $report->projectCount = $list->count();

        // ---------------- header ----------------

        if ($out->isTty()) {
            $out->write("\033[H\033[2J");    // clear the screen
        }

        ScanHeader::render($this->frame, $this->title(), $this->mode(), $config, $list, $args, $jobs);

        if ($args->has('square')) {
            [$width, $lines] = $this->tileSize();
            $this->frame->bottom();
            $out->line();
            $this->tiles = new Tiles($out, $width, $lines);
        } else {
            $this->frame->middle();
            $this->beforeTable();
            $this->frame->row($this->tableHeader());
            $this->frame->thin();
        }

        // ---------------- scan ----------------

        $all = [];

        foreach ($this->projects as $i => $p) {
            foreach ($this->tasksFor($i, $p) as $t) {
                $this->tasks[$i][$t->kind] = $t;
                $all[] = $t;
            }
        }

        $this->runner->run($this->projects, $all, function (int $i): void {
            $this->renderProject($i);
        });

        // ---------------- open summary frame ----------------

        if ($this->tiles !== null) {
            $this->tiles->flush();
            $out->line();
            $this->frame->top();
        } else {
            $this->frame->middle();
        }

        return $this->finish();
    }

    // ============================================================
    // HELPERS FOR SUBCLASSES
    // ============================================================

    /** Summary line: printed with a bar and added to the report */
    protected function summary(string $color, string $label, int $value, int $total): void
    {
        $this->frame->summary($color, $label, $value, $total);
        $this->report->summary($label, $value, $total);
    }

    protected function result(int $index, string $kind): ?ProcessResult
    {
        return $this->tasks[$index][$kind]->result ?? null;
    }

    protected static function timedOut(ProcessResult $r): bool
    {
        return $r->timedOut || $r->exitCode === 137;
    }

    /**
     * Reads the composer update --dry-run result and adds it to the report.
     *
     * @return array{0: string, 1: int, 2: string} [ok|pending|timeout|error, package count, error summary]
     */
    protected function readUpdateCheck(Project $p, ProcessResult $r): array
    {
        if (self::timedOut($r)) {
            $this->report->add($p->name, 'composer-update', 'TIMEOUT');
            return ['timeout', 0, ''];
        }

        if ($r->exitCode !== 0) {
            $error = ErrorSummary::of($r->stderr . "\n" . $r->stdout);
            $this->report->add($p->name, 'composer-update', 'ERROR', '', $error);
            return ['error', 0, $error];
        }

        // Composer writes package operations to stderr
        $check = UpdateCheck::parse($r->stdout . "\n" . $r->stderr);

        if ($check->count === 0) {
            $this->report->add($p->name, 'composer-update', 'UP TO DATE');
            return ['ok', 0, ''];
        }

        $this->report->add($p->name, 'composer-update', 'UPDATES AVAILABLE', '', "{$check->count} packages");

        foreach ($check->packages as $pkg) {
            $this->report->add($p->name, 'composer-update', 'UPDATES AVAILABLE', $pkg['name'], "{$pkg['from']} → {$pkg['to']}");
        }

        return ['pending', $check->count, ''];
    }

    /** Right-aligned duration for a table row */
    protected function elapsed(int $index, int $width): string
    {
        return str_pad($this->runner->elapsed($index), $width, ' ', STR_PAD_LEFT);
    }

    /** "Total time" line and frame end ($separator: thin line first) */
    protected function closeSummary(bool $separator = true): void
    {
        $seconds = (int) round(microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']);

        $text = $seconds >= 60
            ? intdiv($seconds, 60) . 'm ' . ($seconds % 60) . 's'
            : "{$seconds}s";

        if ($separator) {
            $this->frame->thin();
        }

        $this->frame->line("Total time: {$text}", 'gray');
        $this->frame->bottom();
    }

    protected function printErrors(): void
    {
        if ($this->errors === []) {
            return;
        }

        $f = $this->frame->withBorder('yellow');
        $f->header('UNCHECKED');

        foreach ($this->errors as [$name, $reason]) {
            $f->line($name, 'white');
            $f->wrap($reason, 'light', 3);
        }

        $f->bottom();
    }

    /** Tile title: favorites with ★, others without leading spaces */
    protected function tileTitle(Project $p): string
    {
        return ltrim($p->shownName());
    }
}
