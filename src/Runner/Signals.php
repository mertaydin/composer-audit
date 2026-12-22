<?php

declare(strict_types=1);

namespace ComposerAudit\Runner;

use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;

/**
 * Ctrl+C (SIGINT) and SIGTERM: a flag is set, loops check it via interrupted(),
 * stop running commands and exit cleanly (the PHP switch is undone at shutdown).
 *
 * Without pcntl (rare) no flag is set; Ctrl+C terminates the program
 * directly, and shutdown functions still run.
 */
final class Signals
{
    private static bool $interrupted = false;
    private static bool $installed = false;

    public static function install(): void
    {
        if (self::$installed || !function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);

        $handler = static function (): void {
            self::$interrupted = true;
        };

        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);

        self::$installed = true;
    }

    public static function restore(): void
    {
        if (self::$installed) {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            self::$installed = false;
        }
    }

    public static function interrupted(): bool
    {
        return self::$interrupted;
    }

    /** Prints the cancel message and exits with code 130. */
    public static function exitCancelled(Output $out): never
    {
        if ($out->isTty()) {
            $out->write("\r\033[K");
        }

        $out->line();
        $out->line();

        $frame = new Frame($out, 'red');
        $frame->top();
        $frame->center('CANCELLED', 'red');
        $frame->bottom();

        $out->colored('green', "\nExited.\n");

        exit(130);   // shutdown functions (PHP switch-back, terminal settings) run
    }
}
