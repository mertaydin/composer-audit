<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/**
 * Version helpers for package versions as composer prints them
 * ("v5.4.1", "1.8.2", "2.x-dev", "dev-main abc123").
 */
final class Version
{
    /** "v1.2.3" → "1.2.3"; null for dev versions and branches. */
    public static function normalize(string $version): ?string
    {
        $v = trim($version);
        $v = (string) preg_replace('/^v(?=\d)/i', '', $v);

        if ($v === '' || str_starts_with($v, 'dev-') || str_contains($v, '-dev') || !preg_match('/^\d+(\.\d+)*/', $v)) {
            return null;
        }

        return $v;
    }

    /** True for a release without -alpha/-beta/-RC (and not a dev version). */
    public static function isStable(string $version): bool
    {
        $v = self::normalize($version);

        return $v !== null && preg_match('/^\d+(\.\d+)*$/', $v) === 1;
    }

    /** First number of the version (null for dev versions). */
    public static function major(string $version): ?int
    {
        $v = self::normalize($version);

        return $v === null ? null : (int) $v;
    }

    /** -1, 0, 1 like version_compare; dev versions sort first. */
    public static function compare(string $a, string $b): int
    {
        $na = self::normalize($a);
        $nb = self::normalize($b);

        if ($na === null || $nb === null) {
            return ($na === null ? 0 : 1) <=> ($nb === null ? 0 : 1);
        }

        return version_compare($na, $nb);
    }

    /**
     * What kind of update from → to is, by semantic versioning:
     * 'major', 'minor', 'patch' or 'other' (dev versions, downgrades).
     * Below 1.0 a change in the second number is breaking, so it counts as major.
     */
    public static function kind(string $from, string $to): string
    {
        $a = self::normalize($from);
        $b = self::normalize($to);

        if ($a === null || $b === null || version_compare($b, $a) <= 0) {
            return 'other';
        }

        $pa = array_map('intval', explode('.', (string) preg_replace('/[^0-9.].*$/', '', $a)));
        $pb = array_map('intval', explode('.', (string) preg_replace('/[^0-9.].*$/', '', $b)));
        $pa = array_pad($pa, 3, 0);
        $pb = array_pad($pb, 3, 0);

        if ($pa[0] !== $pb[0]) {
            return 'major';
        }

        if ($pa[1] !== $pb[1]) {
            return $pa[0] === 0 ? 'major' : 'minor';
        }

        return 'patch';
    }

    /**
     * Whether the version is in an advisory's affected range, e.g.
     * ">=1.0,<1.8.4|>=2.0,<2.1.1" (| = or, comma or space = and).
     * Null if the range or the version cannot be read.
     */
    public static function inRange(string $version, string $range): ?bool
    {
        $v = self::normalize($version);
        $range = trim($range);

        if ($v === null || $range === '') {
            return null;
        }

        foreach (preg_split('/\s*\|\|?\s*/', $range) ?: [] as $alternative) {

            $parts = preg_split('/\s*,\s*|\s+(?=[<>=!])/', trim($alternative)) ?: [];
            $all = true;

            foreach ($parts as $part) {

                if (!preg_match('/^(<=|>=|<|>|==|=|!=)?\s*v?(\d+(?:\.\d+)*(?:-[A-Za-z0-9.]+)?)$/', trim($part), $m)) {
                    return null;
                }

                $op = $m[1] === '' || $m[1] === '==' ? '=' : $m[1];
                $ok = match ($op) {
                    '<'  => version_compare($v, $m[2], '<'),
                    '<=' => version_compare($v, $m[2], '<='),
                    '>'  => version_compare($v, $m[2], '>'),
                    '>=' => version_compare($v, $m[2], '>='),
                    '!=' => version_compare($v, $m[2], '!='),
                    default => version_compare($v, $m[2], '=='),
                };

                if (!$ok) {
                    $all = false;
                    break;
                }
            }

            if ($all) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any of the ranges contains the version (null if one cannot be read
     * and none matched).
     *
     * @param list<string> $ranges
     */
    public static function inAnyRange(string $version, array $ranges): ?bool
    {
        $unknown = false;

        foreach ($ranges as $range) {
            $r = self::inRange($version, $range);
            if ($r === true) {
                return true;
            }
            if ($r === null) {
                $unknown = true;
            }
        }

        return $unknown ? null : false;
    }
}
