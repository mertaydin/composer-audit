<?php

declare(strict_types=1);

namespace ComposerAudit\Project;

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
}
