<?php

declare(strict_types=1);

namespace ComposerAudit\Runner;

use ComposerAudit\Process\ProcessResult;
use ComposerAudit\Process\RunningProcess;

/** A single command to run in a project (composer audit, npm audit ...). */
final class Task
{
    public ?RunningProcess $process = null;
    public ?ProcessResult $result = null;

    /**
     * @param int $project index in ProjectList::$projects
     * @param string $kind task kind: 'composer-audit', 'npm-audit' ...
     * @param list<string> $command
     * @param array<string, string>|null $env
     */
    public function __construct(
        public readonly int $project,
        public readonly string $kind,
        public readonly array $command,
        public readonly string $cwd,
        public readonly ?array $env = null,
    ) {
    }
}
