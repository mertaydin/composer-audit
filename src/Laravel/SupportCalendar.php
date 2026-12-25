<?php

declare(strict_types=1);

namespace ComposerAudit\Laravel;

use ComposerAudit\Audit\Json;
use ComposerAudit\Config\Config;
use ComposerAudit\Process\Process;

/**
 * Laravel support calendar: PHP range, end of bug fixes and end of security
 * fixes per major version.
 *
 * Where the data comes from, in order:
 *
 *   1. The cache (~/.cache/composer-audit/laravel-calendar.json) if it is
 *      younger than CACHE_TTL.
 *   2. The laravel_calendar_url setting (default: the endoflife.date API);
 *      a successful download refreshes the cache.
 *   3. An older cache, if the download failed.
 *   4. The built-in list below, if there is no cache at all.
 *
 * An empty laravel_calendar_url disables downloads: the cache (any age) or the
 * built-in list is used. Versions older than the oldest one in the calendar
 * are treated as end of life.
 *
 * When a new Laravel version is released, add a row to BUILTIN and update
 * BUILTIN_CHECKED, so offline installations stay correct too.
 */
final class SupportCalendar
{
    public const DEFAULT_URL = 'https://endoflife.date/api/v1/products/laravel/';
    public const BUILTIN_CHECKED = '2026-12-25';
    public const CACHE_TTL = 7 * 86400;
    private const FETCH_TIMEOUT = 5;

    public const ORIGIN_DOWNLOADED = 'downloaded';
    public const ORIGIN_CACHE = 'cache';
    public const ORIGIN_BUILTIN = 'built-in';

    /** major => [min PHP, max PHP, bug fixes end, security fixes end] (source: endoflife.date) */
    public const BUILTIN = [
        8  => ['7.3', '8.1', '2022-07-26', '2023-01-24'],
        9  => ['8.0', '8.2', '2023-08-08', '2024-02-06'],
        10 => ['8.1', '8.3', '2024-08-06', '2025-02-04'],
        11 => ['8.2', '8.4', '2025-09-03', '2026-03-12'],
        12 => ['8.2', '8.5', '2026-08-13', '2027-02-24'],
        13 => ['8.3', '8.6', '2027-09-30', '2028-03-17'],
    ];

    /**
     * @param array<int, array{0: ?string, 1: ?string, 2: string, 3: string}> $releases
     * @param string $origin ORIGIN_* constant
     * @param string $date YYYY-MM-DD the data was downloaded / checked
     * @param string|null $warning why fresh data could not be used
     * @param string $url where the data was downloaded from ('' for the built-in list)
     */
    private function __construct(
        public readonly array $releases,
        public readonly string $origin,
        public readonly string $date,
        public readonly ?string $warning = null,
        public readonly string $url = '',
    ) {
    }

    public static function load(Config $config): self
    {
        $url = $config->laravelCalendarUrl();
        $cache = self::readCache();

        if ($url === '') {
            return $cache !== null
                ? new self($cache['releases'], self::ORIGIN_CACHE, date('Y-m-d', $cache['fetched_at']), null, $cache['url'])
                : self::builtin();
        }

        if ($cache !== null && $cache['url'] === $url && time() - $cache['fetched_at'] < self::CACHE_TTL) {
            return new self($cache['releases'], self::ORIGIN_CACHE, date('Y-m-d', $cache['fetched_at']), null, $url);
        }

        $error = '';
        $releases = self::download($url, $error);

        if ($releases !== null) {
            self::writeCache($url, $releases);
            return new self($releases, self::ORIGIN_DOWNLOADED, date('Y-m-d'), null, $url);
        }

        if ($cache !== null) {
            return new self($cache['releases'], self::ORIGIN_CACHE, date('Y-m-d', $cache['fetched_at']), "update failed: {$error}", $cache['url']);
        }

        return self::builtin("download failed: {$error}");
    }

    public static function builtin(?string $warning = null): self
    {
        return new self(self::BUILTIN, self::ORIGIN_BUILTIN, self::BUILTIN_CHECKED, $warning);
    }

    /** "endoflife.date, updated 25.12.2026" style description for the screen. */
    public function describe(): string
    {
        if ($this->origin === self::ORIGIN_BUILTIN) {
            return 'built-in list, checked ' . self::date($this->date);
        }

        $host = (string) parse_url($this->url, PHP_URL_HOST);
        $source = $host !== '' ? (string) preg_replace('/^www\./', '', $host) : 'local file';

        return "{$source}, updated " . self::date($this->date);
    }

    public function status(?int $major, ?string $today = null): SupportStatus
    {
        $today ??= date('Y-m-d');

        if ($major === null) {
            return new SupportStatus(SupportStatus::UNKNOWN, '? Version unknown', 'yellow');
        }

        if (isset($this->releases[$major])) {

            [$phpMin, $phpMax, $bugfix, $security] = $this->releases[$major];
            $show = self::date($security);

            return match (true) {
                $today > $security => new SupportStatus(SupportStatus::EOL, "✗ Support ended {$show}", 'red', $phpMin, $phpMax),
                $today > $bugfix   => new SupportStatus(SupportStatus::SECURITY, "! Security → {$show}", 'yellow', $phpMin, $phpMax),
                default            => new SupportStatus(SupportStatus::OK, "✓ Active → {$show}", 'green', $phpMin, $phpMax),
            };
        }

        if ($this->releases !== [] && $major < min(array_keys($this->releases))) {
            return new SupportStatus(SupportStatus::EOL, '✗ Support ended', 'red');
        }

        return new SupportStatus(SupportStatus::UNKNOWN, '? Not in calendar', 'yellow');
    }

    /**
     * The newest $count majors, for the schedule shown under the table.
     *
     * @return array<int, array{0: ?string, 1: ?string, 2: string, 3: string}>
     */
    public function latest(int $count): array
    {
        $releases = $this->releases;
        krsort($releases);

        $latest = array_slice($releases, 0, $count, true);
        ksort($latest);

        return $latest;
    }

    /** 2027-02-24 → 24.02.2027 */
    public static function date(string $iso): string
    {
        return substr($iso, 8, 2) . '.' . substr($iso, 5, 2) . '.' . substr($iso, 0, 4);
    }

    // ---------------- download ----------------

    /** @return array<int, array{0: ?string, 1: ?string, 2: string, 3: string}>|null */
    private static function download(string $url, string &$error): ?array
    {
        $body = self::fetch($url, $error);

        if ($body === null) {
            return null;
        }

        $data = Json::decode($body);
        $releases = $data === null ? null : self::parse($data);

        if ($releases === null) {
            $error = 'unexpected response format';
            return null;
        }

        return $releases;
    }

    private static function fetch(string $url, string &$error): ?string
    {
        // Local file (file:// or a plain path): for offline mirrors and tests
        if (!preg_match('#^https?://#i', $url)) {
            $path = (string) preg_replace('#^file://#i', '', $url);
            $body = is_file($path) ? @file_get_contents($path) : false;

            if ($body === false) {
                $error = "cannot read {$path}";
                return null;
            }

            return $body;
        }

        // PHP's own HTTP client needs the openssl extension for https; it is
        // built into Ubuntu's php-cli. Otherwise fall back to the curl binary.
        if (extension_loaded('openssl') || str_starts_with(strtolower($url), 'http:')) {

            $context = stream_context_create(['http' => [
                'timeout'       => self::FETCH_TIMEOUT,
                'header'        => "User-Agent: composer-audit\r\nAccept: application/json\r\n",
                'ignore_errors' => true,
            ]]);

            $stream = @fopen($url, 'r', false, $context);

            if ($stream === false) {
                $error = (string) preg_replace('/^fopen\([^)]*\):\s*/', '', error_get_last()['message'] ?? 'no connection');
                return null;
            }

            $body = stream_get_contents($stream);
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            fclose($stream);

            // After redirects there are several status lines: the last one counts
            $status = 0;
            foreach (is_array($headers) ? $headers : [] as $header) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $m)) {
                    $status = (int) $m[1];
                }
            }

            if ($body !== false && $status === 200) {
                return $body;
            }

            $error = "HTTP {$status}";

            return null;
        }

        $curl = Process::which('curl');

        if ($curl === null) {
            $error = 'neither the PHP openssl extension nor curl is available';
            return null;
        }

        $r = Process::run([$curl, '-fsSL', '--max-time', (string) self::FETCH_TIMEOUT, '-A', 'composer-audit', $url], null, self::FETCH_TIMEOUT + 5);

        if (!$r->ok()) {
            $error = trim($r->stderr) ?: "curl exit code {$r->exitCode}";
            return null;
        }

        return $r->stdout;
    }

    /**
     * Reads the endoflife.date response: the v1 API (result.releases[] with
     * name / eoasFrom / eolFrom) or the older format (a list with cycle /
     * support / eol). Rows without a usable major version or end-of-life date
     * are skipped; null if nothing usable remains.
     *
     * @param array<mixed> $data
     * @return array<int, array{0: ?string, 1: ?string, 2: string, 3: string}>|null
     */
    public static function parse(array $data): ?array
    {
        $rows = $data['result']['releases'] ?? $data;

        if (!is_array($rows)) {
            return null;
        }

        $isDate = static fn ($v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
        $releases = [];

        foreach ($rows as $row) {

            if (!is_array($row)) {
                continue;
            }

            $major = (string) ($row['name'] ?? $row['cycle'] ?? '');
            $security = $row['eolFrom'] ?? $row['eol'] ?? null;
            $bugfix = $row['eoasFrom'] ?? $row['support'] ?? null;

            if (!preg_match('/^\d+$/', $major) || !$isDate($security)) {
                continue;
            }

            $php = (string) ($row['custom']['supportedPhpVersions'] ?? $row['supportedPhpVersions'] ?? '');
            [$phpMin, $phpMax] = preg_match('/(\d+\.\d+)\s*-\s*(\d+\.\d+)/', $php, $m) ? [$m[1], $m[2]] : [null, null];

            // Fill a missing PHP range from the built-in list
            if ($phpMin === null && isset(self::BUILTIN[(int) $major])) {
                [$phpMin, $phpMax] = self::BUILTIN[(int) $major];
            }

            $releases[(int) $major] = [$phpMin, $phpMax, $isDate($bugfix) ? $bugfix : $security, $security];
        }

        if ($releases === []) {
            return null;
        }

        ksort($releases);

        return $releases;
    }

    // ---------------- cache ----------------

    public static function cacheFile(): string
    {
        $base = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: '/root') . '/.cache';

        return $base . '/composer-audit/laravel-calendar.json';
    }

    /** @return array{url: string, fetched_at: int, releases: array<int, array{0: ?string, 1: ?string, 2: string, 3: string}>}|null */
    public static function readCache(): ?array
    {
        $file = self::cacheFile();
        $data = is_file($file) ? Json::decode((string) @file_get_contents($file)) : null;

        if (!is_array($data) || !is_int($data['fetched_at'] ?? null) || !is_array($data['releases'] ?? null)) {
            return null;
        }

        $releases = [];

        foreach ($data['releases'] as $major => $row) {
            if (is_array($row) && count($row) === 4 && preg_match('/^\d+$/', (string) $major)) {
                $releases[(int) $major] = array_values($row);
            }
        }

        if ($releases === []) {
            return null;
        }

        return ['url' => (string) ($data['url'] ?? ''), 'fetched_at' => $data['fetched_at'], 'releases' => $releases];
    }

    /** @param array<int, array{0: ?string, 1: ?string, 2: string, 3: string}> $releases */
    private static function writeCache(string $url, array $releases): void
    {
        $file = self::cacheFile();
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return;   // no cache: the next run downloads again
        }

        $json = json_encode(['url' => $url, 'fetched_at' => time(), 'releases' => $releases], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $tmp = $file . '.' . getmypid() . '.tmp';

        if ($json !== false && @file_put_contents($tmp, $json . "\n") !== false) {
            @rename($tmp, $file) || @unlink($tmp);
        }
    }
}
