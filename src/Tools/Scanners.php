<?php

declare(strict_types=1);

namespace ComposerAudit\Tools;

use ComposerAudit\Process\Process;

/**
 * pip-audit (Python) and govulncheck (Go): where they are.
 *
 * Besides PATH, the places their usual installers put them are checked, so
 * the scheduled scan (systemd has a short PATH) finds them too:
 *   pip-audit    ~/.local/bin (pipx, pip install --user)
 *   govulncheck  ~/go/bin (go install), $GOPATH/bin
 * govulncheck runs `go`; a Go in /usr/local/go/bin is put on its PATH.
 */
final class Scanners
{
    public static function pipAudit(): ?string
    {
        return Process::which('pip-audit') ?? self::firstExecutable([self::home() . '/.local/bin/pip-audit']);
    }

    public static function govulncheck(): ?string
    {
        $candidates = [self::home() . '/go/bin/govulncheck'];

        $gopath = getenv('GOPATH');
        if (is_string($gopath) && $gopath !== '') {
            array_unshift($candidates, rtrim(explode(':', $gopath)[0], '/') . '/bin/govulncheck');
        }

        return Process::which('govulncheck') ?? self::firstExecutable($candidates);
    }

    /** `go` for govulncheck: on PATH, or the usual install places */
    public static function go(): ?string
    {
        return Process::which('go') ?? self::firstExecutable(['/usr/local/go/bin/go', self::home() . '/go/bin/go', '/usr/lib/go/bin/go']);
    }

    /**
     * Environment for govulncheck: the directory of `go` on PATH, and a HOME
     * for its module cache when the scheduled scan has none.
     *
     * @return array<string, string>|null
     */
    public static function goEnv(): ?array
    {
        $env = [];
        $go = self::go();
        $path = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';

        if ($go !== null && Process::which('go') === null) {
            $env['PATH'] = dirname($go) . ':' . $path;
        }

        if (getenv('HOME') === false) {
            $env['HOME'] = self::home();
        }

        return $env === [] ? null : $env;
    }

    /** pip-audit command for requirements.txt; fully pinned files are checked without installing anything */
    public static function pipAuditCommand(string $binary, string $requirements): array
    {
        $command = [$binary, '-r', basename($requirements), '--format', 'json', '--progress-spinner', 'off'];

        if (self::fullyPinned($requirements)) {
            // pip freeze / pip-compile output: every package (with its dependencies) is
            // listed with ==, so pip-audit can skip building a virtual environment
            array_push($command, '--no-deps', '--disable-pip');
        }

        return $command;
    }

    /**
     * Every requirement is "name==version" (extras and markers allowed), and
     * there are no includes, editables or URLs.
     */
    public static function fullyPinned(string $file): bool
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            return false;
        }

        $any = false;
        $text = implode("\n", $lines);
        $text = (string) preg_replace('/\\\\\n/', ' ', $text);   // continuation lines (--hash)

        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace('/(^|\s)#.*$/', '', $line));

            if ($line === '') {
                continue;
            }

            // Global options such as --index-url are fine; includes and editables are not
            if (str_starts_with($line, '-')) {
                if (preg_match('/^(-r|-c|-e|--requirement|--constraint|--editable)\b/', $line)) {
                    return false;
                }
                continue;
            }

            $requirement = trim((string) preg_replace('/\s--hash\S*.*$/', '', $line));

            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*(\[[^\]]*\])?\s*===?\s*[^\s,;<>=!~*]+\s*(;.*)?$/', $requirement)) {
                return false;
            }

            $any = true;
        }

        return $any;
    }

    private static function home(): string
    {
        $home = getenv('HOME');

        if (is_string($home) && $home !== '') {
            return rtrim($home, '/');
        }

        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && ($info['dir'] ?? '') !== '') {
                return rtrim($info['dir'], '/');
            }
        }

        return '/root';
    }

    /** @param list<string> $paths */
    private static function firstExecutable(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
