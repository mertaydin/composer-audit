<?php

declare(strict_types=1);

namespace ComposerAudit\Tools;

use ComposerAudit\Cli\Text;

/** One-line summary of a command's error output (err_summary in the old .sh script). */
final class ErrorSummary
{
    /** Noise lines (the root-version warning appears in every project without a git tag or "version") */
    private const SKIP = '/^$|^In [A-Za-z0-9_]+\.php line [0-9]+:$|^Checking platform requirements|^Loading composer|^Info from https|^[a-z-]+ \[--|^Composer could not detect the root package/';

    /** Important lines appended to the summary after the first line */
    private const IMPORTANT = '/(fatal|error|denied|failed|could not|cannot|unable|problem|requires|conflict|not found)/i';

    public static function of(string $output): string
    {
        $lines = [];

        foreach (preg_split('/\R/', self::stripAnsi($output)) ?: [] as $line) {

            $line = trim($line);

            if (preg_match(self::SKIP, $line) || preg_match(Composer::DEPRECATION_LINE, $line)) {
                continue;
            }

            $lines[] = $line;
        }

        if ($lines === []) {
            return 'no details';
        }

        $text = $lines[0];
        $added = 0;

        foreach (array_slice($lines, 1) as $line) {
            if (preg_match(self::IMPORTANT, $line)) {
                $text .= " … {$line}";
                if (++$added >= 3) {
                    break;
                }
            }
        }

        if (Text::width($text) > 300) {
            $text = Text::cut($text, 297) . '...';
        }

        return $text;
    }

    public static function stripAnsi(string $text): string
    {
        return (string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $text);
    }
}
