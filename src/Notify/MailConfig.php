<?php

declare(strict_types=1);

namespace ComposerAudit\Notify;

use ComposerAudit\Cli\Output;

/**
 * Notification settings (e-mail and webhook): ~/.config/composer-audit/mail.conf (permissions must be 600)
 *
 *     NOTIFY_EMAIL="me@example.com"
 *     MAIL_FROM="Composer Audit <audit@example.com>"
 *     SMTP_URL="smtps://smtp.example.com:465"   # empty: sendmail is used
 *     SMTP_USER="audit@example.com"
 *     SMTP_PASS="app-password"
 *     SMTP_STARTTLS=1                            # for smtp:// (0 = off)
 *     WEBHOOK_URL="https://hooks.slack.com/services/..."   # see Webhook
 *
 * Same file and format as the old .sh version (KEY="value" lines; never
 * executed as a shell script, only parsed).
 */
final class MailConfig
{
    private const KEYS = ['NOTIFY_EMAIL', 'MAIL_FROM', 'SMTP_URL', 'SMTP_USER', 'SMTP_PASS', 'SMTP_STARTTLS', 'WEBHOOK_URL'];

    /** @param array<string, string> $values */
    private function __construct(private array $values, public readonly string $file)
    {
    }

    public static function path(): string
    {
        $base = getenv('XDG_CONFIG_HOME') ?: (getenv('HOME') ?: '/root') . '/.config';

        return $base . '/composer-audit/mail.conf';
    }

    /** @param Output|null $out for the permission warning (null: no warning) */
    public static function load(?Output $out): self
    {
        $file = self::path();
        $values = [];

        if (is_file($file)) {

            $perm = @fileperms($file);

            if ($out !== null && $perm !== false && ($perm & 0o077) !== 0) {
                $out->error("{$file} is readable by others. Recommended: chmod 600 {$file}");
            }

            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {

                if (!preg_match('/^\s*(?:export\s+)?([A-Z_]+)\s*=\s*(.*?)\s*$/', $line, $m)) {
                    continue;
                }

                $value = $m[2];

                if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $value, $q)) {
                    $value = stripcslashes($q[1]);
                } elseif (preg_match("/^'([^']*)'/", $value, $q)) {
                    $value = $q[1];
                } else {
                    $value = preg_replace('/\s+#.*$/', '', $value);
                }

                if (in_array($m[1], self::KEYS, true)) {
                    $values[$m[1]] = (string) $value;
                }
            }
        }

        return new self($values, $file);
    }

    public function get(string $key, string $default = ''): string
    {
        $v = $this->values[$key] ?? '';

        return $v !== '' ? $v : $default;
    }
}
