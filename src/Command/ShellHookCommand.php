<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\RunLog;

/**
 * Prints the bash code that shows the last audit result in the terminal:
 *
 *   eval "$(composer-audit shell-hook)"      (in ~/.bashrc)
 *
 * When the shell starts, and at a prompt after the run log has changed (a new
 * run finished), it prints `composer-audit status --brief`. At each prompt it
 * only compares the log's modification time, so the prompt stays fast.
 */
final class ShellHookCommand implements Command
{
    public function __construct(private RunLog $log)
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $log = escapeshellarg($this->log->path());

        // Written with fwrite: the code must not be coloured or framed
        fwrite(STDOUT, <<<BASH
        # composer-audit shell hook: shows the last audit result when the shell
        # starts and after each new run (checked at every prompt).
        # Enable it in ~/.bashrc:  eval "\$(composer-audit shell-hook)"
        if [[ \$- == *i* && -z \${__composer_audit_hook:-} ]]; then
            __composer_audit_hook=1
            __composer_audit_log={$log}
            __composer_audit_seen=
            __composer_audit_check() {
                local status=\$? mtime
                if [[ -f \$__composer_audit_log ]]; then
                    mtime=\$(stat -c %Y "\$__composer_audit_log" 2>/dev/null || stat -f %m "\$__composer_audit_log" 2>/dev/null)
                    if [[ -n \$mtime && \$mtime != "\$__composer_audit_seen" ]]; then
                        __composer_audit_seen=\$mtime
                        command composer-audit status --brief 2>/dev/null
                    fi
                fi
                return \$status
            }
            __composer_audit_check
            PROMPT_COMMAND="__composer_audit_check\${PROMPT_COMMAND:+; \$PROMPT_COMMAND}"
        fi

        BASH);

        return 0;
    }
}
