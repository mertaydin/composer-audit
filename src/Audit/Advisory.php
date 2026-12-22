<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** A single security advisory (composer or npm). */
final class Advisory
{
    public function __construct(
        public readonly string $source,     // 'composer' | 'npm'
        public readonly string $package,
        public readonly string $id,         // CVE, GHSA or advisory ID
        public readonly string $severity,   // as reported (English)
        public readonly string $title,
        public readonly string $affected,
        public readonly string $link,
    ) {
    }
}
