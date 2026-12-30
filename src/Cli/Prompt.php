<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

use ComposerAudit\Process\Process;
use ComposerAudit\Runner\Signals;

/**
 * Asking the user questions.
 *
 * In automatic mode (--yes, --quiet, no terminal) no question is asked; the
 * given automatic answer is printed with an "(auto)" note.
 */
final class Prompt
{
    private static ?string $savedStty = null;

    public function __construct(private Output $out, private bool $auto)
    {
    }

    public function isAuto(): bool
    {
        return $this->auto;
    }

    /**
     * Single-key answer (without waiting for Enter). Returns one uppercased
     * character; an empty string if Enter was pressed.
     */
    public function key(Frame $frame, string $question, string $autoAnswer): string
    {
        if ($this->auto) {
            $frame->line("{$question}{$autoAnswer} (auto)", 'yellow');
            return $autoAnswer;
        }

        $frame->prompt($question);

        $key = self::readKey();

        if (Signals::interrupted()) {
            Signals::exitCancelled($this->out);
        }

        // If Enter was pressed, the terminal has already moved to the next line
        if ($key !== '' && $key !== "\n") {
            $this->out->line();
        }

        return $key === "\n" ? '' : strtoupper($key);
    }

    /**
     * Line answer; the default text is pre-filled and editable
     * (via bash's readline: arrow keys, delete, Enter = accept as is).
     * With $allowEmpty an emptied line is an answer, not "keep the default".
     */
    public function line(Frame $frame, string $question, string $default, string $border, bool $allowEmpty = false): string
    {
        if ($this->auto) {
            $frame->line("{$question}{$default} (auto)", 'yellow');
            return $default;
        }

        $file = tempnam(sys_get_temp_dir(), 'composer-audit-answer');

        if ($file === false) {
            return $default;
        }

        // \001 ... \002: keep readline from counting color codes in the line width
        $c = fn (string $name): string => "\001" . $this->out->c($name) . "\002";
        $prompt = $c($border) . '║ ' . $c('yellow') . $question . $c('reset');

        Process::passthru([
            Process::which('bash') ?? '/bin/bash',
            '-c',
            'read -r -e -i "$1" -p "$2" ANSWER && printf "%s" "$ANSWER" > "$3"',
            'bash',
            $default,
            $prompt,
            $file,
        ]);

        $answer = trim((string) @file_get_contents($file));
        @unlink($file);

        if (Signals::interrupted()) {
            Signals::exitCancelled($this->out);
        }

        return $answer !== '' || $allowEmpty ? $answer : $default;
    }

    /** Puts the terminal in single-key (non-line) mode and reads one key. */
    private static function readKey(): string
    {
        $tty = stream_isatty(STDIN);

        if ($tty) {
            if (self::$savedStty === null) {
                self::$savedStty = trim((string) shell_exec('stty -g < /dev/tty 2>/dev/null'));
                register_shutdown_function([self::class, 'restoreTerminal']);
            }
            shell_exec('stty -icanon min 1 time 0 < /dev/tty 2>/dev/null');
        }

        $key = fgetc(STDIN);

        if ($tty) {
            self::restoreTerminal();
        }

        return $key === false ? '' : $key;
    }

    public static function restoreTerminal(): void
    {
        if (self::$savedStty !== null && self::$savedStty !== '') {
            shell_exec('stty ' . escapeshellarg(self::$savedStty) . ' < /dev/tty 2>/dev/null');
        }
    }
}
