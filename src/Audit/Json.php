<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

final class Json
{
    /**
     * Decodes JSON output into an array; null if unparseable.
     * If the command printed warnings before the JSON, retries from the first { or [.
     *
     * @return array<mixed>|null
     */
    public static function decode(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        $data = json_decode($raw, true);

        if (!is_array($data)) {
            foreach (['{', '['] as $char) {
                $pos = strpos($raw, $char);
                if ($pos !== false) {
                    $data = json_decode(substr($raw, $pos), true);
                    if (is_array($data)) {
                        break;
                    }
                }
            }
        }

        return is_array($data) ? $data : null;
    }

    /** Converts a JSON field to single-line text (array → comma-separated, control characters → space). */
    public static function text(mixed $value): string
    {
        if (is_bool($value)) {
            $value = $value ? '1' : '';
        } elseif (is_array($value)) {
            $value = implode(', ', array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $value));
        } elseif (!is_scalar($value)) {
            $value = '';
        }

        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));
    }
}
