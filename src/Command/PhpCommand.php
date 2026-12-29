<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Audit\PlatformCheck;
use ComposerAudit\Laravel\SupportCalendar;
use ComposerAudit\Laravel\SupportStatus;
use ComposerAudit\Php\PhpVersion;
use ComposerAudit\Process\Process;
use ComposerAudit\Project\ComposerMeta;
use ComposerAudit\Project\Project;
use ComposerAudit\Runner\Task;
use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;

/**
 * php (formerly: --php-version)
 *
 * The PHP constraint in composer.json, the PHP in use, and platform
 * compatibility (PHP + extensions) via `composer check-platform-reqs`.
 * For Laravel projects it also checks whether the PHP in use is within
 * the official PHP range of that Laravel version.
 *
 * Exit code: 1 = incompatible project found, 2 = some projects could not be checked, 0 = compatible.
 */
final class PhpCommand extends ScanCommand
{
    private string $installedPhp = '';
    private string $phpPath = '';
    private ?SupportCalendar $calendar = null;

    private int $ok = 0;
    private int $bad = 0;
    private int $fail = 0;
    private int $range = 0;

    /** @var list<array{0: string, 1: string}> [color|'THIN', text] */
    private array $details = [];

    protected function title(): string
    {
        return 'PHP VERSION & PLATFORM CHECK';
    }

    protected function mode(): string
    {
        return 'PHP requirements and platform compatibility';
    }

    protected function tileSize(): array
    {
        return [24, 1];   // --square is not available for this command
    }

    protected function prepare(): void
    {
        $this->phpPath = Process::which('php') ?? '';
        $this->installedPhp = $this->phpVersion($this->phpPath);
    }

    protected function beforeTable(): void
    {
        $this->frame->line(
            'Installed PHP: ' . ($this->installedPhp !== '' ? $this->installedPhp : 'not found') . "  ({$this->phpPath})",
            'white',
        );

        if ($this->installedPhp !== '') {
            $calendar = SupportCalendar::loadPhp($this->config);
            $status = $calendar->status($this->installedPhp);
            $this->frame->line('PHP support:   ' . match ($status->state) {
                SupportStatus::EOL      => 'security fixes ended' . ($status->until !== null ? ' ' . SupportCalendar::date($status->until) : '') . ': upgrade PHP',
                SupportStatus::SECURITY => 'security fixes only, until ' . SupportCalendar::date((string) $status->until),
                SupportStatus::OK       => 'active, security fixes until ' . SupportCalendar::date((string) $status->until),
                default                 => 'not in the PHP calendar (' . $calendar->describe() . ')',
            }, $status->color);
        }

        $this->frame->thin();
    }

    protected function tableHeader(): array
    {
        return [
            ['gray', 22, 'PROJECT'],
            ['gray', 14, 'PHP CONSTRAINT'],
            ['gray', 9, 'LARAVEL'],
            ['gray', 24, 'PLATFORM COMPATIBILITY'],
        ];
    }

    protected function tasksFor(int $index, Project $p): array
    {
        $hasLock = is_file("{$p->dir}/composer.lock");

        if (!$hasLock && !is_dir("{$p->dir}/vendor")) {
            return [];
        }

        $args = ['check-platform-reqs', '--format=json', '--no-interaction', '--no-ansi'];

        if ($hasLock) {
            $args[] = '--lock';
        }

        return [new Task($index, 'platform', Composer::command($p, $this->out, ...$args), $p->dir)];
    }

    protected function renderProject(int $i): void
    {
        $p = $this->projects[$i];
        $meta = ComposerMeta::read($p->dir);
        $headerDone = false;

        $detail = function (string $color, string $text) use ($p, &$headerDone): void {
            if (!$headerDone) {
                if ($this->details !== []) {
                    $this->details[] = ['THIN', ''];
                }
                $this->details[] = ['white', $p->shownName()];
                $headerDone = true;
            }
            $this->details[] = [$color, $text];
        };

        // PHP used by the project
        $projectPhp = $this->installedPhp;
        $ownBinary = $p->phpBinary !== null && is_executable($p->phpBinary);

        if ($ownBinary) {
            $projectPhp = $this->phpVersion((string) $p->phpBinary);
            $detail('gray', "  This project was checked with PHP {$projectPhp} ({$p->phpBinary}, project_php)");
        }

        // ---------------- Laravel column ----------------

        [$lText, $lColor] = ['-', 'gray'];

        if ($meta->laravelVersion !== '') {

            $lText = implode('.', array_slice(explode('.', $meta->laravelVersion), 0, 2));
            $lColor = 'green';
            $major = $meta->laravelMajor();
            $this->calendar ??= SupportCalendar::load($this->config);
            $support = $this->calendar->status($major);

            if ($support->phpMin !== null && $support->phpMax !== null) {

                $used = self::phpNum($projectPhp);

                if ($used < self::phpNum($support->phpMin) || $used > self::phpNum($support->phpMax)) {
                    $lColor = 'yellow';
                    $this->range++;
                    $detail('yellow', "  ! Laravel {$major} officially supports PHP {$support->phpMin}-{$support->phpMax}; PHP in use is {$projectPhp}");
                    $this->report->add($p->name, 'php', 'LARAVEL PHP OUT OF RANGE', 'laravel/framework',
                        "Laravel {$meta->laravelVersion}, supported PHP {$support->phpMin}-{$support->phpMax}, in use {$projectPhp}");
                }

            } elseif ($support->state === SupportStatus::EOL) {
                $lColor = 'red';
            }

        } elseif ($meta->laravelConstraint !== '') {
            [$lText, $lColor] = ['? no lock', 'yellow'];
        }

        // ---------------- platform compatibility ----------------

        $r = $this->result($i, 'platform');

        if ($r === null) {

            [$pColor, $pText] = ['gray', '- no lock/vendor'];
            $this->report->add($p->name, 'php', 'SKIPPED', '',
                'no composer.lock or vendor; php constraint: ' . ($meta->phpConstraint !== '' ? $meta->phpConstraint : '-'));

        } elseif (self::timedOut($r)) {

            [$pColor, $pText] = ['yellow', '! Timeout'];
            $this->fail++;
            $this->report->add($p->name, 'php', 'TIMEOUT');

        } elseif (($check = PlatformCheck::parse($r->stdout)) === null) {

            [$pColor, $pText] = ['yellow', '! Error (see below)'];
            $this->fail++;
            $error = ErrorSummary::of($r->stderr . "\n" . $r->stdout);
            $this->errors[] = [$p->name, $error];
            $this->report->add($p->name, 'php', 'ERROR', '', $error);

        } elseif ($check->failures === []) {

            [$pColor, $pText] = ['green', '✓ Compatible'];
            $this->ok++;
            $this->report->add($p->name, 'php', 'COMPATIBLE', '',
                'php constraint: ' . ($meta->phpConstraint !== '' ? $meta->phpConstraint : '-') . ", in use: {$projectPhp}");

        } else {

            $this->bad++;
            $phpReq = $check->phpRequirement();
            $pColor = 'red';
            $pText = $phpReq !== null ? "✗ PHP {$phpReq} required" : '✗ ' . count($check->failures) . ' requirements missing';

            if ($phpReq !== null && !$ownBinary) {
                $detail('gray', "  Tip: add '{$p->name} = 8.x' under [project_php] in the config file to run composer with that PHP.");
            }

            foreach ($check->failures as $f) {
                $installed = $f['version'] !== '' ? $f['version'] : 'none';
                $wanted = $f['source'] !== '' ? " ← {$f['source']} {$f['constraint']}" : '';
                $detail('red', "  ✗ {$f['name']} ({$f['status']}, installed: {$installed}){$wanted}");
                $this->report->add($p->name, 'php', 'INCOMPATIBLE', $f['name'],
                    "status: {$f['status']}, installed: {$installed}"
                    . ($f['source'] !== '' ? ", required by: {$f['source']} {$f['constraint']}" : ''));
            }
        }

        if ($meta->platformPhp !== '') {
            $detail('gray', "  config.platform.php = {$meta->platformPhp} (composer assumes this version)");
        }

        // ---------------- row ----------------

        $constraint = ($meta->phpConstraint !== '' ? $meta->phpConstraint : '-')
            . ($meta->platformPhp !== '' ? '*' : '')
            . ($ownBinary ? ' →' . implode('.', array_slice(explode('.', $projectPhp), 0, 2)) : '');

        $this->frame->row([
            ['white', 22, $p->shownName()],
            ['light', 14, $constraint],
            [$lColor, 9, $lText],
            [$pColor, 24, $pText],
        ]);
    }

    protected function finish(): int
    {
        $f = $this->frame;
        $total = count($this->projects);

        $this->summary('green', 'Compatible', $this->ok, $total);
        $this->summary('red', 'Incompatible', $this->bad, $total);
        if ($this->fail > 0) {
            $this->summary('yellow', 'Unchecked', $this->fail, $total);
        }
        $this->summary('yellow', 'Laravel-PHP mismatch', $this->range, $total);

        $f->thin();
        $f->line('PHP CONSTRAINT: composer.json require.php  (* = config.platform.php set)', 'gray');
        $f->line('→8.4: this project runs on that PHP version via project_php', 'gray');
        $f->line('LARAVEL yellow: PHP in use is outside the official Laravel PHP range', 'gray');
        $f->line('PLATFORM COMPATIBILITY: composer check-platform-reqs (PHP + extensions)', 'gray');

        $this->report->alert($this->bad, "PHP/platform incompatibility in {$this->bad} projects");

        $this->closeSummary();

        if ($this->details !== []) {
            $f->header('DETAILS');
            foreach ($this->details as [$color, $text]) {
                $color === 'THIN' ? $f->thin() : $f->line($text, $color);
            }
            $f->bottom();
        }

        $this->printErrors();
        $this->out->line();

        if ($this->bad > 0) {
            return 1;
        }

        return $this->fail > 0 ? 2 : 0;
    }

    private function phpVersion(string $binary): string
    {
        return PhpVersion::of($binary);
    }

    /** "8.3.38" → 803 */
    private static function phpNum(string $version): int
    {
        return preg_match('/^(\d+)\.(\d+)/', $version, $m) ? (int) $m[1] * 100 + (int) $m[2] : 0;
    }
}
