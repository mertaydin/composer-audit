<?php

declare(strict_types=1);

namespace ComposerAudit\Report;

use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Support\EndOfSupport;

/**
 * digest --report FILE.html, and the attachment of the digest e-mail: the
 * same self-contained page style as HtmlReport (inline CSS and SVG, no
 * JavaScript, light and dark mode).
 *
 *   banner      vulnerabilities now (red), gaps or failed checks (yellow), clean (green)
 *   cards       runs, vulnerable and updatable projects now, days without a run
 *   now         the latest run, one row per project that needs attention
 *   period      what changed in the period
 *   per day     three bar charts (vulnerable, updates, runs) and the same numbers as a table
 */
final class DigestHtml
{
    private const TONES = ['red' => 'bad', 'yellow' => 'warn', 'green' => 'good', 'light' => 'muted'];

    public function __construct(private Digest $digest, private string $version = '')
    {
    }

    public function render(string $host): string
    {
        $d = $this->digest;

        $meta = [
            'Period'    => $d->period(),
            'Host'      => $host,
            'Runs'      => (string) count($d->runs),
            'Scope'     => $d->runs !== [] ? $d->scopes() : '—',
            'Generated' => date('Y-m-d H:i', $d->now),
        ];

        return HtmlReport::page('Composer Audit – ' . $d->name() . ' – ' . $host . ' – ' . date('Y-m-d', $d->now),
            'Composer Audit – ' . $d->name(), $meta,
            $this->banner() . "\n" . $this->cards() . "\n" . $this->now() . "\n" . $this->period() . "\n" . $this->perDay(),
            $this->version);
    }

    private function banner(): string
    {
        $d = $this->digest;
        $text = ucfirst($d->headline());

        if ($d->alert()) {
            return '<p class="banner bad"><span aria-hidden="true">✗</span> ' . HtmlReport::e($text) . '</p>';
        }

        $run = $d->latest;
        $warn = $d->missingDays !== [] || $d->failedChecks !== [] || $run['blocked'] !== [] || $run['unchecked'] !== [];

        return '<p class="banner ' . ($warn ? 'warn' : 'good') . '"><span aria-hidden="true">' . ($warn ? '!' : '✓')
            . '</span> ' . HtmlReport::e($text . ($warn ? ' · some runs or checks are missing (see below)' : '')) . '</p>';
    }

    private function cards(): string
    {
        $d = $this->digest;
        $run = $d->latest;

        if ($run === null) {
            return '';
        }

        $card = static function (string $label, int $value, ?int $total, string $tone): string {
            $bar = '';
            $shown = (string) $value;
            if ($total !== null && $total > 0) {
                $pct = round(100 * $value / $total, 1);
                $bar = '<span class="bar"><span class="fill ' . ($value > 0 ? $tone : 'muted') . '" style="width:' . $pct . '%"></span></span>';
                $shown = $value . '<small> / ' . $total . '</small>';
            }
            return '<div class="card"><div class="label">' . HtmlReport::e($label) . '</div><div class="value">'
                . $shown . '</div>' . $bar . '</div>';
        };

        return '<section><h2>Summary</h2><div class="cards">'
            . $card('Vulnerable projects now', count($run['vulnerable']), $run['projects'], 'bad')
            . $card('Projects with updates now', count($run['updates']), $run['projects'], 'warn')
            . $card('Audit runs', count($d->runs), null, 'good')
            . $card('Days without a run', count($d->missingDays), $d->days, 'warn')
            . '</div></section>';
    }

    /** The latest run, one row per project that needs attention */
    private function now(): string
    {
        $run = $this->digest->latest;

        if ($run === null) {
            return '<section><h2>Now</h2><p>No audit run was recorded in this period. Is the timer on? '
                . '<code>systemctl list-timers \'composer-audit@*\'</code></p></section>';
        }

        $title = 'Now <small class="hint">last run ' . HtmlReport::e(date('d.m H:i', (int) strtotime($run['time'])))
            . ' · ' . HtmlReport::e(Digest::scope($run['scope'])) . ' · ' . $run['projects'] . ' projects</small>';

        // End of support per project: "SUPPORT ENDED Laravel 10"
        $support = [];
        foreach (EndOfSupport::group($run['support'] ?? [], date('Y-m-d', $this->digest->now)) as $level => $groups) {
            foreach ($groups as $version => $g) {
                foreach ($g['projects'] as $p) {
                    $support[$p][] = HtmlReport::badge($level === EndOfSupport::ENDED ? 'SUPPORT ENDED' : 'SUPPORT ENDING')
                        . ' ' . HtmlReport::e($version . ($level === EndOfSupport::ENDING ? ', ' . SupportCalendar::date($g['until']) : ''));
                }
            }
        }

        $projects = array_unique([...array_keys($run['vulnerable']), ...array_keys($run['updates']),
            ...$run['blocked'], ...$run['unchecked'], ...array_keys($support)]);

        if ($projects === []) {
            return '<section><h2>' . $title . '</h2><p class="banner good"><span aria-hidden="true">✓</span> All '
                . $run['projects'] . ' projects: no vulnerabilities, no updates.</p></section>';
        }

        $rows = '';

        foreach ($projects as $p) {
            $vuln = isset($run['vulnerable'][$p])
                ? HtmlReport::badge('VULNERABLE') . ' ' . Digest::plural($run['vulnerable'][$p], 'advisory')
                : HtmlReport::badge('CLEAN');
            $upd = isset($run['updates'][$p])
                ? HtmlReport::badge('UPDATES AVAILABLE') . ' ' . Digest::plural($run['updates'][$p], 'package')
                    . (isset($run['kinds'][$p]) ? '<div class="detail">' . HtmlReport::e(Digest::kinds($run['kinds'][$p])) . '</div>' : '')
                : '';
            $notes = (in_array($p, $run['blocked'], true) ? HtmlReport::badge('BLOCKED') . ' ' : '')
                . (in_array($p, $run['unchecked'], true) ? HtmlReport::badge('ERROR') . ' not checked' : '')
                . (isset($support[$p]) ? '<div>' . implode('</div><div>', $support[$p]) . '</div>' : '');

            $rows .= '<tr><th scope="row">' . HtmlReport::e($p) . '</th><td>' . $vuln . '</td><td>' . $upd
                . '</td><td>' . $notes . '</td></tr>';
        }

        return '<section><h2>' . $title . '</h2><div class="scroll"><table class="grid"><thead><tr>'
            . '<th scope="col">Project</th><th scope="col">Vulnerabilities</th><th scope="col">Updates</th>'
            . '<th scope="col">Notes</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    }

    /** The "This period" lines of the digest */
    private function period(): string
    {
        $lines = $this->digest->lines();
        $headings = 0;
        $items = '';
        $title = '';

        foreach ($lines as [$color, $text]) {
            if ($color === '#') {
                $headings++;
                $title = $text;
                continue;
            }
            if ($headings < 2) {
                continue;
            }
            $tone = self::TONES[$color] ?? 'muted';
            // "✗ Newly vulnerable: shop (3)" → badge-like label, then the names
            [$label, $rest] = array_pad(explode(': ', mb_substr($text, 2), 2), 2, '');
            $items .= '<li><span class="badge ' . $tone . '"><span aria-hidden="true">' . HtmlReport::e(mb_substr($text, 0, 1))
                . '</span> ' . HtmlReport::e($label) . '</span> ' . HtmlReport::e($rest) . '</li>';
        }

        if ($items === '') {
            return '';
        }

        return '<section><h2>' . HtmlReport::e($title) . '</h2><ul class="digest">' . $items . '</ul></section>';
    }

    private function perDay(): string
    {
        $d = $this->digest;

        if ($d->latest === null) {
            return '';
        }

        $labels = array_map(static fn (string $day): string => date('D d.m', (int) strtotime($day)), array_keys($d->daily));
        $col = static fn (string $key): array => array_values(array_map(static fn (array $x): int => $x[$key], $d->daily));

        $charts = '<div class="charts">'
            . HtmlReport::barChart('Vulnerable projects (most in one run)', $col('vulnerable'), $labels, 'critical')
            . HtmlReport::barChart('Projects with updates (most in one run)', $col('updates'), $labels, 'warning')
            . HtmlReport::barChart('Audit runs', $col('runs'), $labels, 'neutral')
            . '</div>';

        $rows = '';
        foreach ($d->daily as $day => $x) {
            $none = $x['runs'] === 0;
            $rows .= '<tr><td>' . HtmlReport::e(date('D d.m.Y', (int) strtotime($day))) . '</td>'
                . '<td class="num">' . ($none ? HtmlReport::badge('NONE') : $x['runs']) . '</td>'
                . '<td class="num">' . ($none ? '–' : $x['vulnerable']) . '</td>'
                . '<td class="num">' . ($none ? '–' : $x['updates']) . '</td></tr>';
        }

        return '<section><h2>Per day</h2>'
            . '<p class="hint">Vulnerable and updates: the most projects in one run that day.</p>'
            . $charts
            . '<details><summary>Days as a table</summary><div class="scroll"><table><thead><tr>'
            . '<th scope="col">Day</th><th scope="col" class="num">Runs</th><th scope="col" class="num">Vulnerable</th>'
            . '<th scope="col" class="num">Updates</th></tr></thead><tbody>' . $rows . '</tbody></table></div></details></section>';
    }
}
