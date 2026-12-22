<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

use ComposerAudit\Tools\Composer;
use ComposerAudit\Tools\ErrorSummary;

/**
 * Prints command output line by line inside the frame (print_output in the old .sh):
 * color codes and CR are stripped, long lines are wrapped, important lines are
 * colored, and composer's own deprecation notices are hidden.
 */
final class LiveOutput
{
    private string $buffer = '';

    /** Number of hidden composer deprecation lines */
    public int $hiddenDeprecations = 0;

    public function __construct(private Frame $frame, private string $color = 'light')
    {
    }

    /** Incoming chunk; only complete lines are printed (a partial line would break the frame). */
    public function feed(string $chunk): void
    {
        $this->buffer .= $chunk;

        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $this->line(substr($this->buffer, 0, $pos));
            $this->buffer = substr($this->buffer, $pos + 1);
        }
    }

    /** Also prints the remaining partial line. */
    public function flush(): void
    {
        if ($this->buffer !== '') {
            $this->line($this->buffer);
            $this->buffer = '';
        }
    }

    public function line(string $line): void
    {
        $line = str_replace(["\r", "\t"], ['', '    '], ErrorSummary::stripAnsi($line));

        if (preg_match(Composer::DEPRECATION_LINE, $line)) {
            $this->hiddenDeprecations++;
            return;
        }

        $color = $this->color;
        $lower = strtolower($line);

        if (str_contains($lower, 'no security vulnerability')) {
            $color = 'green';
        } elseif (preg_match('/^found .* security|security vulnerability advisor/', $lower)) {
            $color = 'red';
        } elseif (preg_match('/warning|do not run|abandoned|deprecated|plugins have been disabled/', $lower)) {
            $color = 'yellow';
        }

        while (Text::width($line) > Frame::WIDTH) {
            $this->frame->line(Text::cut($line, Frame::WIDTH), $color);
            $line = Text::after($line, Frame::WIDTH);
        }

        $this->frame->line($line, $color);
    }
}
