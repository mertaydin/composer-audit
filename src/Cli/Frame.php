<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

/**
 * Double-line frame (equivalent of the frame_* functions in the old .sh).
 *
 *   ╔════╗  top()
 *   ║ .. ║  line() / center() / wrap() / row()
 *   ╠════╣  middle()
 *   ╟────╢  thin()
 *   ╚════╝  bottom()
 */
final class Frame
{
    public const WIDTH = 72;

    public function __construct(private Output $out, private string $border = 'cyan')
    {
    }

    public function withBorder(string $border): self
    {
        return new self($this->out, $border);
    }

    public function top(): void
    {
        $this->edge('╔', '═', '╗');
    }

    public function middle(): void
    {
        $this->edge('╠', '═', '╣');
    }

    public function thin(): void
    {
        $this->edge('╟', '─', '╢');
    }

    public function bottom(): void
    {
        $this->edge('╚', '═', '╝');
    }

    public function line(string $text, string $color = 'light'): void
    {
        if (Text::width($text) > self::WIDTH) {
            $text = Text::cut($text, self::WIDTH - 3) . '...';
        }

        $b = $this->out->c($this->border);

        $this->out->line(
            $b . '║ ' . $this->out->c($color) . Text::pad($text, self::WIDTH)
            . $b . ' ║' . $this->out->c('reset')
        );
    }

    /**
     * Question line: prints the framed line without a newline; the cursor is
     * moved right after the question text (the answer is typed there).
     */
    public function prompt(string $text, string $color = 'yellow'): void
    {
        $b = $this->out->c($this->border);

        $this->out->write(
            $b . '║ ' . $this->out->c($color) . Text::pad($text, self::WIDTH)
            . $b . ' ║' . $this->out->c('reset')
        );

        if ($this->out->isTty()) {
            $this->out->write("\r\033[" . (2 + Text::width($text)) . 'C');
        }
    }

    /** One text on the left, one on the right */
    public function leftRight(string $left, string $right, string $color = 'light'): void
    {
        $gap = self::WIDTH - Text::width($right) - 1;

        $this->line(Text::pad($left, $gap) . ' ' . $right, $color);
    }

    /** Section title inside a project: thin line + » title + thin line */
    public function section(string $title): void
    {
        $this->thin();
        $this->line("» {$title}", 'white');
        $this->thin();
    }

    public function center(string $text, string $color = 'white'): void
    {
        $left = intdiv(self::WIDTH - Text::width($text), 2);

        $this->line(str_repeat(' ', max(0, $left)) . $text, $color);
    }

    /** Writes long text over several lines, breaking at word boundaries. */
    public function wrap(string $text, string $color = 'light', int $indent = 0): void
    {
        $pad = str_repeat(' ', $indent);

        foreach (Text::wrap($text, self::WIDTH - $indent) as $line) {
            $this->line($pad . $line, $color);
        }
    }

    /**
     * Multi-column row. Widths + gaps between columns must add up to WIDTH.
     *
     * @param list<array{0:string,1:int,2:string}> $cols [color, width, text]
     */
    public function row(array $cols): void
    {
        $parts = [];

        foreach ($cols as [$color, $width, $text]) {
            $parts[] = $this->out->c($color) . Text::pad($text, $width);
        }

        $b = $this->out->c($this->border);

        $this->out->line($b . '║ ' . implode(' ', $parts) . $b . ' ║' . $this->out->c('reset'));
    }

    /** Summary line: label + progress bar + VALUE/TOTAL */
    public function summary(string $color, string $label, int $value, int $total): void
    {
        $this->line(
            Text::pad($label, 22) . ' ' . self::bar($value, $total, 24) . ' ' . Text::lpad("{$value}/{$total}", 7),
            $color,
        );
    }

    public static function bar(int $value, int $total, int $width): string
    {
        $filled = $total > 0 ? intdiv($value * $width, $total) : 0;

        if ($value > 0 && $filled === 0) {
            $filled = 1;
        }

        $filled = min($filled, $width);

        return str_repeat('█', $filled) . str_repeat('░', $width - $filled);
    }

    /** Header block: top line + centered title + subtitle + separator */
    public function header(string $title, ?string $subtitle = null): void
    {
        $this->top();
        $this->center($title, 'white');

        if ($subtitle !== null) {
            $this->center($subtitle, 'gray');
        }

        $this->middle();
    }

    private function edge(string $left, string $fill, string $right): void
    {
        $this->out->line(
            $this->out->c($this->border) . $left . str_repeat($fill, self::WIDTH + 2) . $right . $this->out->c('reset')
        );
    }
}
