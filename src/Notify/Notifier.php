<?php

declare(strict_types=1);

namespace ComposerAudit\Notify;

use ComposerAudit\Cli\Output;

/**
 * --notify*: sends one notification through every configured channel:
 * e-mail (NOTIFY_EMAIL or --notify-email) and webhooks (WEBHOOK_URL).
 */
final class Notifier
{
    public function __construct(
        private Output $out,
        private ?Mailer $mailer,
        private ?Webhook $webhook,
    ) {
    }

    public static function create(MailConfig $config, Output $out, string $recipients, string $version): self
    {
        $mailer = new Mailer($config, $out, $recipients);
        $webhook = new Webhook($config, $out, $version);

        return new self(
            $out,
            $mailer->recipients() !== '' ? $mailer : null,
            $webhook->configured() || $webhook->invalid() !== [] ? $webhook : null,
        );
    }

    public function hasChannel(): bool
    {
        return $this->mailer !== null || $this->webhook !== null;
    }

    /** "e-mail and webhook", for "nothing sent" lines */
    public function channels(): string
    {
        return implode(' and ', array_filter([
            $this->mailer !== null ? 'e-mail' : null,
            $this->webhook !== null ? 'webhook' : null,
        ]));
    }

    /**
     * True if every channel accepted it. Attachments go only to the e-mail.
     *
     * @param list<array{name: string, type: string, content: string}> $attachments
     */
    public function send(string $subject, string $mailBody, WebhookMessage $message, array $attachments = []): bool
    {
        $ok = true;

        if ($this->mailer !== null) {
            $ok = $this->mailer->send($subject, $mailBody, $attachments) && $ok;
        }

        if ($this->webhook !== null) {
            $ok = $this->webhook->send($message) && $ok;
        }

        return $ok;
    }

    public function skipped(string $why): void
    {
        $this->out->colored('gray', "- Notification: {$why}, no {$this->channels()} sent.");
    }
}
