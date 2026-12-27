<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** Packages to be updated, parsed from `composer update --dry-run` output. */
final class UpdateCheck
{
    public const KINDS = ['patch', 'minor', 'major', 'other'];

    /**
     * @param int $count number of packages to be updated
     * @param list<array{name: string, from: string, to: string, kind: string}> $packages
     */
    public function __construct(
        public readonly int $count,
        public readonly array $packages,
    ) {
    }

    /**
     * Composer writes package operations to stderr; pass stdout and stderr combined.
     * When vendor/ is installed, a dry run lists every upgrade twice ("Lock file
     * operations" and "Package operations"): each one is counted once.
     */
    public static function parse(string $output): self
    {
        $count = 0;
        $packages = [];
        $seen = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {

            if (!preg_match('/^\s*- Upgrading/', $line) || isset($seen[trim($line)])) {
                continue;
            }

            $seen[trim($line)] = true;
            $count++;

            if (preg_match('/Upgrading\s+(\S+)\s+\((.*)\s+=>\s+(.*)\)/', $line, $m)) {
                $packages[] = ['name' => $m[1], 'from' => $m[2], 'to' => $m[3], 'kind' => Version::kind($m[2], $m[3])];
            }
        }

        return new self($count, $packages);
    }

    /** @return array{patch: int, minor: int, major: int, other: int} */
    public function kinds(): array
    {
        $kinds = array_fill_keys(self::KINDS, 0);

        foreach ($this->packages as $p) {
            $kinds[$p['kind']]++;
        }

        // Upgrades whose versions could not be read
        $kinds['other'] += $this->count - count($this->packages);

        return $kinds;
    }

    /**
     * "3 patch, 1 minor" (kinds with a count only).
     *
     * @param array<string, int> $kinds
     */
    public static function describe(array $kinds): string
    {
        $parts = [];

        foreach (self::KINDS as $k) {
            if (($kinds[$k] ?? 0) > 0) {
                $parts[] = $kinds[$k] . ' ' . $k;
            }
        }

        return implode(', ', $parts);
    }
}
