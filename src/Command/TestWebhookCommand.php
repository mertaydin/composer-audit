<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Notify\MailConfig;
use ComposerAudit\Notify\Webhook;
use ComposerAudit\Notify\WebhookMessage;
use ComposerAudit\Report\Report;

/** test-webhook: sends a test message to every WEBHOOK_URL. */
final class TestWebhookCommand implements Command
{
    public function __construct(private Webhook $webhook)
    {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        if (!$this->webhook->configured() && $this->webhook->invalid() === []) {
            $out->error('WEBHOOK_URL is not set in ' . MailConfig::path() . ' (see man composer-audit).');
            return 2;
        }

        $host = gethostname() ?: 'localhost';

        $message = new WebhookMessage(
            'test',
            "Composer Audit: test message – {$host}",
            false,
            ['Server' => $host, 'Date' => date('d.m.Y H:i')],
            ['Targets' => array_map(
                static fn (array $t) => $t['format'] . ': ' . Webhook::mask($t['url']), $this->webhook->targets())],
            [],
            'If you can read this, composer-audit can notify this channel.',
        );

        return $this->webhook->send($message) ? 0 : 1;
    }
}
