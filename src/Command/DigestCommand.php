<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Text;
use ComposerAudit\Config\Config;
use ComposerAudit\Notify\Notifier;
use ComposerAudit\Notify\WebhookMessage;
use ComposerAudit\Report\Digest;
use ComposerAudit\Report\DigestHtml;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\RunLog;

/**
 * digest: a summary of the audit runs of the last 7 days (--days N), read
 * from audit.log; nothing is scanned.
 *
 *   digest                      print it
 *   digest --report FILE.html   also save it as a page
 *   digest --notify             also send it: e-mail (the page attached) and webhook
 *
 * Unlike audit --notify, a digest is sent every time, also when everything
 * is clean: it is the weekly sign that the scheduled scans still run.
 * Started weekly by composer-audit-digest@USER.timer.
 *
 * Exit code: 1 = vulnerabilities in the latest run, or no run in the period; 0 = otherwise.
 */
final class DigestCommand implements Command
{
    public const DEFAULT_DAYS = 7;

    public function __construct(
        private RunLog $log,
        private string $version,
        private ?Notifier $notifier = null,
        private ?string $reportFile = null,
    ) {
    }

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $days = (int) ($args->value('days') ?? self::DEFAULT_DAYS);
        $digest = Digest::fromLog($this->log, $days);
        $host = gethostname() ?: 'localhost';

        $this->print($out, $digest);

        $html = null;

        if ($this->reportFile !== null) {
            $html = (new DigestHtml($digest, $this->version))->render($host);
            @file_put_contents($this->reportFile, $html) !== false
                ? $out->colored('green', "✓ Report saved: {$this->reportFile}")
                : $out->error("Could not write report: {$this->reportFile}");
        }

        if ($this->notifier !== null) {
            $html ??= (new DigestHtml($digest, $this->version))->render($host);
            $title = $digest->name() . ': ' . $digest->headline();
            $this->notifier->send("[Composer Audit] {$title} – {$host}", $digest->text($host)
                . "\nThe attached page has the same digest with charts (open it in a browser).\n",
                WebhookMessage::fromDigest($digest, "Composer Audit {$title}"),
                [['name' => 'composer-audit-digest-' . date('Y-m-d', $digest->now) . '.html', 'type' => 'text/html', 'content' => $html]]);
        }

        return $digest->alert() ? 1 : 0;
    }

    private function print(Output $out, Digest $d): void
    {
        $f = new Frame($out);
        $f->header(strtoupper($d->name()), $d->period() . ' · ' . Digest::plural(count($d->runs), 'run'));

        $firstHeading = true;

        foreach ($d->lines() as [$color, $text]) {
            if ($color === '#') {
                if (!$firstHeading) {
                    $f->thin();
                }
                $firstHeading = false;
                $f->line($text, 'white');
                continue;
            }
            // Hanging indent; "name (5, 1 major)" is kept on one line by a
            // placeholder (private-use char, not whitespace) in its spaces
            $text = (string) preg_replace_callback('/ \([^)]*\)/', static fn (array $m): string
                => str_replace(' ', "\u{E000}", $m[0]), $text);
            foreach (Text::wrap($text, Frame::WIDTH - 2) as $i => $line) {
                $f->line(($i > 0 ? '  ' : '') . str_replace("\u{E000}", ' ', $line), $color);
            }
        }

        if ($d->latest !== null) {
            $f->thin();
            $f->row([['gray', 14, 'DAY'], ['gray', 8, 'RUNS'], ['gray', 14, 'VULNERABLE'], ['gray', 33, 'UPDATES']]);

            foreach ($d->daily as $day => $x) {
                $none = $x['runs'] === 0;
                $f->row([
                    ['light', 14, date('D d.m', (int) strtotime($day))],
                    [$none ? 'yellow' : 'light', 8, $none ? '-' : (string) $x['runs']],
                    [$none ? 'gray' : ($x['vulnerable'] > 0 ? 'red' : 'green'), 14, $none ? '-' : (string) $x['vulnerable']],
                    [$none ? 'gray' : ($x['updates'] > 0 ? 'yellow' : 'green'), 33, $none ? '-' : (string) $x['updates']],
                ]);
            }
        }

        $f->middle();
        $f->line('Last run: composer-audit status · Runs: composer-audit status --history', 'gray');
        $f->bottom();
    }
}
