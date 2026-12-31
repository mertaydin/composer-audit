<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Project\ProjectFinder;

/**
 * Lists the discovered projects (honours --only / --favorites; --names: plain list).
 * Same selection as audit: a requirements.txt or go.mod also makes a project.
 */
final class ProjectsCommand implements Command
{
    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $list = (new ProjectFinder($config, ['requirements.txt', 'go.mod']))->find($args->only(), $args->has('favorites'));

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
            ['gray', 11, 'NPM/PIP/GO'],
        ]);
        $frame->thin();

        if ($list->count() === 0) {
            $frame->line('No project with a composer.json, requirements.txt or go.mod matches the selected criteria.', 'yellow');
        }

        foreach ($list->projects as $p) {
            $lock = is_file($p->dir . '/composer.lock');
            $other = array_filter([
                $p->hasPackageLock() ? 'npm' : ($p->hasPackageJson() ? 'nolock' : ''),
                $p->hasRequirements() ? 'pip' : '',
                $p->hasGoMod() ? 'go' : '',
            ]);

            $frame->row([
                ['white', 28, $p->shownName()],
                $p->hasComposer()
                    ? [$p->phpBinary !== null ? 'magenta' : 'gray', 20, $p->phpBinary ?? 'default']
                    : ['gray', 20, '-'],
                $p->hasComposer() ? [$lock ? 'green' : 'yellow', 10, $lock ? 'lock' : 'no lock'] : ['gray', 10, '-'],
                [$other !== [] ? 'green' : 'gray', 11, $other !== [] ? implode(' ', $other) : '-'],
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
