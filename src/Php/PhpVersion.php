<?php

declare(strict_types=1);

namespace ComposerAudit\Php;

use ComposerAudit\Process\Process;
use ComposerAudit\Project\Project;

/** Version of a PHP binary ("8.3.6"), asked once per binary. */
final class PhpVersion
{
    /** @var array<string, string> binary => version ('' = unknown) */
    private static array $cache = [];

    public static function of(string $binary): string
    {
        if ($binary === '') {
            return '';
        }

        if (!isset(self::$cache[$binary])) {
            $r = Process::run([$binary, '-r', 'echo PHP_VERSION;'], null, 10);
            self::$cache[$binary] = $r->ok() ? trim($r->stdout) : '';
        }

        return self::$cache[$binary];
    }

    /** The PHP a project runs composer with: its project_php binary, or the php command */
    public static function forProject(Project $p): string
    {
        if ($p->phpBinary !== null && is_executable($p->phpBinary)) {
            return self::of($p->phpBinary);
        }

        return self::of(Process::which('php') ?? '');
    }
}
