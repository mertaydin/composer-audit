<?php

declare(strict_types=1);

namespace ComposerAudit\Cli;

/**
 * --square: prints results as side-by-side tiles.
 *
 *   ╭──────────────────────────╮   ╭──────────────────────────╮
 *   │ ★ my-app             14s │   │ shop-api              9s │
 *   ├──────────────────────────┤   ├──────────────────────────┤
 *   │ composer ✓ CLEAN         │   │ composer ✓ CLEAN         │
 *   ╰──────────────────────────╯   ╰──────────────────────────╯
 *
 * Tiles are buffered; a row is printed as soon as it is full, and flush() prints
 * the remaining partial row. The number of tiles per row depends on the terminal width.
 */
final class Tiles
{
    /** @var list<array{color: string, title: string, right: string, rows: list<array{0: string, 1: string}>}> */
    private array $buffer = [];

    private int $rowsDone = 0;
    private int $columns;

    /**
     * @param int $width inner width of a tile
     * @param int $lines number of lines below the title
     */
    public function __construct(
        private Output $out,
        private int $width,
        private int $lines,
        private int $gapX = 3,
        private int $gapY = 1,
    ) {
        // One tile: "│ " + inner + " │" = width + 4
        $this->columns = max(1, intdiv($out->terminalWidth() + $gapX, $width + 4 + $gapX));
    }

    /**
     * @param string $color tile color
     * @param string $right gray text to the right of the title (duration)
     * @param list<array{0: string, 1: string}> $rows [color, text]
     */
    public function add(string $color, string $title, string $right, array $rows): void
    {
        $this->buffer[] = ['color' => $color, 'title' => $title, 'right' => $right, 'rows' => $rows];

        if (count($this->buffer) >= $this->columns) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $o = $this->out;
        $reset = $o->c('reset');
        $hr = str_repeat('─', $this->width + 2);
        $gap = str_repeat(' ', $this->gapX);
        $out = array_fill(0, $this->lines + 4, '');

        foreach ($this->buffer as $n => $tile) {

            $sep = $n === 0 ? '' : $gap;
            $c = $o->c($tile['color']);
            $right = $tile['right'];
            $nameWidth = $this->width - Text::width($right) - ($right !== '' ? 1 : 0);

            $out[0] .= $sep . $c . '╭' . $hr . '╮' . $reset;

            $out[1] .= $sep . $c . '│ ' . $o->c('white') . Text::fit($tile['title'], $nameWidth)
                . ($right !== '' ? ' ' . $o->c('gray') . $right : '')
                . ' ' . $c . '│' . $reset;

            $out[2] .= $sep . $c . '├' . $hr . '┤' . $reset;

            for ($i = 0; $i < $this->lines; $i++) {
                [$lineColor, $text] = $tile['rows'][$i] ?? [$tile['color'], ''];
                $out[3 + $i] .= $sep . $c . '│ ' . $o->c($lineColor) . Text::fit($text, $this->width)
                    . ' ' . $c . '│' . $reset;
            }

            $out[$this->lines + 3] .= $sep . $c . '╰' . $hr . '╯' . $reset;
        }

        if ($this->rowsDone > 0) {
            $o->write(str_repeat("\n", $this->gapY));
        }

        foreach ($out as $line) {
            $o->line($line);
        }

        $this->buffer = [];
        $this->rowsDone++;
    }
}
