<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;

interface Command
{
    /**
     * Exit codes: 0 = no issues, 1 = issues found,
     * 2 = some projects could not be checked / usage error.
     *
     * Result rows and the summary are added to $report; --report / --notify
     * output is written/sent by Application after the command finishes.
     */
    public function execute(Args $args, Config $config, Output $out, Report $report): int;
}
