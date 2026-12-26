<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\RunLog;

/**
 * Result of the last audit run, read from the run log (no scan).
 *
 *   status            last run, as a frame
 *   status --brief    a few lines, for the shell hook
 *   status --history  the last 20 runs
 *
 * Exit code: 1 = the last run found vulnerabilities, 0 = otherwise.
 */
final class StatusCommand implements Command
{
    /** A run older than this is reported as stale (the timer runs every 3 hours) */
    private const STALE_AFTER = 86400;

    /** Project names listed per line in --brief */
    private const BRIEF_NAMES = 4;

    public function __construct(private RunLog $log)
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        if ($args->has('history')) {
            return $this->history($out);
        }

        $run = $this->log->last()[0] ?? null;

        if ($run === null) {
            if (!$args->has('brief')) {
                $out->line('No audit run recorded yet (' . $this->log->path() . ').');
                $out->line('Run "composer-audit audit", or enable the timer: sudo systemctl enable --now composer-audit@$USER.timer');
            }
            return 0;
        }

        $args->has('brief') ? $this->brief($out, $run) : $this->full($out, $run);

        return $run['vulnerable'] !== [] ? 1 : 0;
    }

    /** @param array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>} $run */
    private function brief(Output $out, array $run): void
    {
        $head = $out->c('gray') . 'composer-audit · ' . $this->when($run['time']) . ' · ' . self::scope($run['scope']) . $out->c('reset');

        if ($run['vulnerable'] === [] && $run['updates'] === [] && $run['unchecked'] === []) {
            $out->line($head . ' · ' . $out->c('green') . '✓ no vulnerabilities, no updates' . $out->c('reset'));
        } else {
            $out->line($head);

            if ($run['vulnerable'] !== []) {
                $out->line('  ' . $out->c('red') . '✗ ' . self::plural(count($run['vulnerable']), 'project') . ' with vulnerabilities: '
                    . $out->c('reset') . self::names($run['vulnerable']));
            }
            if ($run['updates'] !== []) {
                $out->line('  ' . $out->c('yellow') . '↑ ' . self::plural(count($run['updates']), 'project') . ' with updates: '
                    . $out->c('reset') . self::names($run['updates']));
            }
            if ($run['unchecked'] !== []) {
                $out->line('  ' . $out->c('yellow') . '! ' . self::plural(count($run['unchecked']), 'project') . ' not checked: '
                    . $out->c('reset') . self::names(array_fill_keys($run['unchecked'], 0)));
            }

            $out->line('  ' . $out->c('gray') . '→ composer-audit status' . $out->c('reset'));
        }

        if ($this->age($run['time']) > self::STALE_AFTER) {
            $out->line('  ' . $out->c('yellow') . '! No run since ' . $this->when($run['time'])
                . ': is the timer enabled? (systemctl list-timers \'composer-audit@*\')' . $out->c('reset'));
        }
    }

    /** @param array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>} $run */
    private function full(Output $out, array $run): void
    {
        $f = new Frame($out);
        $f->header('LAST AUDIT RUN', $this->when($run['time']) . ' · ' . self::scope($run['scope']) . ' · ' . self::plural($run['projects'], 'project'));

        if ($run['vulnerable'] === [] && $run['updates'] === [] && $run['unchecked'] === []) {
            $f->line('✓ No vulnerabilities, no updates.', 'green');
        }

        $section = function (string $title, string $color, array $items, string $unit) use ($f): void {
            if ($items === []) {
                return;
            }
            $f->line($title, $color);
            foreach ($items as $name => $n) {
                $f->line('   ' . $name . ($unit !== '' ? '  (' . self::plural($n, $unit) . ')' : ''), 'light');
            }
        };

        $section('✗ Vulnerabilities (' . self::plural(count($run['vulnerable']), 'project') . ')', 'red', $run['vulnerable'], 'advisory');
        $section('↑ Updates available (' . self::plural(count($run['updates']), 'project') . ')', 'yellow', $run['updates'], 'package');
        $section('! Could not be checked (' . self::plural(count($run['unchecked']), 'project') . ')', 'yellow', array_fill_keys($run['unchecked'], 0), '');

        if ($this->age($run['time']) > self::STALE_AFTER) {
            $f->thin();
            $f->line("! No run since then: is the timer enabled? systemctl list-timers 'composer-audit@*'", 'yellow');
        }

        $f->middle();
        $again = match (true) {
            str_starts_with($run['scope'], 'only:') => 'composer-audit audit --only ' . substr($run['scope'], 5),
            $run['scope'] === 'favorites'           => 'composer-audit audit --favorites',
            default                                 => 'composer-audit audit',
        };
        $f->line("Details: {$again}", 'gray');
        $f->line('History: composer-audit status --history', 'gray');
        $f->line('Log:     ' . $this->log->path(), 'gray');
        $f->bottom();
    }

    private function history(Output $out): int
    {
        $runs = $this->log->last(20);

        if ($runs === []) {
            $out->line('No audit run recorded yet (' . $this->log->path() . ').');
            return 0;
        }

        $f = new Frame($out);
        $f->header('AUDIT HISTORY', 'last ' . count($runs) . ' runs, newest first');
        $f->row([['gray', 18, 'TIME'], ['gray', 14, 'SCOPE'], ['gray', 12, 'VULNERABLE'], ['gray', 10, 'UPDATES'], ['gray', 9, 'UNCHECKED']]);
        $f->thin();

        foreach (array_reverse($runs) as $r) {
            $v = count($r['vulnerable']);
            $u = count($r['updates']);
            $c = count($r['unchecked']);
            $f->row([
                ['light', 18, date('d.m.Y H:i', (int) strtotime($r['time']))],
                ['light', 14, self::scope($r['scope'])],
                [$v > 0 ? 'red' : 'green', 12, "{$v}/{$r['projects']}"],
                [$u > 0 ? 'yellow' : 'green', 10, "{$u}/{$r['projects']}"],
                [$c > 0 ? 'yellow' : 'gray', 9, (string) $c],
            ]);
        }

        $f->bottom();

        return 0;
    }

    /** "27.12 09:00 (2 h ago)" */
    private function when(string $time): string
    {
        $age = $this->age($time);

        $ago = match (true) {
            $age < 120    => 'just now',
            $age < 3600   => intdiv($age, 60) . ' min ago',
            $age < 86400  => intdiv($age, 3600) . ' h ago',
            default       => self::plural(intdiv($age, 86400), 'day') . ' ago',
        };

        return date('d.m H:i', (int) strtotime($time)) . " ({$ago})";
    }

    private function age(string $time): int
    {
        return max(0, time() - (int) strtotime($time));
    }

    private static function scope(string $scope): string
    {
        return match (true) {
            $scope === 'all'                  => 'all projects',
            str_starts_with($scope, 'only:')  => substr($scope, 5),
            default                           => $scope,
        };
    }

    /** @param array<string, int> $items */
    private static function names(array $items): string
    {
        $shown = [];

        foreach (array_slice($items, 0, self::BRIEF_NAMES, true) as $name => $n) {
            $shown[] = $n > 0 ? "{$name} ({$n})" : $name;
        }

        $more = count($items) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? " +{$more} more" : '');
    }

    private static function plural(int $n, string $word): string
    {
        $plural = $word === 'advisory' ? 'advisories' : $word . 's';

        return $n . ' ' . ($n === 1 ? $word : $plural);
    }
}
