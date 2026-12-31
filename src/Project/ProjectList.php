<?php

declare(strict_types=1);

namespace ComposerAudit\Project;

use ComposerAudit\Config\Config;

/** Result of ProjectFinder. */
final class ProjectList
{
    /**
     * @param list<Project> $projects   projects to scan (ordered)
     * @param list<string> $notFound    names given with --only that were not found
     * @param list<string> $missingFavorites  configured favorites with no directory/composer.json
     */
    public function __construct(
        public readonly array $projects,
        public readonly array $notFound,
        public readonly array $missingFavorites,
    ) {
    }

    public function count(): int
    {
        return count($this->projects);
    }

    public function favoriteCount(): int
    {
        return count(array_filter($this->projects, static fn (Project $p) => $p->favorite));
    }

    /**
     * Why the selection is empty, for the error message.
     *
     * @param bool $favoritesOnly  --favorites was given
     * @param bool $only           --only was given
     */
    public function emptyReason(string $baseDir, bool $favoritesOnly, bool $only, string $marker = 'a composer.json'): string
    {
        $configFiles = Config::SYSTEM_FILE . ' or ' . Config::userFile();

        if ($only) {
            return "None of the projects given with --only has {$marker} in {$baseDir}"
                . ' (list them with: composer-audit projects --names).';
        }

        if ($favoritesOnly && $this->missingFavorites === []) {
            return "--favorites: no favorite projects are set. Add them to {$configFiles},"
                . ' e.g. "favorites = api, web" (list the names with: composer-audit projects --names).';
        }

        if ($favoritesOnly) {
            return "--favorites: none of the favorites has {$marker} in {$baseDir}: "
                . implode(', ', $this->missingFavorites)
                . ". Check the names in {$configFiles} (list them with: composer-audit projects --names).";
        }

        return "No project with {$marker} found in {$baseDir} (base_dir in {$configFiles}).";
    }
}
