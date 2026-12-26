<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

/**
 * Composer 2.9+ refuses to resolve a dependency when every version the
 * constraint allows has a security advisory ("... but these were not loaded,
 * because they are affected by security advisories"). Such an update check
 * fails; this reads which packages blocked it.
 */
final class BlockedUpdate
{
    /** Environment that turns the blocking off (older composer ignores it) */
    public const ENV = ['COMPOSER_NO_SECURITY_BLOCKING' => '1'];

    /**
     * @return list<array{package: string, constraint: string, by: string}>
     *         by: "composer.json" or the package that requires it
     */
    public static function parse(string $output): array
    {
        if (!str_contains($output, 'affected by security advisories')) {
            return [];
        }

        $found = [];

        $pattern = '/-\s+(Root composer\.json|\S+(?: \S+)?) requires (\S+) (.+?)(?: \(exact version match[^)]*\))?(?:, | -> )found .+? but these were not loaded, because they are affected by security advisories/';

        foreach (preg_split('/\R/', $output) ?: [] as $line) {

            if (!preg_match($pattern, $line, $m)) {
                continue;
            }

            $by = $m[1] === 'Root composer.json' ? 'composer.json' : (string) preg_replace('/ .*$/', '', $m[1]);
            $key = $m[2];

            $found[$key] ??= ['package' => $m[2], 'constraint' => trim($m[3]), 'by' => $by];
        }

        if ($found === []) {
            // Message in an unknown form: still report it as blocked
            return [['package' => '?', 'constraint' => '', 'by' => '']];
        }

        return array_values($found);
    }

    /** @param list<array{package: string, constraint: string, by: string}> $blocked */
    public static function names(array $blocked): string
    {
        return implode(', ', array_map(static fn (array $b) => $b['package'], $blocked));
    }
}
