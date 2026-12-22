<?php

declare(strict_types=1);

namespace ComposerAudit\Runner;

use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Text;
use ComposerAudit\Php\PhpSwitcher;
use ComposerAudit\Process\RunningProcess;
use ComposerAudit\Project\Project;

/**
 * Runs tasks with at most $jobs in parallel (run_tasks in the old .sh).
 *
 * - When all tasks of a project finish, $onProjectDone(project_index) is called;
 *   results are always shown in project order.
 * - Tasks of projects that need the system PHP switched are moved to the end
 *   and run alone (because the PHP switch affects everyone).
 * - A progress line (spinner) is shown in the terminal.
 * - Ctrl+C: running commands are stopped, PHP is switched back, exit code 130.
 */
final class ParallelRunner
{
    private const FRAMES = ['|', '/', '-', '\\'];

    /** @var array<int, float> */
    private array $started = [];

    /** @var array<int, float> */
    private array $finished = [];

    public function __construct(
        private Output $out,
        private int $jobs,
        private int $timeout,
        private ?PhpSwitcher $switcher = null,
    ) {
    }

    /**
     * @param list<Project> $projects
     * @param list<Task> $tasks
     * @param callable(int): void $onProjectDone
     */
    public function run(array $projects, array $tasks, callable $onProjectDone): void
    {
        $left = array_fill(0, count($projects), 0);

        foreach ($tasks as $t) {
            $left[$t->project]++;
        }

        $exclusive = fn (int $p): bool => $this->switcher?->needsSwitch($projects[$p]) ?? false;

        // Projects that need a PHP switch go last
        $order = array_merge(
            array_values(array_filter($tasks, fn (Task $t) => !$exclusive($t->project))),
            array_values(array_filter($tasks, fn (Task $t) => $exclusive($t->project))),
        );

        $total = count($order);
        $next = 0;
        $done = 0;
        $nextRender = 0;
        $switched = null;
        /** @var list<Task> $running */
        $running = [];
        $tick = 0;
        $lastSpin = 0.0;

        Signals::install();

        while (true) {

            if (Signals::interrupted()) {
                $this->abort($running);
            }

            // ---------------- start new tasks if there is a free slot ----------------

            while (count($running) < $this->jobs && $next < $total) {

                $t = $order[$next];
                $p = $t->project;

                if ($exclusive($p)) {
                    if ($switched !== $p) {
                        if ($running !== []) {
                            break;                   // let everything running finish first
                        }
                        $this->clearSpinner();
                        $this->switcher->switchTo($projects[$p]);
                        $switched = $p;
                    }
                } elseif ($switched !== null) {
                    if ($running !== []) {
                        break;
                    }
                    $this->switcher->back();
                    $switched = null;
                }

                $t->process = RunningProcess::start($t->command, $t->cwd, $this->timeout, $t->env);
                $this->started[$p] ??= microtime(true);

                $running[] = $t;
                $next++;
            }

            // ---------------- wait for output (also the spinner interval) ----------------

            $streams = [];

            foreach ($running as $t) {
                array_push($streams, ...$t->process->streams());
            }

            if ($streams !== []) {
                $write = null;
                $except = null;

                if (@stream_select($streams, $write, $except, 0, 150_000) > 0) {
                    foreach ($running as $t) {
                        $t->process->read();
                    }
                }
            } elseif ($running !== []) {
                usleep(150_000);
            }

            // ---------------- collect finished tasks ----------------

            foreach ($running as $k => $t) {

                if (!$t->process->poll()) {
                    continue;
                }

                $t->result = $t->process->result();
                unset($running[$k]);
                $done++;

                if (--$left[$t->project] === 0) {
                    $this->finished[$t->project] = microtime(true);
                }
            }

            $running = array_values($running);

            // ---------------- show projects whose turn has come ----------------

            while ($nextRender < count($projects) && $left[$nextRender] === 0) {
                $this->clearSpinner();
                $onProjectDone($nextRender);
                $nextRender++;
            }

            if ($nextRender >= count($projects) && $done >= $total) {
                break;
            }

            // ---------------- progress line ----------------

            if ($this->out->isTty() && microtime(true) - $lastSpin >= 0.15) {

                $lastSpin = microtime(true);

                $names = $this->switcher?->active() !== null
                    ? '[php: ' . basename((string) $this->switcher->active()) . '] '
                    : '';

                foreach ($running as $t) {
                    $names .= $projects[$t->project]->name . ' ';
                }

                $this->out->write(sprintf(
                    "\r\033[K%s  %s [%d/%d] %s%s%s",
                    $this->out->c('yellow'),
                    self::FRAMES[$tick++ % 4],
                    $done,
                    $total,
                    $this->out->c('gray'),
                    Text::pad($names, 58),
                    $this->out->c('reset'),
                ));
            }
        }

        $this->clearSpinner();
        $this->switcher?->back();
    }

    /** Project duration ("12s"); "-" if no task ran. */
    public function elapsed(int $project): string
    {
        if (!isset($this->started[$project], $this->finished[$project])) {
            return '-';
        }

        return (int) round($this->finished[$project] - $this->started[$project]) . 's';
    }

    private function clearSpinner(): void
    {
        if ($this->out->isTty()) {
            $this->out->write("\r\033[K");
        }
    }

    /** @param list<Task> $running */
    private function abort(array $running): never
    {
        foreach ($running as $t) {
            $t->process->terminate();
        }

        // Switch PHP back (shutdown does it too; done here for message order)
        $this->switcher?->back();

        Signals::exitCancelled($this->out);
    }
}
