<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\ScanHeader;
use ComposerAudit\Cli\Text;
use ComposerAudit\Config\Config;
use ComposerAudit\Report\Report;
use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Laravel\SupportStatus;
use ComposerAudit\Project\ComposerMeta;
use ComposerAudit\Project\ProjectFinder;

/**
 * laravel (formerly: --laravel-version)
 *
 * Lists the Laravel version from composer.lock and its official support status.
 * Runs no commands and changes nothing.
 *
 * Exit code: 1 = an end-of-life Laravel was found, 0 = none.
 */
final class LaravelCommand implements Command
{
    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        $list = (new ProjectFinder($config))->find($args->only(), $args->has('favorites'));

        foreach ($list->notFound as $name) {
            $out->error("Project not found (no composer.json or no directory): {$name}");
        }

        if ($list->count() === 0) {
            $out->error("No project with a composer.json in {$config->baseDir()} matches the selected criteria.");
            return 2;
        }

        $f = new Frame($out);
        $total = $list->count();
        $calendar = SupportCalendar::load($config);

        $report->mode = 'Laravel versions and support status';
        $report->filter = ScanHeader::filter($args);
        $report->projectCount = $total;

        // Summary row goes to both the screen and the report
        $summary = static function (string $color, string $label, int $value) use ($f, $report, $total): void {
            $f->summary($color, $label, $value, $total);
            $report->summary($label, $value, $total);
        };

        if ($out->isTty()) {
            $out->write("\033[H\033[2J");
        }

        ScanHeader::render($f, 'LARAVEL VERSION & SUPPORT', 'Laravel versions and support status', $config, $list, $args, null);

        $f->middle();
        $f->row([['gray', 23, 'PROJECT'], ['gray', 10, 'VERSION'], ['gray', 10, 'CONSTRAINT'], ['gray', 26, 'SUPPORT STATUS']]);
        $f->thin();

        /** @var array<string, int> major version ('?' = unknown) => project count */
        $majors = [];
        $counts = [SupportStatus::OK => 0, SupportStatus::SECURITY => 0, SupportStatus::EOL => 0, SupportStatus::UNKNOWN => 0];
        $other = 0;

        foreach ($list->projects as $p) {

            $meta = ComposerMeta::read($p->dir);
            $status = null;

            if ($meta->laravelVersion !== '') {

                $color = 'green';
                $versionText = $meta->laravelVersion;
                $major = $meta->laravelMajor();
                $key = $major === null ? '?' : (string) $major;
                $majors[$key] = ($majors[$key] ?? 0) + 1;
                $status = $calendar->status($major);

            } elseif ($meta->laravelConstraint !== '') {

                $color = 'yellow';
                $versionText = '? (no lock)';
                $majors['?'] = ($majors['?'] ?? 0) + 1;
                $status = $calendar->status(null);

            } else {

                $color = 'gray';
                $versionText = 'Not Laravel';
                $other++;
            }

            if ($status !== null) {
                $counts[$status->state]++;

                if ($status->state === SupportStatus::EOL) {
                    $color = 'red';
                } elseif ($status->state === SupportStatus::SECURITY) {
                    $color = 'yellow';
                }
            }

            $constraint = $meta->laravelConstraint !== '' ? $meta->laravelConstraint : '-';

            if ($status !== null) {
                $report->add($p->name, 'laravel', $status->state, 'laravel/framework',
                    'version: ' . ($meta->laravelVersion !== '' ? $meta->laravelVersion : '?')
                    . ", constraint: {$constraint}, support: {$status->text}");
            } else {
                $report->add($p->name, 'laravel', 'NOT LARAVEL');
            }

            $f->row([
                ['white', 23, $p->shownName()],
                [$color, 10, $versionText],
                ['gray', 10, $meta->laravelConstraint !== '' ? $meta->laravelConstraint : '-'],
                [$status?->color ?? 'gray', 26, $status?->text ?? '-'],
            ]);
        }

        // ---------------- summary ----------------

        $f->middle();

        // Newest version first, unknown last
        uksort($majors, static fn ($a, $b) => ($b === '?' ? -1 : (int) $b) <=> ($a === '?' ? -1 : (int) $a));

        foreach ($majors as $major => $n) {
            if ($major === '?') {
                $summary('yellow', 'Unknown version', $n);
            } else {
                $summary('green', "Laravel {$major}.x", $n);
            }
        }

        $summary('gray', 'Not Laravel', $other);

        $f->thin();
        $summary('green', 'Actively supported', $counts[SupportStatus::OK]);
        $summary('yellow', 'Security fixes only', $counts[SupportStatus::SECURITY]);
        $summary('red', 'End of life', $counts[SupportStatus::EOL]);
        if ($counts[SupportStatus::UNKNOWN] > 0) {
            $summary('yellow', 'Support unknown', $counts[SupportStatus::UNKNOWN]);
        }

        $f->thin();
        $f->line('Support schedule (' . $calendar->describe() . ')', 'gray');

        if ($calendar->warning !== null) {
            $f->line('  ! ' . $calendar->warning, 'yellow');
        }

        foreach ($calendar->latest(5) as $major => [$phpMin, $phpMax, $bugfix, $security]) {
            $php = $phpMin !== null ? "PHP {$phpMin}-{$phpMax}" : 'PHP ?';
            $f->line(
                '  Laravel ' . Text::pad((string) $major, 3)
                . ' ' . Text::pad($php, 12)
                . '  bugs: ' . SupportCalendar::date($bugfix)
                . '   security: ' . SupportCalendar::date($security),
                'gray',
            );
        }

        $f->bottom();
        $out->line();

        $report->alert($counts[SupportStatus::EOL], "Laravel has reached end of life in {$counts[SupportStatus::EOL]} projects");

        return $counts[SupportStatus::EOL] > 0 ? 1 : 0;
    }
}
