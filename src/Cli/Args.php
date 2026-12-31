<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

/**
 * Command-line parser.
 *
 *   composer-audit COMMAND [--long] [--long=VALUE] [--long VALUE] [-s] [-s VALUE]
 *
 * Legacy .sh flags (--fast-audit etc.) are accepted as commands.
 * If options are given without a command (like the old script), 'run' is executed.
 */
final class Args
{
    /**
     * name => [short name, takes a value, repeatable]
     */
    private const OPTIONS = [
        'only'          => [null, true,  true],
        'favorites'     => [null, false, false],
        'jobs'          => ['j',  true,  false],
        'square'        => [null, false, false],
        'report'        => [null, true,  false],
        'notify'        => [null, false, false],
        'notify-email'  => [null, true,  false],
        'notify-always' => [null, false, false],
        'notify-new'    => [null, false, false],
        'min-severity'  => [null, true,  false],
        'no-npm'        => [null, false, false],
        'no-pip'        => [null, false, false],
        'no-go'         => [null, false, false],
        'yes'           => ['y',  false, false],
        'quiet'         => ['q',  false, false],
        'config'        => [null, true,  false],
        'dir'           => ['d',  true,  false],
        'no-color'      => [null, false, false],
        'names'         => [null, false, false],
        'brief'         => [null, false, false],
        'history'       => [null, false, false],
        'watch'         => [null, false, false],
        'days'          => [null, true,  false],
        'help'          => ['h',  false, false],
        'version'       => ['V',  false, false],
    ];

    /** Legacy .sh mode flags => command */
    private const MODE_FLAGS = [
        'fast-audit'      => 'audit',
        'fast-update'     => 'update-check',
        'outdated'        => 'outdated',
        'laravel-version' => 'laravel',
        'php-version'     => 'php',
        'test-email'      => 'test-email',
    ];

    /** Options that do not start the 'run' command when given alone */
    private const LOCAL_ONLY = ['config', 'no-color', 'help', 'version', 'names', 'brief', 'history', 'watch'];

    /**
     * @param array<string, true|string|list<string>> $options
     * @param list<string> $passthrough
     */
    private function __construct(
        public readonly ?string $command,
        private array $options,
        public readonly array $passthrough,
    ) {
    }

    /** @param list<string> $argv */
    public static function parse(array $argv): self
    {
        $command = null;
        $options = [];
        $pass = [];
        $count = count($argv);

        for ($i = 0; $i < $count; $i++) {

            $token = $argv[$i];
            $value = null;

            if (str_starts_with($token, '--')) {

                $name = substr($token, 2);

                if (str_contains($name, '=')) {
                    [$name, $value] = explode('=', $name, 2);
                }

                if (isset(self::MODE_FLAGS[$name]) && $value === null) {
                    $command = self::setCommand($command, self::MODE_FLAGS[$name]);
                    continue;
                }

            } elseif (preg_match('/^-([A-Za-z])$/', $token, $m)) {

                $name = self::longName($m[1]);

                if ($name === null) {
                    throw new UsageException("Unknown option: {$token}.");
                }

            } else {

                $command = self::setCommand($command, $token);
                continue;
            }

            if (!isset(self::OPTIONS[$name])) {
                throw new UsageException("Unknown option: {$token}." . Suggest::text(
                    Suggest::closest($name, [...array_keys(self::OPTIONS), ...array_keys(self::MODE_FLAGS)]),
                    '--',
                ));
            }

            [, $takesValue, $repeatable] = self::OPTIONS[$name];
            $consumed = [$token];

            if ($takesValue) {

                if ($value === null) {
                    $next = $argv[$i + 1] ?? null;

                    if ($next === null || $next === '' || $next[0] === '-') {
                        throw new UsageException("--{$name} requires a value.");
                    }

                    $value = $next;
                    $consumed[] = $next;
                    $i++;
                }

                if ($repeatable) {
                    $options[$name][] = $value;
                } else {
                    $options[$name] = $value;
                }

            } else {

                if ($value !== null) {
                    throw new UsageException("--{$name} does not take a value.");
                }

                $options[$name] = true;
            }

            if (!in_array($name, self::LOCAL_ONLY, true)) {
                array_push($pass, ...$consumed);
            }
        }

        // Like the old script: no command but options given (e.g. --yes --only X,
        // --quiet in cron) → interactive mode. No arguments at all → help.
        if ($command === null && $pass !== []) {
            $command = 'run';
        }

        return new self($command, $options, $pass);
    }

    private static function setCommand(?string $current, string $new): string
    {
        if ($current !== null && $current !== $new) {
            throw new UsageException("More than one command given: {$current} and {$new}");
        }

        return $new;
    }

    private static function longName(string $short): ?string
    {
        foreach (self::OPTIONS as $name => [$s]) {
            if ($s === $short) {
                return $name;
            }
        }

        return null;
    }

    public function has(string $name): bool
    {
        return isset($this->options[$name]);
    }

    public function value(string $name): ?string
    {
        $v = $this->options[$name] ?? null;

        return is_string($v) ? $v : null;
    }

    /** --only values; comma-separated and repeated forms are merged. */
    public function only(): array
    {
        $names = [];

        foreach ((array) ($this->options['only'] ?? []) as $raw) {
            foreach (explode(',', (string) $raw) as $name) {
                $name = str_replace(' ', '', $name);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }
}
