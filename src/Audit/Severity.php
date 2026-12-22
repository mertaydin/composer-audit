<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

final class Severity
{
    /** For sorting: critical 4 … low 1, unknown 0 */
    public static function rank(string $severity): int
    {
        return match (strtolower($severity)) {
            'critical'           => 4,
            'high'               => 3,
            'moderate', 'medium' => 2,
            'low'                => 1,
            default              => 0,
        };
    }

    /** Normalized lowercase label for display. */
    public static function label(string $severity): string
    {
        return match (strtolower($severity)) {
            'critical'           => 'critical',
            'high'               => 'high',
            'moderate', 'medium' => 'moderate',
            'low'                => 'low',
            'info'               => 'info',
            default              => $severity,
        };
    }
}
