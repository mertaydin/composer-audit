<?php

declare(strict_types=1);

namespace ComposerAudit\Tools;

use ComposerAudit\Cli\Output;
use ComposerAudit\Process\Process;
use ComposerAudit\Project\Project;

final class Composer
{
    /**
     * Deprecation line coming from Composer's own code (inside the phar).
     * An old composer on a new PHP (8.4) prints these on every command; they
     * have nothing to do with the project. Fix: composer self-update.
     */
    public const DEPRECATION_LINE = '/^(PHP )?Deprecat(ion Notice|ed): .* in phar:\/\//';

    /** @var array<string, true> projects already warned about */
    private static array $warned = [];

    /**
     * Composer command for the project. If project_php is set:
     *   [/usr/bin/php8.4, /usr/local/bin/composer, ...args]
     *
     * @return list<string>
     */
    public static function command(Project $project, Output $out, string ...$args): array
    {
        $composer = Process::which('composer') ?? 'composer';

        if ($project->phpBinary !== null) {

            if (is_executable($project->phpBinary)) {
                return [$project->phpBinary, $composer, ...$args];
            }

            if (!isset(self::$warned[$project->name])) {
                self::$warned[$project->name] = true;
                $out->error("{$project->name}: {$project->phpBinary} set in project_php not found, using the default PHP.");
            }
        }

        return [$composer, ...$args];
    }
}
