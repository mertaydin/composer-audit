<?php

declare(strict_types=1);

namespace ComposerAudit\Support;

use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Laravel\SupportStatus;
use ComposerAudit\Project\ComposerMeta;

/**
 * End-of-support check of one project: its Laravel version (composer.lock)
 * and the PHP version it runs with (project_php, or the php command).
 *
 *   ended    security fixes have ended
 *   ending   security fixes end within SOON_DAYS
 *
 * audit shows these after the summary and writes them to the run log
 * ("support=" field); status, the shell hook and the digest read them back.
 */
final class EndOfSupport
{
    public const SOON_DAYS = 90;

    public const ENDED = 'ended';
    public const ENDING = 'ending';

    /**
     * @return list<array{label: string, version: string, status: SupportStatus, level: string}>
     *         label "Laravel 10" / "PHP 8.2", version as installed, level ENDED / ENDING / ''
     */
    public static function check(ComposerMeta $meta, string $phpVersion, ?SupportCalendar $laravel,
                                 ?SupportCalendar $php, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $found = [];

        if ($laravel !== null && $meta->laravelMajor() !== null) {
            $status = $laravel->status($meta->laravelMajor(), $today);
            $found[] = ['label' => 'Laravel ' . $meta->laravelMajor(), 'version' => $meta->laravelVersion,
                'status' => $status, 'level' => self::level($status, $today)];
        }

        if ($php !== null && ($key = $php->key($phpVersion)) !== null) {
            $status = $php->status($key, $today);
            $found[] = ['label' => "PHP {$key}", 'version' => $phpVersion,
                'status' => $status, 'level' => self::level($status, $today)];
        }

        return $found;
    }

    /** ENDED, ENDING or '' */
    public static function level(SupportStatus $s, string $today): string
    {
        if ($s->state === SupportStatus::EOL) {
            return self::ENDED;
        }

        if ($s->until !== null && self::daysLeft($s->until, $today) <= self::SOON_DAYS) {
            return self::ENDING;
        }

        return '';
    }

    /** Days from $today to $until (negative: in the past) */
    public static function daysLeft(string $until, string $today): int
    {
        return (int) round(((int) strtotime($until) - (int) strtotime($today)) / 86400);
    }

    /** "today", "tomorrow", "in 3 days" */
    public static function inDays(int $days): string
    {
        return match (true) {
            $days <= 0 => 'today',
            $days === 1 => 'tomorrow',
            default => "in {$days} days",
        };
    }

    /** One line for the report: "PHP 8.2.29: security fixes end 31.12.2026 (in 3 days)" */
    public static function describe(array $item, string $today): string
    {
        $s = $item['status'];
        $name = str_starts_with($item['label'], 'PHP') ? 'PHP' : 'Laravel';
        $what = $item['version'] !== '' ? "{$name} {$item['version']}" : $item['label'];
        $until = $s->until !== null ? SupportCalendar::date($s->until) : '';

        return $what . ': ' . match (true) {
            $s->state === SupportStatus::EOL      => 'security fixes ended' . ($until !== '' ? " {$until}" : ''),
            $s->state === SupportStatus::UNKNOWN  => 'not in the support calendar',
            $s->state === SupportStatus::SECURITY => "security fixes only, until {$until}",
            default                               => "supported, security fixes until {$until}",
        } . ($item['level'] === self::ENDING ? ' (' . self::inDays(self::daysLeft((string) $s->until, $today)) . ')' : '');
    }

    /** Report status of an item */
    public static function reportStatus(array $item): string
    {
        return match (true) {
            $item['level'] === self::ENDED                        => 'SUPPORT ENDED',
            $item['level'] === self::ENDING                       => 'SUPPORT ENDING',
            $item['status']->state === SupportStatus::SECURITY    => 'SECURITY ONLY',
            $item['status']->state === SupportStatus::UNKNOWN     => 'SUPPORT UNKNOWN',
            default                                               => 'SUPPORTED',
        };
    }

    /**
     * Run-log items grouped by version for display. An "ending" item whose
     * date has passed since the run counts as ended.
     *
     * @param list<array{project: string, label: string, level: string, until: string}> $items
     * @return array{ended: array<string, array{until: string, projects: list<string>}>, ending: array<string, array{until: string, projects: list<string>}>}
     */
    public static function group(array $items, string $today): array
    {
        $groups = [self::ENDED => [], self::ENDING => []];

        foreach ($items as $item) {
            $level = $item['level'] === self::ENDING && $item['until'] !== '' && $item['until'] < $today
                ? self::ENDED
                : $item['level'];

            if (!isset($groups[$level])) {
                continue;
            }

            $groups[$level][$item['label']] ??= ['until' => $item['until'], 'projects' => []];
            if (!in_array($item['project'], $groups[$level][$item['label']]['projects'], true)) {
                $groups[$level][$item['label']]['projects'][] = $item['project'];
            }
        }

        // Laravel before PHP, older versions first
        foreach ($groups as &$g) {
            uksort($g, static fn ($a, $b) => version_compare(...self::sortKeys((string) $a, (string) $b)));
        }
        unset($g);

        return $groups;
    }

    /** @return array{0: string, 1: string} */
    private static function sortKeys(string $a, string $b): array
    {
        $key = static fn (string $l): string => (str_starts_with($l, 'Laravel') ? '0.' : '1.') . preg_replace('/^\D+/', '', $l);

        return [$key($a), $key($b)];
    }

    /** "shop, api" or, when every scanned project is listed, "all 8 projects" */
    public static function names(array $projects, int $total): string
    {
        return $total > 1 && count($projects) >= $total ? "all {$total} projects" : implode(', ', $projects);
    }

    /** Projects affected by any group */
    public static function projectCount(array $groups): int
    {
        $projects = [];

        foreach ($groups as $g) {
            foreach ($g as $x) {
                foreach ($x['projects'] as $p) {
                    $projects[$p] = true;
                }
            }
        }

        return count($projects);
    }
}
