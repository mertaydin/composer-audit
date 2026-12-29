<?php

declare(strict_types=1);

namespace ComposerAudit\Report;

/**
 * One line per audit run, for `status` and the shell hook:
 *
 *   ${XDG_STATE_HOME:-~/.local/state}/composer-audit/audit.log
 *
 *   2026-12-27 09:00:14  audit  scope=favorites  projects=6 vulnerable=2 updatable=1 unchecked=0  vuln=shop:3,api:1  updates=web:2  failed=  kinds=web:1.1.0.0  blocked=shop
 *
 * vuln: counted advisories per project, updates: packages to update per
 * project, failed: projects with a check that could not run, kinds: the
 * updates as patch.minor.major.other, blocked: projects whose update check
 * composer refused because of security advisories. kinds and blocked were
 * added in 0.6.0; older lines simply lack them.
 *
 * support (0.10.0): Laravel / PHP versions whose security fixes have ended or
 * end soon, as project:label:level:until, e.g.
 * support=shop:Laravel%2010:ended:2025-02-04,api:PHP%208.2:ending:2026-12-31
 *
 * Fields are "key=value", separated by two spaces; project names are
 * URL-encoded so they cannot break the format. Over 1 MB the file is moved to
 * audit.log.1 (the previous .1 is dropped).
 */
final class RunLog
{
    private const MAX_BYTES = 1048576;

    public function __construct(private string $file)
    {
    }

    public static function file(): string
    {
        $base = getenv('XDG_STATE_HOME') ?: (getenv('HOME') ?: '/root') . '/.local/state';

        return $base . '/composer-audit/audit.log';
    }

    public static function default(): self
    {
        return new self(self::file());
    }

    public function path(): string
    {
        return $this->file;
    }

    /**
     * @param array<string, int> $vulnerable project => counted advisories
     * @param array<string, int> $updates project => packages to update
     * @param list<string> $unchecked projects with a failed check
     * @param array<string, array<string, int>> $kinds project => [patch, minor, major, other => count]
     * @param list<string> $blocked projects whose update check was blocked by advisories
     * @param list<array{project: string, label: string, level: string, until: string}> $support end of support
     */
    public function append(string $scope, int $projects, array $vulnerable, array $updates, array $unchecked,
                           array $kinds = [], array $blocked = [], array $support = []): bool
    {
        $list = static fn (array $items): string => implode(',', array_map(
            static fn ($k, $v) => rawurlencode((string) $k) . ':' . $v,
            array_keys($items),
            $items,
        ));

        $line = implode('  ', [
            date('Y-m-d H:i:s'),
            'audit',
            'scope=' . rawurlencode($scope),
            'projects=' . $projects . ' vulnerable=' . count($vulnerable) . ' updatable=' . count($updates)
                . ' unchecked=' . count($unchecked),
            'vuln=' . $list($vulnerable),
            'updates=' . $list($updates),
            'failed=' . implode(',', array_map('rawurlencode', $unchecked)),
            'kinds=' . implode(',', array_map(
                static fn ($k, $v) => rawurlencode((string) $k) . ':' . implode('.', [
                    $v['patch'] ?? 0, $v['minor'] ?? 0, $v['major'] ?? 0, $v['other'] ?? 0,
                ]),
                array_keys($kinds),
                $kinds,
            )),
            'blocked=' . implode(',', array_map('rawurlencode', $blocked)),
            'support=' . implode(',', array_map(
                static fn (array $x): string => implode(':', array_map('rawurlencode',
                    [$x['project'], $x['label'], $x['level'], $x['until']])),
                $support,
            )),
        ]) . "\n";

        $dir = dirname($this->file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }

        if (is_file($this->file) && (int) @filesize($this->file) > self::MAX_BYTES) {
            @rename($this->file, $this->file . '.1');
        }

        return @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) !== false;
    }

    /**
     * The last $count runs, newest last.
     *
     * @return list<array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}>
     */
    public function last(int $count = 1): array
    {
        if (!is_readable($this->file)) {
            return [];
        }

        // Enough of the end of the file for $count lines
        $size = (int) filesize($this->file);
        $fh = @fopen($this->file, 'r');

        if ($fh === false) {
            return [];
        }

        $read = min($size, 2048 * $count + 4096);
        fseek($fh, $size - $read);
        $tail = (string) fread($fh, $read);
        fclose($fh);

        $lines = array_values(array_filter(explode("\n", $tail), static fn ($l) => str_contains($l, '  audit  ')));

        if ($read < $size) {
            array_shift($lines);    // may be cut in the middle
        }

        $runs = [];

        foreach (array_slice($lines, -$count) as $line) {
            $run = self::parse($line);
            if ($run !== null) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * Every run at or after $since (a Unix time), oldest first. Reads the
     * rotated audit.log.1 too when the current file does not reach back far
     * enough (both are at most ~1 MB).
     *
     * @return list<array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}>
     */
    public function since(int $since): array
    {
        $runs = self::readAll($this->file);

        if (($runs === [] || strtotime($runs[0]['time']) > $since) && is_readable($this->file . '.1')) {
            $runs = [...self::readAll($this->file . '.1'), ...$runs];
        }

        return array_values(array_filter($runs, static fn (array $run): bool => strtotime($run['time']) >= $since));
    }

    /** Whether the log (or audit.log.1) has a run older than $time */
    public function hasRunBefore(int $time): bool
    {
        foreach ([$this->file . '.1', $this->file] as $file) {
            $fh = is_readable($file) ? @fopen($file, 'r') : false;
            if ($fh === false) {
                continue;
            }
            while (($line = fgets($fh)) !== false) {
                $run = self::parse(rtrim($line, "\n"));
                if ($run !== null) {
                    fclose($fh);
                    return strtotime($run['time']) < $time;     // the first line is the oldest
                }
            }
            fclose($fh);
        }

        return false;
    }

    /** @return list<array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}> */
    private static function readAll(string $file): array
    {
        $runs = [];

        foreach (is_readable($file) ? (@file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $run = self::parse($line);
            if ($run !== null) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /** @return array{time: string, scope: string, projects: int, vulnerable: array<string, int>, updates: array<string, int>, unchecked: list<string>, kinds: array<string, array<string, int>>, blocked: list<string>}|null */
    private static function parse(string $line): ?array
    {
        if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)  audit  (.*)$/', $line, $m)) {
            return null;
        }

        $fields = [];

        foreach (preg_split('/\s+/', $m[2]) as $pair) {
            if (str_contains($pair, '=')) {
                [$k, $v] = explode('=', $pair, 2);
                $fields[$k] = $v;
            }
        }

        $map = static function (string $raw): array {
            $out = [];
            foreach (array_filter(explode(',', $raw), 'strlen') as $item) {
                [$name, $n] = array_pad(explode(':', $item, 2), 2, '0');
                $out[rawurldecode($name)] = (int) $n;
            }
            return $out;
        };

        $names = static fn (string $raw): array
            => array_map('rawurldecode', array_values(array_filter(explode(',', $raw), 'strlen')));

        $kinds = static function (string $raw): array {
            $out = [];
            foreach (array_filter(explode(',', $raw), 'strlen') as $item) {
                [$name, $n] = array_pad(explode(':', $item, 2), 2, '');
                $c = array_map('intval', array_pad(explode('.', $n), 4, '0'));
                $out[rawurldecode($name)] = ['patch' => $c[0], 'minor' => $c[1], 'major' => $c[2], 'other' => $c[3]];
            }
            return $out;
        };

        $support = [];

        foreach (array_filter(explode(',', $fields['support'] ?? ''), 'strlen') as $item) {
            $p = array_map('rawurldecode', array_pad(explode(':', $item, 4), 4, ''));
            $support[] = ['project' => $p[0], 'label' => $p[1], 'level' => $p[2], 'until' => $p[3]];
        }

        return [
            'time'       => $m[1],
            'scope'      => rawurldecode($fields['scope'] ?? ''),
            'projects'   => (int) ($fields['projects'] ?? 0),
            'vulnerable' => $map($fields['vuln'] ?? ''),
            'updates'    => $map($fields['updates'] ?? ''),
            'unchecked'  => $names($fields['failed'] ?? ''),
            'kinds'      => $kinds($fields['kinds'] ?? ''),
            'blocked'    => $names($fields['blocked'] ?? ''),
            'support'    => $support,
        ];
    }
}
