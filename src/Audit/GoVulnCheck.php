<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

use ComposerAudit\Cli\Text;

/**
 * Result of `govulncheck -json ./...`: a stream of JSON objects
 * (config, progress, osv, finding), one after the other.
 *
 * Like govulncheck's own report, a vulnerability counts when the code calls
 * an affected function (a finding whose trace starts at a function). Those
 * only imported (module or package level) are listed in the report but not
 * counted. The Go database gives no severity: the advisories count whatever
 * min_severity is.
 */
final class GoVulnCheck
{
    /**
     * @param list<Advisory> $advisories called vulnerabilities
     * @param list<string> $imported IDs of vulnerabilities in imported code that is not called
     */
    public function __construct(
        public readonly array $advisories,
        public readonly array $imported,
    ) {
    }

    /** Null if the output is not govulncheck JSON (no config message). */
    public static function parse(string $output): ?self
    {
        $osv = [];
        $findings = [];
        $config = false;

        foreach (self::objects($output) as $message) {
            if (isset($message['config'])) {
                $config = true;
            } elseif (is_array($message['osv'] ?? null)) {
                $id = Json::text($message['osv']['id'] ?? '');
                if ($id !== '') {
                    $osv[$id] = $message['osv'];
                }
            } elseif (is_array($message['finding'] ?? null)) {
                $findings[] = $message['finding'];
            }
        }

        if (!$config) {
            return null;
        }

        /** @var array<string, array{module: string, version: string, fixed: string, functions: list<string>}> $called */
        $called = [];
        $imported = [];

        foreach ($findings as $f) {

            $id = Json::text($f['osv'] ?? '');
            $trace = is_array($f['trace'] ?? null) ? array_values($f['trace']) : [];
            $top = is_array($trace[0] ?? null) ? $trace[0] : [];

            if ($id === '') {
                continue;
            }

            if (($top['function'] ?? '') === '') {
                $imported[$id] = true;
                continue;
            }

            $called[$id] ??= [
                'module'    => Json::text($top['module'] ?? ''),
                'version'   => Json::text($top['version'] ?? ''),
                'fixed'     => Json::text($f['fixed_version'] ?? ''),
                'functions' => [],
            ];

            $function = trim(Json::text($top['receiver'] ?? '') . '.' . Json::text($top['function']), '.');
            $package = Json::text($top['package'] ?? '');
            $name = ($package !== '' ? basename($package) . '.' : '') . $function;

            if (!in_array($name, $called[$id]['functions'], true)) {
                $called[$id]['functions'][] = $name;
            }
        }

        $advisories = [];

        foreach ($called as $id => $c) {
            $entry = $osv[$id] ?? [];
            $aliases = array_values(array_filter(array_map('strval', (array) ($entry['aliases'] ?? []))));
            $cve = array_values(array_filter($aliases, static fn (string $a) => str_starts_with($a, 'CVE-')));
            $summary = Json::text($entry['summary'] ?? '') ?: Json::text($entry['details'] ?? '') ?: 'no description';

            if (Text::width($summary) > 100) {
                $summary = rtrim(Text::cut($summary, 97)) . '...';
            }

            $affected = $c['version'] !== '' ? $c['version'] : '';
            if ($c['fixed'] !== '') {
                $affected .= ($affected !== '' ? ' ' : '') . "(fixed in {$c['fixed']})";
            }
            if ($c['functions'] !== []) {
                $affected .= ($affected !== '' ? ', ' : '') . 'called: ' . implode(', ', array_slice($c['functions'], 0, 3));
            }

            $advisories[] = new Advisory(
                'go',
                $c['module'] !== '' ? $c['module'] : 'stdlib',
                $id,
                '',
                ($cve !== [] ? $cve[0] . ': ' : '') . $summary,
                $affected,
                Json::text($entry['database_specific']['url'] ?? '') ?: 'https://pkg.go.dev/vuln/' . rawurlencode($id),
            );
        }

        $imported = array_values(array_diff(array_keys($imported), array_keys($called)));

        return new self($advisories, $imported);
    }

    /**
     * Splits concatenated JSON values ({...}{...} or one per line).
     *
     * @return list<array<mixed>>
     */
    public static function objects(string $output): array
    {
        $objects = [];
        $depth = 0;
        $start = -1;
        $inString = false;
        $escape = false;
        $length = strlen($output);

        for ($i = 0; $i < $length; $i++) {
            $c = $output[$i];

            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($c === '\\') {
                    $escape = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($c === '"') {
                $inString = $depth > 0;
            } elseif ($c === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($c === '}' && $depth > 0) {
                $depth--;
                if ($depth === 0) {
                    $value = json_decode(substr($output, $start, $i - $start + 1), true);
                    if (is_array($value)) {
                        $objects[] = $value;
                    }
                }
            }
        }

        return $objects;
    }
}
