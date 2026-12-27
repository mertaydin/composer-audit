<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

/** "Did you mean …?" for a mistyped command or option. */
final class Suggest
{
    /**
     * The closest candidate, or null when none is close enough.
     * Allows about one typo per three characters (at most 3): "favroites" →
     * "favorites", "adit" → "audit", but "x" suggests nothing.
     *
     * @param iterable<string> $candidates
     */
    public static function closest(string $input, iterable $candidates): ?string
    {
        $input = strtolower($input);

        if ($input === '') {
            return null;
        }

        $limit = max(1, min(3, intdiv(strlen($input), 3)));
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($candidates as $candidate) {
            $distance = levenshtein($input, $candidate);

            if ($distance <= $limit && $distance < $bestDistance) {
                $best = $candidate;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /** " Did you mean --favorites?" (with the leading space) or an empty string. */
    public static function text(?string $suggestion, string $prefix = ''): string
    {
        return $suggestion !== null ? " Did you mean {$prefix}{$suggestion}?" : '';
    }
}
