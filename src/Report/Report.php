<?php

declare(strict_types=1);

namespace ComposerAudit\Report;

/**
 * Results of one run: the --report file and the email are built from these.
 * Commands add rows and summary entries; Application writes/sends them when the command finishes.
 */
final class Report
{
    /** @var list<array{project: string, check: string, status: string, package: string, detail: string}> */
    private array $rows = [];

    /** @var list<array{0: string, 1: string}> [label, "value/total"] */
    private array $summary = [];

    public string $mode = '';
    public string $filter = '';
    public int $projectCount = 0;

    /** Number of issues that need attention, and a short description for the email subject */
    public int $alertCount = 0;
    public string $alertText = '';

    /**
     * audit: counted vulnerabilities per scanned project, for --notify-new.
     * complete = every check of the project finished.
     *
     * @var array<string, array{complete: bool, found: array<string, string>}> project => [complete, key => label]
     */
    public array $vulnerabilities = [];

    /** Whether the command fills $vulnerabilities (only audit does) */
    public bool $tracksVulnerabilities = false;

    public readonly float $startedAt;

    public function __construct()
    {
        $this->startedAt = microtime(true);
    }

    public function add(string $project, string $check, string $status, string $package = '', string $detail = ''): void
    {
        $clean = static fn (string $s): string => trim((string) preg_replace('/\s+/u', ' ', $s));

        $this->rows[] = [
            'project' => $clean($project),
            'check'   => $clean($check),
            'status'  => $clean($status),
            'package' => $clean($package),
            'detail'  => $clean($detail),
        ];
    }

    public function summary(string $label, int|string $value, ?int $total = null): void
    {
        $this->summary[] = [$label, $total === null ? (string) $value : "{$value}/{$total}"];
    }

    public function alert(int $count, string $text): void
    {
        $this->alertCount = $count;
        $this->alertText = $text;
    }

    /** @return list<array{project: string, check: string, status: string, package: string, detail: string}> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return list<array{0: string, 1: string}> */
    public function summaryRows(): array
    {
        return $this->summary;
    }

    public function duration(): string
    {
        $s = (int) round(microtime(true) - $this->startedAt);

        return $s >= 60 ? intdiv($s, 60) . 'm ' . ($s % 60) . 's' : "{$s}s";
    }
}
