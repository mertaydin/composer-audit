<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

final class OutdatedPackage
{
    public const MAJOR = 'MAJOR';
    public const MINOR = 'MINOR';
    public const PATCH = 'PATCH';
    public const DEV = 'DEV';
    public const OTHER = 'OTHER';

    public function __construct(
        public readonly string $name,
        public readonly string $version,     // installed
        public readonly string $latest,      // newest
        public readonly string $kind,        // MAJOR | MINOR | PATCH | DEV | OTHER
        public readonly ?int $diff,          // versions behind (in the relevant segment)
        public readonly string $abandoned,   // '' = not abandoned; suggested replacement or 'yes'
    ) {
    }
}
