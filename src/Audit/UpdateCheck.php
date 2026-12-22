<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** Packages to be updated, parsed from `composer update --dry-run` output. */
final class UpdateCheck
{
    /**
     * @param int $count number of packages to be updated
     * @param list<array{name: string, from: string, to: string}> $packages
     */
    public function __construct(
        public readonly int $count,
        public readonly array $packages,
    ) {
    }

    /** Composer writes package operations to stderr; pass stdout and stderr combined. */
    public static function parse(string $output): self
    {
        $count = 0;
        $packages = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {

            if (!preg_match('/^\s*- Upgrading/', $line)) {
                continue;
            }

            $count++;

            if (preg_match('/Upgrading\s+(\S+)\s+\((.*)\s+=>\s+(.*)\)/', $line, $m)) {
                $packages[] = ['name' => $m[1], 'from' => $m[2], 'to' => $m[3]];
            }
        }

        return new self($count, $packages);
    }
}
