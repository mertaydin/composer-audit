<?php

declare(strict_types=1);

namespace ComposerAudit\Report;

use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Support\EndOfSupport;
use ComposerAudit\Audit\UpdateCheck;

/**
 * The digest: what the audit runs of the last N days add up to, read from
 * audit.log (no scan). Used by the digest command for the terminal, the
 * e-mail, the webhook and the HTML page.
 *
 *   now        the latest run: vulnerable projects, updates, blocked, unchecked
 *   changes    vulnerable projects that appeared or were resolved in the
 *              period (first vs. latest run of the latest run's scope, so a
 *              favorites run is not compared with an all-projects run)
 *   period     projects that were vulnerable in any run, checks that failed,
 *              days without a run (timer off, machine down)
 *   daily      per day: runs, and the highest number of vulnerable and
 *              updatable projects
 */
final class Digest
{
    /** @var list<array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}> */
    public readonly array $runs;

    /** @var array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}|null */
    public readonly ?array $latest;

    /** @var array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}|null first run with the latest run's scope */
    public readonly ?array $first;

    /** @var array<string, int> project => advisories now, for projects not vulnerable at the start */
    public readonly array $appeared;

    /** @var array<string, int> project => advisories at the start, for projects no longer vulnerable */
    public readonly array $resolved;

    /** @var array<string, array{max: int, runs: int}> project => most advisories in one run, runs in which it was vulnerable */
    public readonly array $everVulnerable;

    /** @var array<string, int> project => runs in which a check could not run */
    public readonly array $failedChecks;

    /** @var array<string, array{runs: int, vulnerable: int, updates: int}> 'Y-m-d' => counts, oldest first, one entry per day of the period */
    public readonly array $daily;

    /** @var list<string> 'Y-m-d' of the days without any run (days before the log starts do not count) */
    public readonly array $missingDays;

    /** @var string|null 'Y-m-d' of the first run in the log, when that is inside the period */
    public readonly ?string $logStart;

    /**
     * @param list<array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}> $runs oldest first
     * @param int $days length of the period
     * @param int $now end of the period (Unix time)
     * @param string|null $firstEver 'Y-m-d H:i:s' of the first run in the whole log (null: no run at all)
     */
    public function __construct(array $runs, public readonly int $days, public readonly int $now, ?string $firstEver = null)
    {
        $this->runs = $runs;
        $this->latest = $runs !== [] ? $runs[count($runs) - 1] : null;

        $first = null;
        foreach ($runs as $run) {
            if ($run['scope'] === $this->latest['scope']) {
                $first = $run;
                break;
            }
        }
        $this->first = $first;

        $now0 = $this->latest['vulnerable'] ?? [];
        $start = $first['vulnerable'] ?? [];
        $this->appeared = array_diff_key($now0, $start);
        $this->resolved = array_diff_key($start, $now0);

        $ever = [];
        $failed = [];
        $daily = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $daily[date('Y-m-d', $now - $i * 86400)] = ['runs' => 0, 'vulnerable' => 0, 'updates' => 0];
        }

        foreach ($runs as $run) {

            foreach ($run['vulnerable'] as $project => $n) {
                $ever[$project] = [
                    'max'  => max($ever[$project]['max'] ?? 0, $n),
                    'runs' => ($ever[$project]['runs'] ?? 0) + 1,
                ];
            }

            foreach ($run['unchecked'] as $project) {
                $failed[$project] = ($failed[$project] ?? 0) + 1;
            }

            $day = substr($run['time'], 0, 10);

            if (isset($daily[$day])) {
                $daily[$day]['runs']++;
                $daily[$day]['vulnerable'] = max($daily[$day]['vulnerable'], count($run['vulnerable']));
                $daily[$day]['updates'] = max($daily[$day]['updates'], count($run['updates']));
            }
        }

        arsort($failed);
        $this->everVulnerable = $ever;
        $this->failedChecks = $failed;
        $this->daily = $daily;
        $start = $firstEver !== null ? substr($firstEver, 0, 10) : null;
        $this->logStart = $start !== null && $start > array_key_first($daily) ? $start : null;
        $this->missingDays = array_keys(array_filter($daily,
            fn (array $d, string $day): bool => $d['runs'] === 0 && ($this->logStart === null || $day >= $this->logStart),
            ARRAY_FILTER_USE_BOTH));
    }

    public static function fromLog(RunLog $log, int $days, ?int $now = null): self
    {
        $now ??= time();

        // From the start of the first day, so every day of the period is whole
        $since = (int) strtotime(date('Y-m-d 00:00:00', $now - ($days - 1) * 86400));
        $runs = $log->since($since);

        // When did the log start? Only needed if it may have started inside the period
        $firstEver = $runs[0]['time'] ?? null;
        if ($firstEver !== null && $log->hasRunBefore($since)) {
            $firstEver = null;
        }

        return new self($runs, $days, $now, $firstEver);
    }

    /** "Weekly digest" or "Digest, last 3 days" */
    public function name(): string
    {
        return $this->days === 7 ? 'Weekly digest' : 'Digest, last ' . self::plural($this->days, 'day');
    }

    /** First and last day: "22.12.2026 – 28.12.2026" */
    public function period(): string
    {
        $days = array_keys($this->daily);

        return date('d.m.Y', (int) strtotime($days[0])) . ' – ' . date('d.m.Y', (int) strtotime($days[count($days) - 1]));
    }

    /** Needs attention: vulnerabilities now, or no run at all in the period */
    public function alert(): bool
    {
        return $this->latest === null || $this->latest['vulnerable'] !== [];
    }

    /** One line for the subject and the chat title */
    public function headline(): string
    {
        if ($this->latest === null) {
            return 'no audit run in the last ' . self::plural($this->days, 'day');
        }

        $v = count($this->latest['vulnerable']);
        $u = count($this->latest['updates']);

        $parts = [$v > 0 ? self::plural($v, 'vulnerable project') : 'no vulnerabilities'];

        if ($this->appeared !== []) {
            $parts[] = count($this->appeared) . ' new';
        }
        if ($this->resolved !== []) {
            $parts[] = count($this->resolved) . ' resolved';
        }
        if ($u > 0) {
            $parts[] = self::plural($u, 'project') . ' with updates';
        }

        return implode(', ', $parts);
    }

    /** Scopes used in the period: "favorites", "all projects, favorites" */
    public function scopes(): string
    {
        $scopes = array_unique(array_map(static fn (array $r): string => self::scope($r['scope']), $this->runs));

        return implode(', ', $scopes);
    }

    /**
     * The digest as lines: [color, text]. The terminal colours them; the
     * e-mail and the webhook use the text. Section titles start with "#".
     *
     * @return list<array{0: string, 1: string}>
     */
    public function lines(): array
    {
        $l = [];

        if ($this->latest === null) {
            $l[] = ['red', '✗ No audit run recorded in this period.'];
            $l[] = ['light', "  Is the timer on? systemctl list-timers 'composer-audit@*'"];
            return $l;
        }

        $run = $this->latest;
        $l[] = ['#', 'Now: last run ' . date('d.m H:i', (int) strtotime($run['time'])) . ' · ' . self::scope($run['scope'])
            . ' · ' . self::plural($run['projects'], 'project')];

        if ($run['vulnerable'] === [] && $run['updates'] === [] && $run['blocked'] === [] && $run['unchecked'] === []) {
            $l[] = ['green', '✓ No vulnerabilities, no updates.'];
        }

        if ($run['vulnerable'] !== []) {
            $l[] = ['red', '✗ Vulnerable: ' . self::list($run['vulnerable'], 'advisory')];
        } elseif ($run['updates'] !== [] || $run['blocked'] !== [] || $run['unchecked'] !== []) {
            $l[] = ['green', '✓ No vulnerabilities.'];
        }

        if ($run['updates'] !== []) {
            $notes = [];
            foreach ($run['kinds'] as $name => $k) {
                if (($k['major'] ?? 0) > 0) {
                    $notes[$name] = $k['major'] . ' major';
                }
            }
            $l[] = ['yellow', '↑ Updates: ' . self::list($run['updates'], 'package', $notes)];
        }

        if ($run['blocked'] !== []) {
            $l[] = ['yellow', '! Update blocked by advisories: ' . implode(', ', $run['blocked'])];
        }

        if ($run['unchecked'] !== []) {
            $l[] = ['yellow', '! Could not be checked: ' . implode(', ', $run['unchecked'])];
        }

        $support = EndOfSupport::group($run['support'] ?? [], date('Y-m-d', $this->now));

        foreach ($support[EndOfSupport::ENDED] as $version => $g) {
            $l[] = ['red', "✗ Support ended, {$version}: " . EndOfSupport::names($g['projects'], $run['projects'])];
        }

        foreach ($support[EndOfSupport::ENDING] as $version => $g) {
            $l[] = ['yellow', "! Support ends " . SupportCalendar::date($g['until']) . ", {$version}: " . EndOfSupport::names($g['projects'], $run['projects'])];
        }

        $l[] = ['#', 'This period: ' . self::plural(count($this->runs), 'run') . ' · ' . $this->scopes()];

        $compared = $this->first !== null && $this->first !== $this->latest
            ? ' (since ' . date('d.m H:i', (int) strtotime($this->first['time'])) . ')'
            : '';

        if ($this->appeared !== []) {
            $l[] = ['red', '✗ Newly vulnerable' . $compared . ': ' . self::list($this->appeared, 'advisory')];
        }

        if ($this->resolved !== []) {
            $l[] = ['green', '✓ Resolved' . $compared . ': ' . self::list($this->resolved, 'advisory')];
        }

        $passing = array_diff_key($this->everVulnerable, $run['vulnerable'], $this->resolved);

        if ($passing !== []) {
            $items = [];
            foreach ($passing as $project => $e) {
                $items[] = "{$project} (" . self::plural($e['runs'], 'run') . ')';
            }
            $l[] = ['yellow', '! Vulnerable in some runs only: ' . implode(', ', $items)];
        }

        if ($this->appeared === [] && $this->resolved === [] && $passing === []) {
            $l[] = ['light', '- No change in vulnerable projects.'];
        }

        if ($this->failedChecks !== []) {
            $items = [];
            foreach ($this->failedChecks as $project => $n) {
                $items[] = "{$project} ({$n} of " . count($this->runs) . ')';
            }
            $l[] = ['yellow', '! Checks failed: ' . implode(', ', $items)];
        }

        if ($this->missingDays !== []) {
            $l[] = ['yellow', '! No run on: ' . implode(', ', array_map(
                static fn (string $d): string => date('D d.m', (int) strtotime($d)), $this->missingDays))];
        }

        if ($this->logStart !== null) {
            $l[] = ['light', '- The run log starts on ' . date('D d.m', (int) strtotime($this->logStart)) . '.'];
        }

        return $l;
    }

    /** Plain text for the e-mail body */
    public function text(string $host): string
    {
        $t = "Composer Audit – {$this->name()}\n"
            . str_repeat('=', 40) . "\n\n"
            . "Period : {$this->period()}\n"
            . "Host   : {$host}\n"
            . 'Runs   : ' . count($this->runs) . "\n";

        foreach ($this->lines() as [$color, $text]) {
            $t .= $color === '#' ? "\n## {$text}\n\n" : "{$text}\n";
        }

        if ($this->latest !== null) {
            $t .= "\n## Per day\n\n";
            $t .= sprintf("%-12s %5s %11s %8s\n", 'Day', 'Runs', 'Vulnerable', 'Updates');
            foreach ($this->daily as $day => $d) {
                $t .= sprintf("%-12s %5d %11s %8s\n", date('D d.m', (int) strtotime($day)), $d['runs'],
                    $d['runs'] > 0 ? (string) $d['vulnerable'] : '-', $d['runs'] > 0 ? (string) $d['updates'] : '-');
            }
            $t .= "\nVulnerable / Updates: the most projects in one run that day.\n";
        }

        return $t . "\nDetails: composer-audit status · composer-audit audit\n";
    }

    // ------------------------------------------------------------

    public static function scope(string $scope): string
    {
        return match (true) {
            $scope === 'all'                  => 'all projects',
            str_starts_with($scope, 'only:')  => substr($scope, 5),
            default                           => $scope,
        };
    }

    /**
     * "shop (3 advisories)" or "shop (3), api (1, 1 major)"
     *
     * @param array<string, int> $items
     * @param array<string, string> $notes
     */
    public static function list(array $items, string $unit, array $notes = []): string
    {
        $single = count($items) === 1;
        $parts = [];

        foreach ($items as $name => $n) {
            $note = isset($notes[$name]) ? ', ' . $notes[$name] : '';
            $parts[] = $single ? "{$name} (" . self::plural($n, $unit) . "{$note})" : "{$name} ({$n}{$note})";
        }

        return implode(', ', $parts);
    }

    /** @param array<string, int> $kinds */
    public static function kinds(array $kinds): string
    {
        return UpdateCheck::describe($kinds);
    }

    public static function plural(int $n, string $word): string
    {
        $plural = match ($word) {
            'advisory'           => 'advisories',
            'vulnerable project' => 'vulnerable projects',
            default              => $word . 's',
        };

        return $n . ' ' . ($n === 1 ? $word : $plural);
    }
}
