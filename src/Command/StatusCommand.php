<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\UpdateCheck;
use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Text;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\RunLog;
use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Process\Process;
use ComposerAudit\Runner\Signals;
use ComposerAudit\Support\EndOfSupport;

/**
 * Result of the last audit run, read from the run log (no scan).
 *
 *   status            last run, as a frame
 *   status --brief    a few lines, for the shell hook
 *   status --history  the last 20 runs
 *   status --watch    stays open and redraws when a run finishes (Ctrl+C quits);
 *                     with --brief it watches the small box
 *
 * Exit code: 1 = the last run found vulnerabilities, 0 = otherwise.
 */
final class StatusCommand implements Command
{
    /** A run older than this is reported as stale (the timer runs every 3 hours) */
    private const STALE_AFTER = 86400;

    /** Project names listed in --brief (the rest: "+N more") */
    private const BRIEF_NAMES = 6;

    /** Inner width of the --brief box (fits an 80-column terminal) */
    private const BRIEF_WIDTH = 70;

    /** --watch: how often the run log is checked (seconds) */
    private const WATCH_POLL = 2;

    /** --watch: redraw at least this often, so "x minutes ago" stays right (seconds) */
    private const WATCH_REDRAW = 30;

    public function __construct(private RunLog $log)
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        if ($args->has('history')) {
            return $this->history($out);
        }

        if ($args->has('watch')) {
            return $this->watch($out, $args->has('brief'));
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

    /**
     * Compact box for the shell hook; the border colour gives the state
     * (red: vulnerabilities, yellow: updates / blocked / not checked, green: clean).
     *
     *   ╭─ composer-audit ──────────────── 26.12 22:38 (just now) · favorites ─╮
     *   │ ✗ Vulnerable   shop (7 advisories)                                   │
     *   │ ↑ Updates      panel (2), web (4, 1 major)                           │
     *   ├──────────────────────────────────────────────────────────────────────┤
     *   │ Details: composer-audit status                                       │
     *   ╰──────────────────────────────────────────────────────────────────────╯
     *
     * @param array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>} $run
     */
    private function brief(Output $out, array $run): void
    {
        $w = self::BRIEF_WIDTH;
        $clean = self::clean($run);
        $stale = $this->age($run['time']) > self::STALE_AFTER;
        $support = EndOfSupport::group($run['support'] ?? [], date('Y-m-d'));
        $eol = $support[EndOfSupport::ENDED] !== [] || $support[EndOfSupport::ENDING] !== [];
        $border = match (true) {
            $run['vulnerable'] !== []      => 'red',
            !$clean || $stale || $eol      => 'yellow',
            default                        => 'green',
        };
        $b = $out->c($border);
        $r = $out->c('reset');

        $row = function (string $text, string $color = 'light') use ($out, $b, $r, $w): void {
            $out->line($b . '│ ' . $out->c($color) . Text::pad($text, $w) . $b . ' │' . $r);
        };
        $rule = function (string $left, string $right) use ($out, $b, $r, $w): void {
            $out->line($b . $left . str_repeat('─', $w + 2) . $right . $r);
        };

        // Top border with the title on the left and the time on the right
        $title = ' composer-audit ';
        $info = ' ' . $this->when($run['time']) . ' · ' . self::scope($run['scope']) . ' ';
        $fill = max(1, $w + 2 - 1 - Text::width($title) - Text::width($info) - 1);
        $out->line($b . '╭─' . $out->c('white') . $title . $b . str_repeat('─', $fill)
            . $out->c('gray') . $info . $b . '─╮' . $r);

        $section = function (string $icon, string $label, string $color, array $items, string $unit, array $notes = []) use ($row): void {
            if ($items === []) {
                return;
            }
            // Placeholder (private-use char, not whitespace) inside "name (n)" so a line never ends between the two
            $lines = array_map(
                static fn (string $l) => str_replace("\u{E000}", ' ', $l),
                Text::wrap(self::names($items, $unit, "\u{E000}", $notes), self::BRIEF_WIDTH - 15),
            );
            foreach ($lines as $i => $line) {
                $row(($i === 0 ? Text::pad("{$icon} {$label}", 15) : str_repeat(' ', 15)) . $line, $i === 0 ? $color : 'light');
            }
        };

        if ($clean) {
            $row('✓ No vulnerabilities, no updates (' . self::plural($run['projects'], 'project') . ')', 'green');
        } else {
            $section('✗', 'Vulnerable', 'red', $run['vulnerable'], 'advisory');
            $section('↑', 'Updates', 'yellow', $run['updates'], 'package', self::majorNotes($run));
            $section('!', 'Blocked', 'yellow', array_fill_keys($run['blocked'], 0), '');
            $section('!', 'Not checked', 'yellow', array_fill_keys($run['unchecked'], 0), '');
        }

        // End of support: "Laravel 10: shop, panel · PHP 8.1: api"
        foreach ([[EndOfSupport::ENDED, '✗', 'Unsupported', 'red'], [EndOfSupport::ENDING, '!', 'Ending soon', 'yellow']] as [$level, $icon, $label, $color]) {
            if ($support[$level] === []) {
                continue;
            }
            $parts = [];
            foreach ($support[$level] as $version => $g) {
                $date = $level === EndOfSupport::ENDING ? ' on ' . substr(SupportCalendar::date($g['until']), 0, 5) : '';
                $names = count($g['projects']) >= $run['projects'] && $run['projects'] > 1
                    ? "all {$run['projects']} projects"
                    : self::names(array_fill_keys($g['projects'], 0));
                $parts[] = str_replace(' ', "\u{E000}", $version . $date . ':') . ' ' . $names;
            }
            $lines = array_map(
                static fn (string $l) => str_replace("\u{E000}", ' ', $l),
                Text::wrap(implode(' · ', $parts), self::BRIEF_WIDTH - 15),
            );
            foreach ($lines as $i => $line) {
                $row(($i === 0 ? Text::pad("{$icon} {$label}", 15) : str_repeat(' ', 15)) . $line, $i === 0 ? $color : 'light');
            }
        }

        if ($stale) {
            $row('! No run for ' . $this->ago($run['time']) . ': is the timer on?', 'yellow');
            $row("  systemctl list-timers 'composer-audit@*'", 'gray');
        }

        if (!$clean || $eol) {
            $rule('├', '┤');
            $row('Details: composer-audit status'
                . ($run['vulnerable'] !== [] || $run['blocked'] !== [] ? ' · Fix: composer-audit fix' . self::scopeArgs($run['scope']) : ''), 'gray');
        }

        $rule('╰', '╯');
    }

    /** @param array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>} $run */
    private function full(Output $out, array $run): void
    {
        $f = new Frame($out);
        $f->header('LAST AUDIT RUN', $this->when($run['time']) . ' · ' . self::scope($run['scope']) . ' · ' . self::plural($run['projects'], 'project'));

        if (self::clean($run)) {
            $f->line('✓ No vulnerabilities, no updates.', 'green');
        }

        $section = function (string $title, string $color, array $items, string $unit, array $notes = []) use ($f): void {
            if ($items === []) {
                return;
            }
            $f->line($title, $color);
            foreach ($items as $name => $n) {
                $note = isset($notes[$name]) && $notes[$name] !== '' ? ': ' . $notes[$name] : '';
                $f->line('   ' . $name . ($unit !== '' ? '  (' . self::plural($n, $unit) . $note . ')' : ''), 'light');
            }
        };

        $kinds = [];
        foreach ($run['kinds'] as $name => $k) {
            $kinds[$name] = UpdateCheck::describe($k);
        }

        $section('✗ Vulnerabilities (' . self::plural(count($run['vulnerable']), 'project') . ')', 'red', $run['vulnerable'], 'advisory');
        $section('↑ Updates available (' . self::plural(count($run['updates']), 'project') . ')', 'yellow', $run['updates'], 'package', $kinds);
        $section('! Update blocked by security advisories (' . self::plural(count($run['blocked']), 'project') . ')', 'yellow', array_fill_keys($run['blocked'], 0), '');
        $section('! Could not be checked (' . self::plural(count($run['unchecked']), 'project') . ')', 'yellow', array_fill_keys($run['unchecked'], 0), '');

        $today = date('Y-m-d');
        $support = EndOfSupport::group($run['support'] ?? [], $today);

        foreach ($support[EndOfSupport::ENDED] as $version => $g) {
            $f->line("✗ {$version}: security fixes ended" . ($g['until'] !== '' ? ' ' . SupportCalendar::date($g['until']) : ''), 'red');
            $f->wrap(EndOfSupport::names($g['projects'], $run['projects']), 'light', 3);
        }

        foreach ($support[EndOfSupport::ENDING] as $version => $g) {
            $f->line("! {$version}: security fixes end " . SupportCalendar::date($g['until'])
                . ' (' . EndOfSupport::inDays(EndOfSupport::daysLeft($g['until'], $today)) . ')', 'yellow');
            $f->wrap(EndOfSupport::names($g['projects'], $run['projects']), 'light', 3);
        }

        if ($this->age($run['time']) > self::STALE_AFTER) {
            $f->thin();
            $f->line("! No run since then: is the timer enabled? systemctl list-timers 'composer-audit@*'", 'yellow');
        }

        $f->middle();
        $f->line('Details: composer-audit audit' . self::scopeArgs($run['scope']), 'gray');
        if ($run['vulnerable'] !== [] || $run['blocked'] !== []) {
            $f->line('Fix:     composer-audit fix' . self::scopeArgs($run['scope']), 'gray');
        }
        $f->line('History: composer-audit status --history', 'gray');
        $f->line('Log:     ' . $this->log->path(), 'gray');
        $f->bottom();
    }

    /**
     * Keeps the status on screen: redraws when the run log changes, when a
     * scheduled scan starts or ends, and every WATCH_REDRAW seconds.
     * Uses the terminal's alternate screen, so the shell comes back as it was.
     */
    private function watch(Output $out, bool $brief): int
    {
        if (!$out->isTty()) {
            $out->error('status --watch needs a terminal.');
            return 2;
        }

        Signals::install();

        $leave = static function (): void {
            fwrite(STDOUT, "\033[?25h\033[?1049l");   // cursor back, main screen back
        };
        $out->write("\033[?1049h\033[?25l");
        register_shutdown_function($leave);

        $unit = self::scanUnit();
        $seen = null;
        $drawn = 0;

        while (!Signals::interrupted()) {
            $running = $unit !== null && self::active($unit);
            $state = $this->logState() . '|' . (int) $running;

            if ($state !== $seen || time() - $drawn >= self::WATCH_REDRAW) {
                $screen = $out->capture(function () use ($out, $brief, $running, $unit): void {
                    $run = $this->log->last()[0] ?? null;

                    if ($run === null) {
                        $f = new Frame($out);
                        $f->header('LAST AUDIT RUN', 'waiting for the first run');
                        $f->line('No audit run recorded yet (' . $this->log->path() . ').', 'light');
                        $f->bottom();
                    } elseif ($brief) {
                        $this->brief($out, $run);
                    } else {
                        $this->full($out, $run);
                    }

                    $out->line();
                    if ($running) {
                        $out->colored('cyan', '● Scan running (' . $unit . ')');
                    }
                    $out->colored('gray', 'Watching · updated ' . date('H:i:s') . ' · Ctrl+C to quit');
                });

                // Home, every line cleared to its end, then the rest of the screen: no flicker
                $out->write("\033[H" . str_replace("\n", "\033[K\n", $screen) . "\033[J");
                $seen = $state;
                $drawn = time();
            }

            for ($i = 0; $i < self::WATCH_POLL * 4 && !Signals::interrupted(); $i++) {
                usleep(250000);
            }
        }

        $leave();
        Signals::restore();

        return 0;
    }

    /** Size and modification time of the run log ('' when it does not exist yet). */
    private function logState(): string
    {
        clearstatcache(true, $this->log->path());
        $stat = @stat($this->log->path());

        return $stat === false ? '' : $stat['size'] . ':' . $stat['mtime'];
    }

    /** The scheduled scan's systemd unit for this user, or null without systemd. */
    private static function scanUnit(): ?string
    {
        if (Process::which('systemctl') === null || !is_dir('/run/systemd/system')) {
            return null;
        }

        $user = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null;
        $user ??= getenv('USER') ?: null;

        return $user !== null ? "composer-audit@{$user}.service" : null;
    }

    /** A oneshot scan is "activating" while it runs, then "inactive". */
    private static function active(string $unit): bool
    {
        $state = trim((string) shell_exec('systemctl is-active ' . escapeshellarg($unit) . ' 2>/dev/null'));

        return in_array($state, ['active', 'activating', 'reloading'], true);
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
        $ago = $this->age($time) < 120 ? 'just now' : $this->ago($time) . ' ago';

        return date('d.m H:i', (int) strtotime($time)) . " ({$ago})";
    }

    /** "5 min", "2 h", "3 days" */
    private function ago(string $time): string
    {
        $age = $this->age($time);

        return match (true) {
            $age < 3600   => max(1, intdiv($age, 60)) . ' min',
            $age < 86400  => intdiv($age, 3600) . ' h',
            default       => self::plural(intdiv($age, 86400), 'day'),
        };
    }

    private function age(string $time): int
    {
        return max(0, time() - (int) strtotime($time));
    }

    /** @param array{vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, blocked: list<string>} $run */
    private static function clean(array $run): bool
    {
        return $run['vulnerable'] === [] && $run['updates'] === [] && $run['unchecked'] === [] && $run['blocked'] === [];
    }

    /**
     * "1 major" for projects with major updates (shown next to the count).
     *
     * @return array<string, string>
     */
    private static function majorNotes(array $run): array
    {
        $notes = [];

        foreach ($run['kinds'] as $name => $k) {
            if (($k['major'] ?? 0) > 0) {
                $notes[$name] = $k['major'] . ' major';
            }
        }

        return $notes;
    }

    /** The run's selection as options: " --favorites", " --only a,b" or "" */
    private static function scopeArgs(string $scope): string
    {
        return match (true) {
            str_starts_with($scope, 'only:') => ' --only ' . substr($scope, 5),
            $scope === 'favorites'           => ' --favorites',
            default                          => '',
        };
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
    private static function names(array $items, string $unit = '', string $space = ' ', array $notes = []): string
    {
        $shown = [];
        $single = count($items) === 1 && $unit !== '';

        foreach (array_slice($items, 0, self::BRIEF_NAMES, true) as $name => $n) {
            $note = isset($notes[$name]) ? ',' . $space . str_replace(' ', $space, $notes[$name]) : '';
            $shown[] = match (true) {
                $n <= 0  => (string) $name,
                $single  => "{$name}{$space}(" . str_replace(' ', $space, self::plural($n, $unit)) . $note . ')',
                default  => "{$name}{$space}({$n}{$note})",
            };
        }

        $more = count($items) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? " +{$more}{$space}more" : '');
    }

    private static function plural(int $n, string $word): string
    {
        $plural = $word === 'advisory' ? 'advisories' : $word . 's';

        return $n . ' ' . ($n === 1 ? $word : $plural);
    }
}
