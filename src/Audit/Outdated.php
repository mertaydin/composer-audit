<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** Result of `composer outdated --direct --format=json`. */
final class Outdated
{
    /** @param list<OutdatedPackage> $packages */
    public function __construct(public readonly array $packages)
    {
    }

    /** Null if unparseable. */
    public static function parse(string $json): ?self
    {
        $data = Json::decode($json);

        if ($data === null) {
            return null;
        }

        $packages = [];

        foreach ((array) ($data['installed'] ?? []) as $p) {

            if (!is_array($p)) {
                continue;
            }

            $version = Json::text($p['version'] ?? '');
            $latest = Json::text($p['latest'] ?? '');

            if ($latest === '' || ($p['latest-status'] ?? '') === 'up-to-date') {
                continue;
            }

            $a = self::parts($version);
            $b = self::parts($latest);
            $kind = OutdatedPackage::OTHER;
            $diff = null;

            if (str_starts_with($version, 'dev-') || str_starts_with($latest, 'dev-') || $a === null || $b === null) {
                $kind = OutdatedPackage::DEV;
            } elseif ($b[0] > $a[0]) {
                $kind = OutdatedPackage::MAJOR;
                $diff = $b[0] - $a[0];
            } elseif ($b[0] === $a[0] && $b[1] > $a[1]) {
                $kind = OutdatedPackage::MINOR;
                $diff = $b[1] - $a[1];
            } elseif ($b[0] === $a[0] && $b[1] === $a[1] && $b[2] > $a[2]) {
                $kind = OutdatedPackage::PATCH;
                $diff = $b[2] - $a[2];
            }

            $abandoned = $p['abandoned'] ?? false;
            $abandoned = $abandoned === false ? '' : (is_string($abandoned) && $abandoned !== '' ? $abandoned : 'yes');

            $packages[] = new OutdatedPackage(
                Json::text($p['name'] ?? '?'),
                self::show($version),
                self::show($latest),
                $kind,
                $diff,
                $abandoned,
            );
        }

        return new self($packages);
    }

    public function count(string $kind): int
    {
        return count(array_filter($this->packages, static fn (OutdatedPackage $p) => $p->kind === $kind));
    }

    /** @return array{0: int, 1: int, 2: int}|null [major, minor, patch] */
    private static function parts(string $version): ?array
    {
        $version = ltrim($version, 'vV');

        if (!preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $m)) {
            return null;
        }

        return [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
    }

    /** Display form: strips the leading "v" and the commit hash of dev versions. */
    private static function show(string $version): string
    {
        return ltrim(explode(' ', trim($version))[0], 'vV');
    }
}
