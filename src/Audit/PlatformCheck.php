<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/** Result of `composer check-platform-reqs --format=json`. */
final class PlatformCheck
{
    /**
     * @param list<array{name: string, version: string, status: string, source: string, constraint: string}> $failures
     * @param string $php PHP version as seen by composer
     */
    public function __construct(
        public readonly array $failures,
        public readonly string $php,
    ) {
    }

    /** Null if unparseable. */
    public static function parse(string $json): ?self
    {
        $data = Json::decode($json);

        if ($data === null) {
            return null;
        }

        $failures = [];
        $php = '';

        foreach ($data as $r) {

            if (!is_array($r)) {
                continue;
            }

            if (($r['name'] ?? '') === 'php') {
                $php = Json::text($r['version'] ?? '');
            }

            if (($r['status'] ?? 'success') === 'success') {
                continue;
            }

            $fr = is_array($r['failed_requirement'] ?? null) ? $r['failed_requirement'] : [];

            $failures[] = [
                'name'       => Json::text($r['name'] ?? '?'),
                'version'    => Json::text($r['version'] ?? ''),
                'status'     => Json::text($r['status'] ?? ''),
                'source'     => Json::text($fr['source'] ?? ''),
                'constraint' => Json::text($fr['constraint'] ?? ''),
            ];
        }

        return new self($failures, $php);
    }

    /** Required constraint if the PHP version is incompatible; otherwise null. */
    public function phpRequirement(): ?string
    {
        foreach ($this->failures as $f) {
            if ($f['name'] === 'php') {
                return $f['constraint'];
            }
        }

        return null;
    }
}
