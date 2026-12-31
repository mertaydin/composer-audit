<?php

declare(strict_types=1);

namespace ComposerAudit\Project;

final class Project
{
    public function __construct(
        public readonly string $name,
        public readonly string $dir,
        public readonly bool $favorite,
        public readonly ?string $phpBinary,
    ) {
    }

    /** Name shown in lists: favorites are marked with ★. */
    public function shownName(): string
    {
        return ($this->favorite ? '★ ' : '  ') . $this->name;
    }

    public function hasPackageLock(): bool
    {
        return is_file($this->dir . '/package-lock.json');
    }

    public function hasPackageJson(): bool
    {
        return is_file($this->dir . '/package.json');
    }

    public function hasComposer(): bool
    {
        return is_file($this->dir . '/composer.json');
    }

    /** Python: requirements.txt (pip-audit) */
    public function hasRequirements(): bool
    {
        return is_file($this->dir . '/requirements.txt');
    }

    /** Go: go.mod (govulncheck) */
    public function hasGoMod(): bool
    {
        return is_file($this->dir . '/go.mod');
    }
}
