<?php

declare(strict_types=1);

namespace ComposerAudit\Notify;

use ComposerAudit\Cli\Output;
use ComposerAudit\Process\Process;
use ComposerAudit\Tools\ErrorSummary;

/**
 * Chat / HTTP notifications: WEBHOOK_URL in mail.conf (permissions 600; a
 * webhook URL is a secret).
 *
 *     WEBHOOK_URL="https://hooks.slack.com/services/T000/B000/XXXX"
 *
 * Several URLs may be given, separated by spaces or commas. The format is
 * chosen from the host name and can be forced with a prefix:
 *
 *     slack:    hooks.slack.com, chat.googleapis.com  {"text": ...}
 *               (also Mattermost / Rocket.Chat with the prefix)
 *     teams:    *.webhook.office.com, *.logic.azure.com, *.powerplatform.com
 *               (Adaptive Card, as Teams "Workflows" expect it)
 *     discord:  discord.com/api/webhooks              {"content": ...}
 *     json:     anything else: structured JSON for your own endpoint
 *
 *     WEBHOOK_URL="teams:https://example.com/hook json:https://ci.example.com/x"
 *
 * Sent with curl; the URL is passed on stdin so it never shows in ps output.
 */
final class Webhook
{
    public const FORMATS = ['slack', 'teams', 'discord', 'json'];

    /** Lines of a chat message, before "…and N more" */
    private const MAX_LINES = 15;

    /** @var list<array{format: string, url: string}> */
    private array $targets = [];

    /** @var list<string> entries that are not http(s) URLs */
    private array $invalid = [];

    public function __construct(MailConfig $config, private Output $out, private string $version = '')
    {
        $raw = trim($config->get('WEBHOOK_URL'));

        foreach ($raw === '' ? [] : preg_split('/[\s,]+/', $raw) as $entry) {

            $format = null;

            if (preg_match('/^(' . implode('|', self::FORMATS) . '):(https?:\/\/.+)$/i', $entry, $m)) {
                [$format, $entry] = [strtolower($m[1]), $m[2]];
            }

            if (!preg_match('#^https?://[^/\s]+#i', $entry)) {
                $this->invalid[] = $entry;
                continue;
            }

            $this->targets[] = ['format' => $format ?? self::detect($entry), 'url' => $entry];
        }
    }

    public function configured(): bool
    {
        return $this->targets !== [];
    }

    /** @return list<array{format: string, url: string}> */
    public function targets(): array
    {
        return $this->targets;
    }

    /** @return list<string> */
    public function invalid(): array
    {
        return $this->invalid;
    }

    public static function detect(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        $ends = static fn (string $suffix): bool => $host === $suffix || str_ends_with($host, '.' . $suffix);

        return match (true) {
            $ends('hooks.slack.com'), $ends('chat.googleapis.com')                          => 'slack',
            $ends('webhook.office.com'), $ends('logic.azure.com'), $ends('powerplatform.com') => 'teams',
            ($ends('discord.com') || $ends('discordapp.com')) && str_starts_with($path, '/api/webhooks') => 'discord',
            default => 'json',
        };
    }

    /** Host only, for messages: the path of a webhook URL is its secret */
    public static function mask(string $url): string
    {
        $scheme = (string) parse_url($url, PHP_URL_SCHEME);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return "{$scheme}://{$host}" . ($port !== null ? ":{$port}" : '') . '/…';
    }

    /** Sends to every URL; true if all of them accepted it */
    public function send(WebhookMessage $message): bool
    {
        if ($this->invalid !== []) {
            $this->out->error('WEBHOOK_URL: not an http(s) URL, skipped: ' . implode(', ', array_map(
                static fn (string $e) => strlen($e) > 24 ? substr($e, 0, 24) . '…' : $e, $this->invalid)));
        }

        $ok = $this->invalid === [];

        foreach ($this->targets as $t) {

            [$sent, $detail] = $this->post($t['url'], $this->payload($t['format'], $message));
            $where = $t['format'] . ' (' . self::mask($t['url']) . ')';

            if ($sent) {
                $this->out->colored('green', "✓ Webhook sent: {$where}");
            } else {
                $this->out->error("Webhook could not be sent: {$where}: {$detail}");
                $ok = false;
            }
        }

        return $ok;
    }

    // ============================================================
    // PAYLOADS
    // ============================================================

    public function payload(string $format, WebhookMessage $m): string
    {
        $data = match ($format) {
            'slack'   => ['text' => $this->text($m, '*', '•')],
            'discord' => ['content' => self::cut($this->text($m, '**', '•'), 1900)],
            'teams'   => $this->teams($m),
            default   => $this->json($m),
        };

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    }

    /** Plain chat text with light markup: $bold is * (Slack) or ** (Discord) */
    private function text(WebhookMessage $m, string $bold, string $bullet): string
    {
        $t = ($m->alert ? '🔴 ' : '🟢 ') . $bold . $m->title . $bold . "\n";

        if ($m->facts !== []) {
            $t .= implode(' · ', array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($m->facts), $m->facts)) . "\n";
        }

        foreach ($m->sections as $title => $lines) {
            $t .= "\n" . $bold . $title . $bold . "\n";
            foreach (self::limit($lines) as $line) {
                $t .= "{$bullet} {$line}\n";
            }
        }

        return $t . "\n_" . $m->footer . '_';
    }

    /** @return array<string, mixed> Adaptive Card in a message (Teams Workflows and connectors) */
    private function teams(WebhookMessage $m): array
    {
        $body = [[
            'type'   => 'TextBlock',
            'text'   => $m->title,
            'weight' => 'Bolder',
            'size'   => 'Medium',
            'color'  => $m->alert ? 'Attention' : 'Good',
            'wrap'   => true,
        ]];

        if ($m->facts !== []) {
            $body[] = ['type' => 'FactSet', 'facts' => array_map(
                static fn ($k, $v) => ['title' => (string) $k, 'value' => (string) $v], array_keys($m->facts), $m->facts)];
        }

        foreach ($m->sections as $title => $lines) {
            $body[] = ['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'wrap' => true, 'spacing' => 'Medium'];
            $body[] = ['type' => 'TextBlock', 'wrap' => true, 'spacing' => 'Small',
                'text' => implode("\n", array_map(static fn ($l) => "- {$l}", self::limit($lines)))];
        }

        $body[] = ['type' => 'TextBlock', 'text' => $m->footer, 'size' => 'Small', 'isSubtle' => true, 'wrap' => true];

        return [
            'type'        => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content'     => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type'    => 'AdaptiveCard',
                    'version' => '1.4',
                    'body'    => $body,
                ],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function json(WebhookMessage $m): array
    {
        return [
            'source'  => 'composer-audit',
            'version' => $this->version,
            'host'    => gethostname() ?: 'localhost',
            'date'    => date('c'),
            'event'   => $m->event,
            'alert'   => $m->alert,
            'title'   => $m->title,
            'facts'   => (object) $m->facts,
            'items'   => $m->items,
            'text'    => $this->text($m, '*', '-'),
        ];
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function limit(array $lines): array
    {
        if (count($lines) <= self::MAX_LINES) {
            return $lines;
        }

        $more = count($lines) - self::MAX_LINES + 1;

        return [...array_slice($lines, 0, self::MAX_LINES - 1), "…and {$more} more"];
    }

    private static function cut(string $s, int $max): string
    {
        return mb_strlen($s) <= $max ? $s : mb_substr($s, 0, $max - 1) . '…';
    }

    // ============================================================
    // SENDING
    // ============================================================

    /** @return array{0: bool, 1: string} */
    private function post(string $url, string $body): array
    {
        $curl = Process::which('curl');

        if ($curl === null) {
            return [false, 'curl not found (sudo apt install curl)'];
        }

        $file = tempnam(sys_get_temp_dir(), 'composer-audit-hook');

        if ($file === false) {
            return [false, 'could not create temp file'];
        }

        chmod($file, 0600);
        file_put_contents($file, $body);

        // URL and body file via a curl config on stdin: nothing secret in ps output
        $q = static fn (string $s): string => '"' . addcslashes($s, '\\"') . '"';
        $config = 'url = ' . $q($url) . "\n"
            . 'header = "Content-Type: application/json; charset=utf-8"' . "\n"
            . 'data-binary = ' . $q('@' . $file) . "\n";

        $r = Process::run([$curl, '--silent', '--show-error', '--max-time', '30', '--proto', '=http,https',
            '--output', '-', '--write-out', '\n%{http_code}', '--config', '-'], null, 45, null, $config);

        @unlink($file);

        if (!$r->ok()) {
            return [false, "curl exit code {$r->exitCode}: " . ErrorSummary::of($r->stderr)];
        }

        $out = rtrim($r->stdout);
        $pos = strrpos($out, "\n");
        $code = (int) ($pos === false ? $out : substr($out, $pos + 1));
        $response = trim($pos === false ? '' : substr($out, 0, $pos));

        if ($code >= 200 && $code < 300) {
            return [true, ''];
        }

        return [false, "HTTP {$code}" . ($response !== '' ? ': ' . self::cut((string) preg_replace('/\s+/', ' ', $response), 160) : '')];
    }
}
