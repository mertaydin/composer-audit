<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** A single security advisory (composer or npm). */
final class Advisory
{
    public function __construct(
        public readonly string $source,     // 'composer' | 'npm' | 'pip' | 'go'
        public readonly string $package,
        public readonly string $id,         // CVE, GHSA or advisory ID
        public readonly string $severity,   // as reported (English)
        public readonly string $title,
        public readonly string $affected,
        public readonly string $link,
        /** npm: packages this one is vulnerable through (no advisory of its own) */
        public readonly array $via = [],
    ) {
    }

    /** Identity used for the ignore list and to recognise an advisory between runs. */
    public function key(): string
    {
        return $this->source . '|' . $this->package . '|' . ($this->id !== '-' ? $this->id : 'via');
    }
}
