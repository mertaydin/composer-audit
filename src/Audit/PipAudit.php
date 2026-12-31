<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

use ComposerAudit\Cli\Text;

/**
 * Result of `pip-audit -r requirements.txt --format json`.
 *
 *   {"dependencies": [{"name": "django", "version": "3.2.0",
 *                      "vulns": [{"id": "PYSEC-2021-98", "fix_versions": ["3.2.2"],
 *                                 "aliases": ["CVE-2021-31542"], "description": "..."}]},
 *                     {"name": "x", "skip_reason": "..."}],
 *    "fixes": []}
 *
 * pip-audit gives no severity: the advisories count whatever min_severity is.
 */
final class PipAudit
{
    private const NO_DESCRIPTION = 'no description';

    /**
     * @param list<Advisory> $advisories
     * @param list<string> $skipped "name: reason" for packages pip-audit could not check
     */
    public function __construct(
        public readonly array $advisories,
        public readonly int $dependencies,
        public readonly array $skipped,
    ) {
    }

    /** Null if the output is not pip-audit JSON. */
    public static function parse(string $json): ?self
    {
        $data = Json::decode($json);

        if ($data === null) {
            return null;
        }

        // pip-audit 1.x printed the list on its own
        $deps = array_is_list($data) ? $data : ($data['dependencies'] ?? null);

        if (!is_array($deps)) {
            return null;
        }

        $advisories = [];
        $skipped = [];

        foreach ($deps as $d) {

            if (!is_array($d)) {
                continue;
            }

            $name = Json::text($d['name'] ?? '');
            $version = Json::text($d['version'] ?? '');

            if (isset($d['skip_reason'])) {
                $skipped[] = $name . ': ' . Json::text($d['skip_reason']);
                continue;
            }

            $seen = [];

            foreach ((array) ($d['vulns'] ?? []) as $v) {

                if (!is_array($v)) {
                    continue;
                }

                $id = Json::text($v['id'] ?? '') ?: '-';

                $fix = array_values(array_filter(array_map('strval', (array) ($v['fix_versions'] ?? []))));
                $aliases = array_values(array_filter(array_map('strval', (array) ($v['aliases'] ?? []))));
                $title = self::title($v, $aliases);

                // pip-audit 2.10 lists an advisory once per source (PyPI, OSV), one of
                // them sometimes without a description: keep one, with a description
                if ($id !== '-' && isset($seen[$id])) {
                    if (str_ends_with($advisories[$seen[$id]]->title, self::NO_DESCRIPTION) && !str_ends_with($title, self::NO_DESCRIPTION)) {
                        $old = $advisories[$seen[$id]];
                        $advisories[$seen[$id]] = new Advisory('pip', $name, $id, '', $title, $old->affected, $old->link);
                    }
                    continue;
                }
                $seen[$id] = count($advisories);

                $advisories[] = new Advisory(
                    'pip',
                    $name,
                    $id,
                    '',
                    $title,
                    $version . ($fix !== [] ? ' (fixed in ' . implode(', ', $fix) . ')' : ''),
                    $id !== '-' ? 'https://osv.dev/vulnerability/' . rawurlencode($id) : '',
                );
            }
        }

        return new self($advisories, count($deps), $skipped);
    }

    /**
     * First sentence of the description (pip-audit has no title), with the CVE
     * if there is one.
     *
     * @param array<string, mixed> $v
     * @param list<string> $aliases
     */
    private static function title(array $v, array $aliases): string
    {
        $raw = is_string($v['summary'] ?? null) && $v['summary'] !== '' ? $v['summary'] : (is_string($v['description'] ?? null) ? $v['description'] : '');

        // GitHub advisories are Markdown: drop the leading heading ("### Impact", followed
        // by a line break, or by two spaces where pip-audit joined the lines)
        $raw = (string) preg_replace('/^\s*#+[^\n]*?(\n|\s{2,})/u', '', ltrim($raw));
        $raw = (string) preg_replace('/(^|\s)#{1,6}\s+/u', ' ', $raw);
        $text = trim((string) preg_replace('/\s+/', ' ', Json::text($raw)));

        if (preg_match('/^(.{20,}?[.!?])\s/u', $text, $m)) {
            $text = $m[1];
        }

        if (Text::width($text) > 110) {
            $text = rtrim(Text::cut($text, 107)) . '...';
        }

        $cve = array_values(array_filter($aliases, static fn (string $a) => str_starts_with($a, 'CVE-')));

        return ($cve !== [] ? $cve[0] . ': ' : '') . ($text !== '' ? $text : self::NO_DESCRIPTION);
    }
}
