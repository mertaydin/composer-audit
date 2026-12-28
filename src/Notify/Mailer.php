<?php

declare(strict_types=1);

namespace ComposerAudit\Notify;

use ComposerAudit\Cli\Output;
use ComposerAudit\Process\Process;
use ComposerAudit\Tools\ErrorSummary;

/**
 * Sends plain-text email, optionally with attachments (the digest attaches
 * its HTML page).
 * Uses SMTP via curl if SMTP_URL is set, otherwise the system sendmail.
 */
final class Mailer
{
    /** @param string $recipients recipients given with --notify-email (empty: NOTIFY_EMAIL) */
    public function __construct(
        private MailConfig $config,
        private Output $out,
        private string $recipients = '',
    ) {
    }

    /** Comma-separated recipients */
    public function recipients(): string
    {
        $to = $this->recipients !== '' ? $this->recipients : $this->config->get('NOTIFY_EMAIL');

        return str_replace(' ', '', $to);
    }

    public function method(): string
    {
        $url = $this->config->get('SMTP_URL');

        return $url !== '' ? "SMTP ({$url})" : 'sendmail';
    }

    /** @param list<array{name: string, type: string, content: string}> $attachments */
    public function send(string $subject, string $body, array $attachments = []): bool
    {
        $to = $this->recipients();

        if ($to === '') {
            $this->out->error('No email recipient (--notify-email or NOTIFY_EMAIL).');
            return false;
        }

        $from = $this->config->get('MAIL_FROM', 'Composer Audit <composer-audit@' . gethostname() . '>');
        $fromAddr = preg_match('/<([^>]+)>/', $from, $m) ? $m[1] : $from;

        $message = 'From: ' . $from . "\r\n"
            . 'To: ' . str_replace(',', ', ', $to) . "\r\n"
            . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
            . 'Date: ' . date('r') . "\r\n"
            . "MIME-Version: 1.0\r\n"
            . self::content($body, $attachments);

        [$ok, $detail] = $this->config->get('SMTP_URL') !== ''
            ? $this->viaSmtp($message, $fromAddr, $to)
            : $this->viaSendmail($message, $fromAddr);

        if ($ok) {
            $this->out->colored('green', "✓ Email sent: {$to}");
        } else {
            $this->out->error("Email could not be sent: {$detail} (settings: {$this->config->file})");
        }

        return $ok;
    }

    /**
     * The Content-Type headers and the body: text/plain alone, or
     * multipart/mixed with the text first and each attachment in base64.
     *
     * @param list<array{name: string, type: string, content: string}> $attachments
     */
    private static function content(string $body, array $attachments): string
    {
        $text = (string) preg_replace("/\r?\n/", "\r\n", $body);

        if ($attachments === []) {
            return "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n"
                . "\r\n"
                . $text;
        }

        $boundary = '=_composer-audit_' . bin2hex(random_bytes(12));

        $mime = "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n"
            . "\r\n"
            . "This is a multi-part message in MIME format.\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n"
            . "\r\n"
            . $text . "\r\n";

        foreach ($attachments as $a) {
            $name = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $a['name']);
            $mime .= "--{$boundary}\r\n"
                . "Content-Type: {$a['type']}; charset=UTF-8; name=\"{$name}\"\r\n"
                . "Content-Disposition: attachment; filename=\"{$name}\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . "\r\n"
                . chunk_split(base64_encode($a['content']), 76, "\r\n");
        }

        return $mime . "--{$boundary}--\r\n";
    }

    /** @return array{0: bool, 1: string} */
    private function viaSmtp(string $message, string $fromAddr, string $to): array
    {
        $curl = Process::which('curl');

        if ($curl === null) {
            return [false, 'curl not found (sudo apt install curl)'];
        }

        $url = $this->config->get('SMTP_URL');

        // Message goes in a temp file (owner-readable only), credentials via stdin,
        // so they never appear on the command line (ps output).
        $file = tempnam(sys_get_temp_dir(), 'composer-audit-mail');

        if ($file === false) {
            return [false, 'could not create temp file'];
        }

        chmod($file, 0600);
        file_put_contents($file, $message);

        $cmd = [$curl, '--silent', '--show-error', '--max-time', '60', '--url', $url];

        // STARTTLS is required for smtp:// (can be disabled with SMTP_STARTTLS=0)
        if (str_starts_with($url, 'smtp://') && $this->config->get('SMTP_STARTTLS', '1') !== '0') {
            $cmd[] = '--ssl-reqd';
        }

        array_push($cmd, '--mail-from', $fromAddr);

        foreach (explode(',', $to) as $addr) {
            if ($addr !== '') {
                array_push($cmd, '--mail-rcpt', $addr);
            }
        }

        array_push($cmd, '--upload-file', $file);

        $input = null;
        $user = $this->config->get('SMTP_USER');

        if ($user !== '') {
            $cred = addcslashes($user . ':' . $this->config->get('SMTP_PASS'), '\\"');
            $cmd[] = '--config';
            $cmd[] = '-';
            $input = "user = \"{$cred}\"\n";
        }

        $r = Process::run($cmd, null, 90, null, $input);

        @unlink($file);

        return [$r->ok(), $r->ok() ? '' : "curl exit code {$r->exitCode}: " . ErrorSummary::of($r->stderr)];
    }

    /** @return array{0: bool, 1: string} */
    private function viaSendmail(string $message, string $fromAddr): array
    {
        // sendmail is often not in a regular user's PATH
        $sendmail = Process::which('sendmail');

        foreach (['/usr/sbin/sendmail', '/usr/lib/sendmail'] as $candidate) {
            if ($sendmail === null && is_executable($candidate)) {
                $sendmail = $candidate;
            }
        }

        if ($sendmail === null) {
            return [false, 'SMTP_URL is not set and sendmail is not available'];
        }

        $r = Process::run([$sendmail, '-t', '-oi', '-f', $fromAddr], null, 60, null, $message);

        return [$r->ok(), $r->ok() ? '' : "sendmail exit code {$r->exitCode}: " . ErrorSummary::of($r->stderr)];
    }
}
