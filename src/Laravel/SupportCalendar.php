<?php

declare(strict_types=1);

namespace ComposerAudit\Laravel;

/**
 * Official Laravel support calendar.
 *
 * Source: https://laravel.com/docs/master/releases ("Support Policy")
 * Dates given as quarters on the official page (e.g. Q3 2027) are taken as the
 * last day of that quarter; the 'display' field shows that text on screen.
 * Versions older than the oldest one in the calendar are treated as end of life.
 *
 * When a new Laravel version is released, add a row to RELEASES and update
 * CHECKED.
 */
final class SupportCalendar
{
    public const SOURCE = 'laravel.com/docs/master/releases';
    public const CHECKED = '21.12.2026';

    /** major => [min PHP, max PHP, bug fixes end, security fixes end, display] */
    public const RELEASES = [
        10 => ['8.1', '8.3', '2024-08-06', '2025-02-04', ''],
        11 => ['8.2', '8.4', '2025-09-03', '2026-03-12', ''],
        12 => ['8.2', '8.5', '2026-08-13', '2027-02-24', ''],
        13 => ['8.3', '8.5', '2027-09-30', '2028-03-31', 'Q1 2028'],
    ];

    public static function status(?int $major, ?string $today = null): SupportStatus
    {
        $today ??= date('Y-m-d');

        if ($major === null) {
            return new SupportStatus(SupportStatus::UNKNOWN, '? Version unknown', 'yellow');
        }

        if (isset(self::RELEASES[$major])) {

            [$phpMin, $phpMax, $bugfix, $security, $display] = self::RELEASES[$major];
            $show = $display !== '' ? $display : self::date($security);

            return match (true) {
                $today > $security => new SupportStatus(SupportStatus::EOL, "✗ Support ended {$show}", 'red', $phpMin, $phpMax),
                $today > $bugfix   => new SupportStatus(SupportStatus::SECURITY, "! Security → {$show}", 'yellow', $phpMin, $phpMax),
                default            => new SupportStatus(SupportStatus::OK, "✓ Active → {$show}", 'green', $phpMin, $phpMax),
            };
        }

        if ($major < min(array_keys(self::RELEASES))) {
            return new SupportStatus(SupportStatus::EOL, '✗ Support ended', 'red');
        }

        return new SupportStatus(SupportStatus::UNKNOWN, '? Not in calendar', 'yellow');
    }

    /** 2027-02-24 → 24.02.2027 */
    public static function date(string $iso): string
    {
        return substr($iso, 8, 2) . '.' . substr($iso, 5, 2) . '.' . substr($iso, 0, 4);
    }
}
