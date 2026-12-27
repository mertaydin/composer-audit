<?php

declare(strict_types=1);

namespace ComposerAudit\Report;

/** Writes the report as .md / .csv / .json / .html (format taken from the file extension). */
final class ReportWriter
{
    public const FORMATS = ['md' => 'md', 'markdown' => 'md', 'csv' => 'csv', 'json' => 'json', 'html' => 'html', 'htm' => 'html'];

    /** @param RunLog|null $log history for the HTML report */
    public function __construct(private string $baseDir, private ?RunLog $log = null, private string $version = '')
    {
    }

    /**
     * Resolves the --report value: {date} → today, ~/ → home directory (systemd
     * does not expand it), relative path → absolute.
     *
     * @return array{0: string, 1: string} [file, format]
     * @throws \InvalidArgumentException
     */
    public static function resolve(string $file): array
    {
        $file = str_replace('{date}', date('Y-m-d'), $file);

        if (str_starts_with($file, '~/')) {
            $file = (getenv('HOME') ?: '/root') . substr($file, 1);
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if (!isset(self::FORMATS[$ext])) {
            throw new \InvalidArgumentException("Report file extension must be .md, .csv, .json or .html: {$file}");
        }

        if (!str_starts_with($file, '/')) {
            $file = getcwd() . '/' . $file;
        }

        if (!is_dir(dirname($file))) {
            throw new \InvalidArgumentException('Report directory does not exist: ' . dirname($file));
        }

        return [$file, self::FORMATS[$ext]];
    }

    public function write(Report $report, string $file, string $format): bool
    {
        $content = match ($format) {
            'md'   => $this->markdown($report),
            'csv'  => $this->csv($report),
            'json' => $this->json($report),
            'html' => $this->html($report),
        };

        return @file_put_contents($file, $content) !== false;
    }

    public function markdown(Report $r): string
    {
        $cell = static fn (string $s): string => str_replace('|', '\|', $s);

        $md = "# Composer Audit Report\n\n"
            . '- **Date:** ' . date('Y-m-d H:i', (int) $r->startedAt) . "\n"
            . "- **Mode:** {$r->mode}\n"
            . "- **Base directory:** {$this->baseDir}\n"
            . "- **Filter:** {$r->filter}\n"
            . '- **Host:** ' . gethostname() . "\n"
            . "- **Projects:** {$r->projectCount}\n"
            . '- **Duration:** ' . $r->duration() . "\n\n";

        if ($r->summaryRows() !== []) {
            $md .= "## Summary\n\n| Item | Value |\n|---|---|\n";
            foreach ($r->summaryRows() as [$label, $value]) {
                $md .= '| ' . $cell($label) . ' | ' . $cell($value) . " |\n";
            }
            $md .= "\n";
        }

        $md .= "## Results\n\n| Project | Check | Status | Package | Detail |\n|---|---|---|---|---|\n";

        foreach ($r->rows() as $row) {
            $md .= '| ' . implode(' | ', array_map($cell, array_values($row))) . " |\n";
        }

        return $md;
    }

    /**
     * --notify-new: what changed since the previous run (top of the email).
     *
     * @param array{new: list<array{0: string, 1: string}>, resolved: list<array{0: string, 1: string}>, known: int} $diff
     */
    public function changes(array $diff): string
    {
        $md = "# Changes since the previous run\n\n";

        $list = static function (string $title, array $items) use (&$md): void {
            if ($items === []) {
                return;
            }
            $md .= "## {$title}\n\n";
            foreach ($items as [$project, $label]) {
                $md .= "- **{$project}**: {$label}\n";
            }
            $md .= "\n";
        };

        $list('New vulnerabilities (' . count($diff['new']) . ')', $diff['new']);
        $list('Resolved (' . count($diff['resolved']) . ')', $diff['resolved']);

        if ($diff['new'] === [] && $diff['resolved'] === []) {
            $md .= "No changes.\n\n";
        }

        $md .= "Still open from earlier runs: {$diff['known']}\n";

        return $md;
    }

    private function csv(Report $r): string
    {
        $cell = static fn (string $s): string => '"' . str_replace('"', '""', $s) . '"';

        $csv = "project,check,status,package,detail\n";

        foreach ($r->rows() as $row) {
            $csv .= implode(',', array_map($cell, array_values($row))) . "\n";
        }

        return $csv;
    }

    public function html(Report $r): string
    {
        $history = $this->log !== null ? $this->log->last(HtmlReport::HISTORY) : [];

        return (new HtmlReport($this->baseDir, $history, $this->version))->render($r);
    }

    private function json(Report $r): string
    {
        $summary = [];

        foreach ($r->summaryRows() as [$label, $value]) {
            $summary[$label] = $value;
        }

        $data = [
            'date'          => date('c', (int) $r->startedAt),
            'mode'          => $r->mode,
            'base_dir'      => $this->baseDir,
            'filter'        => $r->filter,
            'host'          => gethostname(),
            'project_count' => (string) $r->projectCount,
            'summary'       => (object) $summary,
            'results'       => $r->rows(),
        ];

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
