<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

use ComposerAudit\Config\Config;
use ComposerAudit\Project\ProjectList;

/**
 * Common header frame for scan commands (print_header in the old .sh):
 * title, date, mode, directory, filter, project count, parallel jobs, timeout.
 */
final class ScanHeader
{
    public static function render(
        Frame $frame,
        string $title,
        string $mode,
        Config $config,
        ProjectList $list,
        Args $args,
        ?int $jobs,
    ): void {
        $frame->header($title, date('d.m.Y  H:i'));

        $frame->line("Mode         : {$mode}");
        $frame->line("Base dir     : {$config->baseDir()}");
        $frame->line('Filter       : ' . self::filter($args));
        $frame->line("Projects     : {$list->count()}  (★ {$list->favoriteCount()} favorite)");

        if ($jobs !== null) {
            $frame->line("Parallel jobs: {$jobs}");
        }

        $frame->line("Timeout      : {$config->timeout()}s / command");

        foreach ($list->notFound as $name) {
            $frame->line("! Project not found: {$name}", 'yellow');
        }
    }

    public static function filter(Args $args): string
    {
        if ($args->only() !== []) {
            return '--only ' . implode(',', $args->only());
        }

        if ($args->has('favorites')) {
            return '--favorites (favorites only)';
        }

        return 'none (all projects)';
    }
}
