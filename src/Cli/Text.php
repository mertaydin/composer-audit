<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

/**
 * Text operations based on display width.
 * strlen counts bytes; non-ASCII and box-drawing characters need a
 * character (grapheme) count. PCRE is used so that mbstring is not
 * required (it is always available in php-cli).
 */
final class Text
{
    /** @return list<string> */
    private static function chars(string $text): array
    {
        if ($text === '') {
            return [];
        }

        if (preg_match_all('/\X/u', $text, $m) === false) {
            return str_split($text);   // invalid UTF-8: byte by byte
        }

        return $m[0];
    }

    public static function width(string $text): int
    {
        return count(self::chars($text));
    }

    public static function cut(string $text, int $width): string
    {
        return implode('', array_slice(self::chars($text), 0, max(0, $width)));
    }

    /** Pads with spaces on the right; truncates if too long. */
    public static function pad(string $text, int $width): string
    {
        $len = self::width($text);

        if ($len > $width) {
            return self::cut($text, $width);
        }

        return $text . str_repeat(' ', $width - $len);
    }

    /** Pads with spaces on the left (right-aligns); truncates if too long. */
    public static function lpad(string $text, int $width): string
    {
        $len = self::width($text);

        if ($len > $width) {
            return self::cut($text, $width);
        }

        return str_repeat(' ', $width - $len) . $text;
    }

    /**
     * Splits into lines at word boundaries; a word that does not fit on its own is broken.
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $width = max(1, $width);
        $lines = [];
        $line = '';

        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {

            while (self::width($word) > $width) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $chars = self::chars($word);
                $lines[] = implode('', array_slice($chars, 0, $width));
                $word = implode('', array_slice($chars, $width));
            }

            if ($line === '') {
                $line = $word;
            } elseif (self::width($line) + 1 + self::width($word) <= $width) {
                $line .= ' ' . $word;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** Everything after the first $n characters */
    public static function after(string $text, int $n): string
    {
        return implode('', array_slice(self::chars($text), max(0, $n)));
    }

    /** Truncates with "…" if it does not fit, then pads. */
    public static function fit(string $text, int $width): string
    {
        if (self::width($text) > $width) {
            $text = self::cut($text, $width - 1) . '…';
        }

        return self::pad($text, $width);
    }
}
