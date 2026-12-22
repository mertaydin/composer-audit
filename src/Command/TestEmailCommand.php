<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Notify\Mailer;
use ComposerAudit\Report\Report;

/** test-email (formerly: --test-email): tests the e-mail settings. */
final class TestEmailCommand implements Command
{
    public function __construct(private Mailer $mailer)
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $host = (string) gethostname();

        $body = "This is a test e-mail.\n\n"
            . "Sender    : composer-audit\n"
            . "Server    : {$host}\n"
            . 'Date      : ' . date('d.m.Y H:i') . "\n"
            . "Method    : {$this->mailer->method()}\n"
            . "Recipient : {$this->mailer->recipients()}\n";

        return $this->mailer->send("[Composer Audit] Test e-mail – {$host}", $body) ? 0 : 1;
    }
}
