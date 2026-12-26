<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/**
 * The vulnerabilities seen in the previous run, for --notify-new.
 *
 *   ${XDG_STATE_HOME:-~/.local/state}/composer-audit/audit-state.json
 *
 * Kept per base directory and per project. Only the projects scanned in a run
 * are updated, so "audit --only X" does not reset the others; a project whose
 * check failed keeps what was known about it.
 */
final class AuditState
{
    private const VERSION = 1;

    /**
     * @param array<string, array<string, array<string, string>>> $data base_dir => project => key => label
     */
    private function __construct(private string $file, private array $data)
    {
    }

    public static function file(): string
    {
        $base = getenv('XDG_STATE_HOME') ?: (getenv('HOME') ?: '/root') . '/.local/state';

        return $base . '/composer-audit/audit-state.json';
    }

    public static function load(?string $file = null): self
    {
        $file ??= self::file();
        $json = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $data = [];

        if (is_array($json) && ($json['version'] ?? null) === self::VERSION && is_array($json['base_dirs'] ?? null)) {
            foreach ($json['base_dirs'] as $base => $projects) {
                foreach ((array) $projects as $project => $keys) {
                    foreach ((array) $keys as $key => $label) {
                        $data[(string) $base][(string) $project][(string) $key] = (string) $label;
                    }
                }
            }
        }

        return new self($file, $data);
    }

    /** Whether anything was recorded for this base directory before */
    public function knows(string $baseDir): bool
    {
        return isset($this->data[$baseDir]);
    }

    /**
     * Compares this run with the previous one.
     *
     * @param array<string, array{complete: bool, found: array<string, string>}> $current
     *        project => [all checks finished, key => label]
     * @return array{new: list<array{0: string, 1: string}>, resolved: list<array{0: string, 1: string}>, known: int}
     *         new / resolved: [project, label]
     */
    public function diff(string $baseDir, array $current): array
    {
        $before = $this->data[$baseDir] ?? [];
        $new = $resolved = [];
        $known = 0;

        foreach ($current as $project => $run) {

            $old = $before[$project] ?? [];

            foreach ($run['found'] as $key => $label) {
                isset($old[$key]) ? $known++ : $new[] = [$project, $label];
            }

            // An unfinished check says nothing about what was fixed
            if ($run['complete']) {
                foreach ($old as $key => $label) {
                    if (!isset($run['found'][$key])) {
                        $resolved[] = [$project, $label];
                    }
                }
            }
        }

        return ['new' => $new, 'resolved' => $resolved, 'known' => $known];
    }

    /** @param array<string, array{complete: bool, found: array<string, string>}> $current */
    public function update(string $baseDir, array $current): void
    {
        foreach ($current as $project => $run) {
            $old = $this->data[$baseDir][$project] ?? [];
            $this->data[$baseDir][$project] = $run['complete'] ? $run['found'] : $run['found'] + $old;
        }

        // Projects without anything to remember are left out
        $this->data[$baseDir] = array_filter($this->data[$baseDir] ?? [], static fn (array $k) => $k !== []);
    }

    public function save(): bool
    {
        $dir = dirname($this->file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }

        $json = json_encode(
            ['version' => self::VERSION, 'updated' => date('c'), 'base_dirs' => $this->data],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $tmp = $this->file . '.' . getmypid() . '.tmp';

        if ($json === false || @file_put_contents($tmp, $json . "\n") === false) {
            return false;
        }

        @chmod($tmp, 0600);

        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }
}
