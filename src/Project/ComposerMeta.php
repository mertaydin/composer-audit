<?php

declare(strict_types=1);

namespace ComposerAudit\Project;

/** PHP / Laravel info from composer.json and composer.lock (runs no commands). */
final class ComposerMeta
{
    public function __construct(
        public readonly string $phpConstraint,      // require.php
        public readonly string $platformPhp,        // config.platform.php
        public readonly string $laravelConstraint,  // require(-dev).laravel/framework
        public readonly string $laravelVersion,     // installed version from composer.lock (without the v)
        public readonly bool $hasLock,
    ) {
    }

    public static function read(string $dir): self
    {
        $json = self::load("{$dir}/composer.json");
        $lock = self::load("{$dir}/composer.lock");

        $laravelVersion = '';

        foreach ((array) ($lock['packages'] ?? []) as $p) {
            if (is_array($p) && ($p['name'] ?? '') === 'laravel/framework') {
                $laravelVersion = ltrim((string) ($p['version'] ?? ''), 'vV');
                break;
            }
        }

        return new self(
            self::str($json['require']['php'] ?? ''),
            self::str($json['config']['platform']['php'] ?? ''),
            self::str($json['require']['laravel/framework'] ?? $json['require-dev']['laravel/framework'] ?? ''),
            $laravelVersion,
            is_file("{$dir}/composer.lock"),
        );
    }

    /** Major version of the installed Laravel (12.4.1 → 12); null if absent. */
    public function laravelMajor(): ?int
    {
        return preg_match('/^(\d+)/', $this->laravelVersion, $m) ? (int) $m[1] : null;
    }

    /** @return array<mixed> */
    private static function load(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }
}
