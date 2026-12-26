<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** Result of `npm audit --package-lock-only --json`. */
final class NpmAudit
{
    /**
     * @param list<Advisory> $advisories
     * @param string|null $error error returned by npm inside the JSON
     */
    public function __construct(
        public readonly array $advisories,
        public readonly int $total,
        public readonly int $critical,
        public readonly int $high,
        public readonly int $moderate,
        public readonly int $low,
        public readonly ?string $error = null,
    ) {
    }

    /** Null if unparseable. */
    public static function parse(string $json): ?self
    {
        $data = Json::decode($json);

        if ($data === null) {
            return null;
        }

        if (isset($data['error'])) {
            $e = $data['error'];
            $msg = is_array($e) ? ($e['summary'] ?? $e['code'] ?? 'npm error') : $e;
            return new self([], 0, 0, 0, 0, 0, Json::text($msg) ?: 'npm error');
        }

        $advisories = [];

        foreach ((array) ($data['vulnerabilities'] ?? []) as $name => $v) {

            if (!is_array($v)) {
                continue;
            }

            $direct = false;
            $seen = [];

            foreach ((array) ($v['via'] ?? []) as $via) {

                // String: the vulnerability comes from another package; array: the advisory itself
                if (!is_array($via)) {
                    continue;
                }

                $direct = true;
                $url = Json::text($via['url'] ?? '');
                $id = $url !== '' ? basename($url) : (Json::text($via['source'] ?? '') ?: '-');

                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;

                $advisories[] = new Advisory(
                    'npm',
                    (string) $name,
                    $id,
                    Json::text($via['severity'] ?? ($v['severity'] ?? '')),
                    Json::text($via['title'] ?? ''),
                    Json::text($via['range'] ?? ''),
                    $url,
                );
            }

            if (!$direct) {
                $deps = array_filter((array) ($v['via'] ?? []), 'is_string');

                $advisories[] = new Advisory(
                    'npm',
                    (string) $name,
                    '-',
                    Json::text($v['severity'] ?? ''),
                    'Via dependency: ' . implode(', ', $deps),
                    Json::text($v['range'] ?? ''),
                    '',
                    array_values(array_map('strval', $deps)),
                );
            }
        }

        $m = (array) ($data['metadata']['vulnerabilities'] ?? []);

        return new self(
            $advisories,
            (int) ($m['total'] ?? 0),
            (int) ($m['critical'] ?? 0),
            (int) ($m['high'] ?? 0),
            (int) ($m['moderate'] ?? 0),
            (int) ($m['low'] ?? 0),
        );
    }

    /** Highest severity level. */
    public function top(): string
    {
        return match (true) {
            $this->critical > 0 => 'critical',
            $this->high > 0     => 'high',
            $this->moderate > 0 => 'moderate',
            default             => 'low',
        };
    }
}
