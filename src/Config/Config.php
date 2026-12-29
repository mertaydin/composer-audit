<?php

declare(strict_types=1);

namespace ComposerAudit\Config;

use ComposerAudit\Laravel\SupportCalendar;

/**
 * Settings (INI). Read in order; each later file overrides the previous one:
 *
 *   1. Defaults (DEFAULTS below)
 *   2. /etc/composer-audit/config.ini         (shipped with the package, conffile)
 *   3. ~/.config/composer-audit/config.ini    (per user, optional)
 *
 * If --config FILE is given, only that file is read instead of 2 and 3;
 * --dir DIR overrides base_dir.
 *
 * Format:
 *
 *   base_dir   = ~/Code                 ; empty: the directory the command is run from
 *   favorites  = project1, project2    ; or favorites[] = project1 lines
 *   timeout    = 90
 *   php_switch = false
 *
 *   [project_php]
 *   OldProject = 8.4                   ; or a full path: /usr/bin/php8.4
 *
 *   [ignore]
 *   CVE-2024-1234 = 2027-03-01         ; advisory ID = ignored until (empty: no end)
 *
 * Plain keys are replaced as a whole (favorites are not merged, they are replaced);
 * [project_php] and [ignore] are merged per entry.
 *
 * Values are converted by hand rather than with PHP's "typed" scanner: that scanner
 * turns 8.10 into the number 8.1.
 */
final class Config
{
    public const SYSTEM_FILE = '/etc/composer-audit/config.ini';

    private const DEFAULTS = [
        'base_dir'        => '',
        'favorites'       => [],
        'project_php'     => [],
        'php_switch'      => false,
        'php_switch_back' => '',
        'timeout'         => 90,
        'jobs'            => 4,
        'detail_max'      => 30,
        'laravel_calendar_url' => SupportCalendar::DEFAULT_URL,
        'php_calendar_url' => SupportCalendar::PHP_DEFAULT_URL,
        'min_severity'    => '',
        'ignore'          => [],
    ];

    /** Accepted min_severity / --min-severity values */
    public const SEVERITIES = ['low', 'moderate', 'medium', 'high', 'critical'];

    /** Sections merged per entry across config files */
    private const SECTIONS = ['project_php', 'ignore'];

    private const INTS = ['timeout', 'jobs', 'detail_max'];
    private const BOOLS = ['php_switch'];
    private const STRINGS = ['base_dir', 'php_switch_back', 'laravel_calendar_url', 'php_calendar_url', 'min_severity'];

    /**
     * @param array<string, mixed> $data
     * @param list<string> $files files that were read
     */
    private function __construct(private array $data, public readonly array $files)
    {
    }

    public static function userFile(): string
    {
        $base = getenv('XDG_CONFIG_HOME') ?: (getenv('HOME') ?: '/root') . '/.config';

        return $base . '/composer-audit/config.ini';
    }

    /**
     * @param string|null $explicit --config
     * @param string|null $dir --dir
     */
    public static function load(?string $explicit = null, ?string $dir = null): self
    {
        if ($explicit !== null) {
            if (!is_file($explicit)) {
                throw new ConfigException("Config file not found: {$explicit}");
            }
            $files = [$explicit];
        } else {
            $files = array_values(array_filter([self::SYSTEM_FILE, self::userFile()], 'is_file'));
        }

        $data = self::DEFAULTS;

        foreach ($files as $file) {
            foreach (self::parse($file) as $key => $value) {
                $data[$key] = in_array($key, self::SECTIONS, true) ? array_replace($data[$key], $value) : $value;
            }
        }

        if ($dir !== null) {
            if (!is_dir($dir)) {
                throw new ConfigException("Directory not found: {$dir}");
            }
            $data['base_dir'] = $dir;
        }

        // Empty base_dir: the current directory. The "~/" shortcut is expanded too.
        $base = $data['base_dir'];

        if ($base === '') {
            $base = (string) getcwd();
        } elseif ($base === '~' || str_starts_with($base, '~/')) {
            $base = (getenv('HOME') ?: '/root') . substr($base, 1);
        }

        $data['base_dir'] = (string) (realpath($base) ?: $base);

        return new self($data, $files);
    }

    /** @return array<string, mixed> only the keys present in the file */
    private static function parse(string $file): array
    {
        if (!is_readable($file)) {
            throw new ConfigException("Config file is not readable: {$file}");
        }

        $ini = @parse_ini_file($file, true, INI_SCANNER_RAW);

        if ($ini === false) {
            $error = error_get_last()['message'] ?? 'syntax error';
            throw new ConfigException("Could not parse config file ({$file}): {$error}");
        }

        $fail = static fn (string $m) => throw new ConfigException("Invalid setting ({$file}): {$m}");
        $out = [];

        foreach ($ini as $key => $value) {

            $key = (string) $key;

            if ($key === 'project_php') {

                is_array($value) || $fail('[project_php] must be a section');

                $out['project_php'] = [];

                foreach ($value as $project => $php) {
                    $php = self::unquote(trim((string) $php));
                    preg_match('#^(\d+\.\d+|/\S+)$#', $php)
                        || $fail("[project_php] {$project} = {$php}: must be a version such as \"8.4\" or a full path");
                    $out['project_php'][(string) $project] = $php;
                }

                continue;
            }

            if ($key === 'ignore') {

                is_array($value) || $fail('[ignore] must be a section');

                $out['ignore'] = [];

                foreach ($value as $id => $until) {
                    $id = strtoupper(trim((string) $id));
                    $until = self::unquote(trim((string) $until));
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $until);

                    ($until === '' || ($date !== false && $date->format('Y-m-d') === $until))
                        || $fail("[ignore] {$id} = {$until}: must be a date (YYYY-MM-DD) or empty");
                    $out['ignore'][$id] = $until;
                }

                continue;
            }

            if ($key === 'favorites') {
                $items = is_array($value) ? $value : explode(',', (string) $value);
                $items = array_map(static fn ($v) => self::unquote(trim((string) $v)), $items);
                $out['favorites'] = array_values(array_filter($items, static fn ($v) => $v !== ''));
                continue;
            }

            if (!array_key_exists($key, self::DEFAULTS)) {
                $fail(is_array($value) ? "unknown section [{$key}]" : "unknown key {$key}");
            }

            is_array($value) && $fail("{$key} must be a single value");

            $value = self::unquote(trim((string) $value));

            if (in_array($key, self::INTS, true)) {
                preg_match('/^[1-9][0-9]*$/', $value) || $fail("{$key} must be a positive integer");
                $out[$key] = (int) $value;
            } elseif (in_array($key, self::BOOLS, true)) {
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $bool === null && $fail("{$key} must be true/false");
                $out[$key] = $bool;
            } elseif (in_array($key, self::STRINGS, true)) {
                if ($key === 'min_severity') {
                    $value = strtolower($value);
                    ($value === '' || in_array($value, self::SEVERITIES, true))
                        || $fail('min_severity must be one of: ' . implode(', ', self::SEVERITIES));
                }
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private static function unquote(string $v): string
    {
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
            return substr($v, 1, -1);
        }

        return $v;
    }

    public function baseDir(): string
    {
        return rtrim($this->data['base_dir'], '/') ?: '/';
    }

    /** @return list<string> */
    public function favorites(): array
    {
        return $this->data['favorites'];
    }

    /**
     * The project's PHP binary; null if not configured.
     * "8.4" => /usr/bin/php8.4; a full path is used as is.
     */
    public function phpBinaryFor(string $project): ?string
    {
        $v = $this->data['project_php'][$project] ?? null;

        if ($v === null || $v === '') {
            return null;
        }

        return str_starts_with($v, '/') ? $v : '/usr/bin/php' . $v;
    }

    /** @return array<string, string> */
    public function projectPhp(): array
    {
        return $this->data['project_php'];
    }

    public function phpSwitch(): bool
    {
        return $this->data['php_switch'];
    }

    /** PHP to restore if the previous one cannot be read; empty: automatic only (no switch if unreadable). */
    public function phpSwitchBack(): string
    {
        return $this->data['php_switch_back'];
    }

    public function timeout(): int
    {
        return $this->data['timeout'];
    }

    public function jobs(): int
    {
        return $this->data['jobs'];
    }

    public function detailMax(): int
    {
        return $this->data['detail_max'];
    }

    /** audit: advisories below this severity are not counted; empty: all are counted. */
    public function minSeverity(): string
    {
        return $this->data['min_severity'];
    }

    /** @return array<string, string> advisory ID (upper case) => ignored until (YYYY-MM-DD, '' = no end) */
    public function ignores(): array
    {
        return $this->data['ignore'];
    }

    /** Where the Laravel support calendar is downloaded from; empty: never download. */
    public function laravelCalendarUrl(): string
    {
        return $this->data['laravel_calendar_url'];
    }

    /** Where the PHP support calendar is downloaded from; empty: never download. */
    public function phpCalendarUrl(): string
    {
        return $this->data['php_calendar_url'];
    }
}
