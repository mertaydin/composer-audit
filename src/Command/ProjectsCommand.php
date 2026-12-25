<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Project\ProjectFinder;

/** Lists the discovered projects (honours --only / --favorites; --names: plain list). */
final class ProjectsCommand implements Command
{
    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $list = (new ProjectFinder($config))->find($args->only(), $args->has('favorites'));

        // Plain list for scripts and shell completion
        if ($args->has('names')) {
            // Directory name: --only matches case-insensitively
            foreach ($list->projects as $p) {
                if (@fwrite(STDOUT, basename($p->dir) . "\n") === false) {
                    break;  // reader went away (e.g. | head)
                }
            }

            return $list->count() > 0 ? 0 : 2;
        }
        $frame = new Frame($out);

        $frame->header('PROJECTS', $config->baseDir());

        $frame->row([
            ['gray', 28, 'PROJECT'],
            ['gray', 20, 'PHP'],
            ['gray', 10, 'COMPOSER'],
            ['gray', 11, 'NPM LOCK'],
        ]);
        $frame->thin();

        if ($list->count() === 0) {
            $frame->line('No project with a composer.json matches the selected criteria.', 'yellow');
        }

        foreach ($list->projects as $p) {
            $frame->row([
                ['white', 28, $p->shownName()],
                [$p->phpBinary !== null ? 'magenta' : 'gray', 20, $p->phpBinary ?? 'default'],
                [is_file($p->dir . '/composer.lock') ? 'green' : 'yellow', 10, is_file($p->dir . '/composer.lock') ? 'lock' : 'no lock'],
                [$p->hasPackageLock() ? 'green' : 'gray', 11, $p->hasPackageLock() ? 'yes' : ($p->hasPackageJson() ? 'no' : '-')],
            ]);
        }

        $frame->middle();
        $frame->line("Total: {$list->count()} projects  (★ {$list->favoriteCount()} favorites)", 'light');

        foreach ($list->notFound as $name) {
            $frame->line("! Project not found: {$name}", 'yellow');
        }

        foreach ($list->missingFavorites as $name) {
            $frame->line("! Favorite not found: {$name}", 'yellow');
        }

        $frame->bottom();

        return $list->count() > 0 ? 0 : 2;
    }
}
