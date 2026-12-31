<?php

declare(strict_types=1);

namespace ComposerAudit\Project;

use ComposerAudit\Config\Config;

/**
 * Finds the directories under base_dir that contain a composer.json
 * (same rules as collect_projects in the old .sh script). With
 * $otherEcosystems (audit only) a requirements.txt or go.mod also makes a
 * project, for pip-audit and govulncheck ($otherMarkers):
 *
 *   with --only:      only those, in the given order; names match
 *                     case-insensitively, and for a path the last segment is used.
 *   otherwise:        favorites first (in config order), then the rest
 *                     (alphabetical); --favorites limits it to favorites.
 */
final class ProjectFinder
{
    /** @param list<string> $otherMarkers files besides composer.json that make a project (audit) */
    public function __construct(private Config $config, private array $otherMarkers = [])
    {
    }

    /** Does this directory hold a project? */
    private function isProject(string $dir): bool
    {
        if (is_file($dir . '/composer.json')) {
            return true;
        }

        foreach ($this->otherMarkers as $file) {
            if (is_file($dir . '/' . $file)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $only */
    public function find(array $only = [], bool $favoritesOnly = false): ProjectList
    {
        $base = $this->config->baseDir();
        $projects = [];
        $seen = [];

        if ($only !== []) {

            $notFound = [];

            foreach ($only as $wanted) {

                $dir = $this->findDir($wanted);

                if ($dir === null) {
                    $notFound[] = $wanted;
                    continue;
                }

                if (isset($seen[$dir])) {
                    continue;
                }

                $seen[$dir] = true;
                $projects[] = $this->make($dir);
            }

            return new ProjectList($projects, $notFound, []);
        }

        $missing = [];

        foreach ($this->config->favorites() as $name) {

            $dir = $base . '/' . $name;

            if ($this->isProject($dir)) {
                $projects[] = $this->make($dir);
                $seen[$name] = true;
            } else {
                $missing[] = $name;
            }
        }

        if (!$favoritesOnly) {
            foreach ($this->subdirs() as $name) {
                if (!isset($seen[$name]) && $this->isProject("{$base}/{$name}")) {
                    $projects[] = $this->make("{$base}/{$name}");
                }
            }
        }

        return new ProjectList($projects, [], $missing);
    }

    private function findDir(string $wanted): ?string
    {
        $base = $this->config->baseDir();
        $wanted = basename(rtrim($wanted, '/'));

        if ($wanted === '' || $wanted === '.' || $wanted === '..') {
            return null;
        }

        // Exact name first, then case-insensitive (ASCII; good enough for
        // project names). The listing is checked before the path itself so
        // that the real directory name is used on case-insensitive file
        // systems too (e.g. a macOS folder shared into a VM).
        $subdirs = $this->subdirs();

        foreach ([0, 1] as $pass) {
            foreach ($subdirs as $name) {
                $match = $pass === 0 ? $name === $wanted : strcasecmp($name, $wanted) === 0;

                if ($match && $this->isProject("{$base}/{$name}")) {
                    return "{$base}/{$name}";
                }
            }
        }

        return $this->isProject("{$base}/{$wanted}") ? "{$base}/{$wanted}" : null;
    }

    /** @return list<string> subdirectory names in base_dir, in byte order */
    private function subdirs(): array
    {
        $base = $this->config->baseDir();
        $entries = @scandir($base);

        if ($entries === false) {
            return [];
        }

        return array_values(array_filter(
            $entries,
            static fn (string $e) => $e[0] !== '.' && is_dir("{$base}/{$e}")
        ));
    }

    private function make(string $dir): Project
    {
        $name = basename($dir);

        return new Project(
            $name,
            $dir,
            in_array($name, $this->config->favorites(), true),
            $this->config->phpBinaryFor($name),
        );
    }
}
