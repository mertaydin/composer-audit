<?php

declare(strict_types=1);

namespace ComposerAudit\Notify;

use ComposerAudit\Report\Digest;
use ComposerAudit\Report\Report;

/**
 * A short notification for chat: title, a few facts, and sections of
 * one-line items. Built from a Report; Webhook turns it into the payload of
 * each format.
 */
final class WebhookMessage
{
    /** Project rows that are not worth a chat line */
    private const QUIET = ['CLEAN', 'UP TO DATE', 'COMPATIBLE', 'SKIPPED', 'NOT LARAVEL', 'IGNORED', 'BELOW MIN SEVERITY',
        'SUPPORTED', 'SECURITY ONLY'];

    /**
     * @param array<string, string> $facts label => value
     * @param array<string, list<string>> $sections title => lines
     * @param list<array<string, string>> $items structured rows (json format)
     */
    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly bool $alert,
        public readonly array $facts = [],
        public readonly array $sections = [],
        public readonly array $items = [],
        public readonly string $footer = '',
    ) {
    }

    /** digest: the period's facts, and one section per heading of the digest */
    public static function fromDigest(Digest $d, string $title): self
    {
        $facts = ['Period' => $d->period(), 'Runs' => (string) count($d->runs)];

        if ($d->latest !== null) {
            $facts['Vulnerable now'] = count($d->latest['vulnerable']) . '/' . $d->latest['projects'];
            $facts['Updates now'] = count($d->latest['updates']) . '/' . $d->latest['projects'];
        }

        $sections = [];
        $items = [];
        $section = 'Digest';

        foreach ($d->lines() as [$color, $text]) {
            if ($color === '#') {
                $section = $text;
                continue;
            }
            $sections[$section][] = $text;
            $items[] = ['type' => $color === 'red' ? 'alert' : ($color === 'yellow' ? 'warning' : 'info'), 'section' => $section, 'detail' => $text];
        }

        $host = gethostname() ?: 'localhost';

        return new self('digest', $title, $d->alert(), $facts, $sections, $items,
            "{$host} · {$d->name()} · details: composer-audit status");
    }

    /**
     * @param array{new: list<array{0: string, 1: string}>, resolved: list<array{0: string, 1: string}>, known: int}|null $diff --notify-new
     */
    public static function fromReport(Report $r, string $title, ?array $diff = null): self
    {
        $facts = [];

        foreach ($r->summaryRows() as [$label, $value]) {
            if ($value !== '0' && !str_starts_with($value, '0/')) {
                $facts[$label] = $value;
            }
        }

        $sections = [];
        $items = [];

        if ($diff !== null) {
            foreach (['new' => 'New vulnerabilities', 'resolved' => 'Resolved'] as $key => $label) {
                foreach ($diff[$key] as [$project, $text]) {
                    $sections[$label][] = "{$project}: {$text}";
                    $items[] = ['type' => $key, 'project' => $project, 'detail' => $text];
                }
            }
        }

        foreach ($r->rows() as $row) {

            // per-package rows (advisories, outdated packages) stay in the e-mail
            if (($row['package'] !== '' && $row['status'] !== 'BLOCKED') || in_array($row['status'], self::QUIET, true)) {
                continue;
            }

            $what = $row['status'] . ($row['package'] !== '' ? " {$row['package']}" : '') . ($row['detail'] !== '' ? " – {$row['detail']}" : '');
            $sections['Needs attention'][] = "{$row['project']} ({$row['check']}): {$what}";
            $items[] = ['type' => 'row'] + $row;
        }

        $host = gethostname() ?: 'localhost';
        $footer = "{$host} · {$r->mode}" . ($r->filter !== '' ? " · {$r->filter}" : '')
            . " · {$r->projectCount} projects · {$r->duration()} · details: composer-audit status";

        $alert = $diff !== null ? $diff['new'] !== [] : $r->alertCount > 0;

        return new self($r->mode, $title, $alert, $facts, $sections, $items, $footer);
    }
}
