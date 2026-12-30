<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

/**
 * Screen output and colors.
 *
 * Colors are disabled when there is no terminal (pipe, file, cron), when NO_COLOR
 * is set, or when --no-color or --quiet is given. FORCE_COLOR forces them on.
 */
final class Output
{
    private const COLORS = [
        'green'   => "\033[1;92m",
        'red'     => "\033[1;91m",
        'yellow'  => "\033[1;93m",
        'cyan'    => "\033[1;96m",
        'white'   => "\033[1;97m",
        'magenta' => "\033[1;95m",
        'light'   => "\033[0;37m",
        'gray'    => "\033[0;90m",
        'reset'   => "\033[0m",
    ];

    private bool $tty;
    private bool $color;

    /** While capture() runs, output is collected here instead of written */
    private ?string $buffer = null;

    public function __construct(private bool $quiet = false, ?bool $color = null)
    {
        $this->tty = !$quiet && stream_isatty(STDOUT);

        if ($color !== null) {
            $this->color = $color && !$quiet;
        } elseif ($quiet || getenv('NO_COLOR') !== false) {
            $this->color = false;
        } else {
            $this->color = $this->tty || getenv('FORCE_COLOR') !== false;
        }
    }

    /** Color code; empty string when colors are disabled. */
    public function c(string $name): string
    {
        if (!$this->color) {
            return '';
        }

        return self::COLORS[$name] ?? throw new \InvalidArgumentException("Unknown color: {$name}");
    }

    public function isTty(): bool
    {
        return $this->tty;
    }

    public function isQuiet(): bool
    {
        return $this->quiet;
    }

    public function write(string $text): void
    {
        if ($this->buffer !== null) {
            $this->buffer .= $text;
        } elseif (!$this->quiet) {
            fwrite(STDOUT, $text);
        }
    }

    /** Runs $draw and returns what it would have written (for redrawing a screen in one go). */
    public function capture(callable $draw): string
    {
        $previous = $this->buffer;
        $this->buffer = '';

        try {
            $draw();
            return $this->buffer;
        } finally {
            $this->buffer = $previous;
        }
    }

    public function line(string $text = ''): void
    {
        $this->write($text . "\n");
    }

    /** Single colored line: colored('green', '✓ Done') */
    public function colored(string $color, string $text): void
    {
        $this->line($this->c($color) . $text . $this->c('reset'));
    }

    /** Warning/error: written to stderr even with --quiet (ends up in the cron email). */
    public function error(string $text): void
    {
        fwrite(STDERR, $this->c('yellow') . '! ' . $text . $this->c('reset') . "\n");
    }

    public function terminalWidth(): int
    {
        $cols = getenv('COLUMNS');

        if ($cols !== false && ctype_digit($cols)) {
            return (int) $cols;
        }

        if ($this->tty) {
            $tput = @shell_exec('tput cols 2>/dev/null');
            if (is_string($tput) && ctype_digit(trim($tput))) {
                return (int) trim($tput);
            }
        }

        return 80;
    }
}
