<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** Result of `composer audit --format=json`. */
final class ComposerAudit
{
    /**
     * @param list<Advisory> $advisories
     * @param array<string, string> $abandoned package => suggested replacement (may be empty)
     */
    public function __construct(
        public readonly array $advisories,
        public readonly int $packageCount,
        public readonly array $abandoned,
    ) {
    }

    /**
     * Null if unparseable (composer failed).
     *
     * A project without any installed packages is not an error: composer then
     * prints "No packages - skipping audit." to stderr (not JSON) and exits 0.
     */
    public static function parse(string $json, int $exitCode = 0, string $stderr = ''): ?self
    {
        if ($exitCode === 0 && trim($json) === '' && str_contains($stderr, 'No packages - skipping audit')) {
            return new self([], 0, []);
        }

        $data = Json::decode($json);

        if ($data === null) {
            return null;
        }

        $advisories = [];
        $packages = 0;

        foreach ((array) ($data['advisories'] ?? []) as $package => $list) {

            if (!is_array($list) || $list === []) {
                continue;
            }

            $packages++;

            foreach ($list as $a) {

                if (!is_array($a)) {
                    continue;
                }

                // ID: CVE > GHSA > composer advisory ID
                $id = Json::text($a['cve'] ?? '');

                if ($id === '') {
                    foreach ((array) ($a['sources'] ?? []) as $s) {
                        $remote = is_array($s) ? Json::text($s['remoteId'] ?? '') : '';
                        if (str_starts_with($remote, 'GHSA')) {
                            $id = $remote;
                            break;
                        }
                    }
                }

                if ($id === '') {
                    $id = Json::text($a['advisoryId'] ?? '') ?: '-';
                }

                $advisories[] = new Advisory(
                    'composer',
                    Json::text($a['packageName'] ?? $package),
                    $id,
                    Json::text($a['severity'] ?? ''),
                    Json::text($a['title'] ?? ''),
                    Json::text($a['affectedVersions'] ?? ''),
                    Json::text($a['link'] ?? ''),
                );
            }
        }

        $abandoned = [];

        foreach ((is_array($data['abandoned'] ?? null) ? $data['abandoned'] : []) as $package => $replacement) {
            $abandoned[(string) $package] = Json::text($replacement ?: '');
        }

        return new self($advisories, $packages, $abandoned);
    }
}
