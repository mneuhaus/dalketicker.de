<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * Reads a hall plan that is drawn as a table: the weekdays across the top,
 * the times of day down the side, and every booking a cell that reaches from
 * its start to its end ("Abt. Tischtennis" in a box from the 17:30 line to
 * the 21:30 line of the Tuesday column). Towns publish their sports halls
 * that way, as a spreadsheet printed to PDF.
 *
 * As text such a page is useless: the name stands in the middle of its box,
 * and nothing says how far the box reaches. The ruling does. So the table is
 * rebuilt from the lines the page draws, each word is put into its cell, and
 * the result is written out one booking per line: "Dienstag 17:30–21:30 Uhr:
 * Abt. Tischtennis". Only what stands inside the table is kept; a footer
 * with the caretaker's phone number is not part of it.
 */
final class RuledTable
{
    private const DAYS = ['montag' => 'Montag', 'dienstag' => 'Dienstag', 'mittwoch' => 'Mittwoch', 'donnerstag' => 'Donnerstag', 'freitag' => 'Freitag', 'samstag' => 'Samstag', 'sonntag' => 'Sonntag'];

    /** A filled shape thinner than this (in points) is a line of the ruling. */
    private const LINE_WIDTH = 2.5;
    /** Lines closer than this are the same line. */
    private const SNAP = 2.0;
    /** A border counts as drawn when lines cover this share of it. */
    private const DRAWN = 0.6;

    private const TIME_RANGE = '/^(\d{1,2})[:.](\d{2})\s*(?:Uhr\s*)?(?:-|–|—|bis)\s*(\d{1,2})[:.](\d{2})(?:\s*Uhr)?$/u';

    /** Bookings that are no offer to anyone: the school's own lessons and its day care. */
    private const SCHOOL_USE = '/(?:grund|haupt|real|gesamt|sekundar|förder|berufs)sch\w{0,3}le|gymnasium|kindergarten|\bkita\b|\bogg?s\b|ganztag|schulsport/iu';

    /**
     * The plan as one booking per line, under the plan's own title; null when
     * the page is no such table.
     *
     * @param string                                                              $svg   the page as vector drawing (pdftocairo -svg)
     * @param list<array{x1: float, y1: float, x2: float, y2: float, text: string}> $words the page's words with their boxes, in points from the top left
     */
    public static function hallPlan(string $svg, array $words): ?string
    {
        [$horizontal, $vertical] = self::lines($svg);
        $xs = self::cluster(array_column($vertical, 'at'));
        $ys = self::cluster(array_column($horizontal, 'at'));
        if (\count($xs) < 6 || \count($ys) < 8) {
            return null;
        }

        $cells = self::cells($xs, $ys, $horizontal, $vertical, $words);

        $days = [];
        $rows = [];
        foreach ($cells as $cell) {
            $name = self::DAYS[mb_strtolower($cell['text'])] ?? null;
            if ($name !== null) {
                $days[$name] = $cell;
            } elseif (preg_match(self::TIME_RANGE, $cell['text'], $m) === 1) {
                $rows[] = $cell + ['from' => (int) $m[1] * 60 + (int) $m[2], 'to' => (int) $m[3] * 60 + (int) $m[4]];
            }
        }
        if (\count($days) < 5 || \count($rows) < 5) {
            return null;
        }
        $headerBottom = max(array_column($days, 'y2'));
        $headerTop = min(array_column($days, 'y1'));
        $timeRight = max(array_column($rows, 'x2'));

        $title = '';
        $bookings = [];
        foreach ($cells as $cell) {
            if ($cell['text'] === '') {
                continue;
            }
            if ($cell['y2'] <= $headerTop + self::SNAP) {
                $title = mb_strlen($cell['text']) > mb_strlen($title) ? $cell['text'] : $title;
                continue;
            }
            if ($cell['y1'] < $headerBottom - self::SNAP || $cell['x1'] < $timeRight - self::SNAP || preg_match('/^\d{1,2}$/', $cell['text']) === 1
                || preg_match(self::SCHOOL_USE, $cell['text']) === 1
                // "Spiele nach Vereinbarung (Name, Telefon)": no weekly offer, and a person's contact.
                || PageText::containsContactData($cell['text'])) {
                continue;
            }
            $from = null;
            $to = null;
            foreach ($rows as $row) {
                // The row the box starts in, and the row it ends in.
                if ($from === null && $row['y2'] > $cell['y1'] + self::SNAP && $row['y1'] < $cell['y1'] + self::SNAP * 2) {
                    $from = $row['from'];
                }
                if ($row['y1'] < $cell['y2'] - self::SNAP && $row['y2'] > $cell['y2'] - self::SNAP * 2) {
                    $to = $row['to'];
                }
            }
            if ($from === null || $to === null || $to <= $from) {
                continue;
            }
            foreach ($days as $name => $day) {
                $overlap = min($cell['x2'], $day['x2']) - max($cell['x1'], $day['x1']);
                // Inside the day's column, be it the whole column or one half of the hall.
                if ($overlap > 0.5 * min($cell['x2'] - $cell['x1'], $day['x2'] - $day['x1'])) {
                    $bookings[] = [array_search($name, array_values(self::DAYS), true), $from, sprintf('%s %s–%s Uhr: %s', $name, self::clock($from), self::clock($to), $cell['text'])];
                }
            }
        }
        if (\count($bookings) < 3) {
            return null;
        }
        sort($bookings);

        return ($title !== '' ? '## '.$title."\n\n" : '').implode("\n", array_values(array_unique(array_column($bookings, 2))));
    }

    /**
     * Where the vertical lines of the page's ruling stand, left to right: the
     * columns of whatever table the page holds.
     *
     * @return list<float>
     */
    public static function columnEdges(string $svg): array
    {
        return self::cluster(array_column(self::lines($svg)[1], 'at'));
    }

    /**
     * The thin dark shapes of the drawing: the ruling.
     *
     * @return array{0: list<array{at: float, from: float, to: float}>, 1: list<array{at: float, from: float, to: float}>} horizontal and vertical lines
     */
    private static function lines(string $svg): array
    {
        $horizontal = [];
        $vertical = [];
        // The glyph outlines come first, in <defs>; the page follows.
        $page = substr($svg, (int) strpos($svg, '</defs>'));
        preg_match_all('~<path\b[^>]*\bfill="rgb\(([\d.]+)%, ?([\d.]+)%, ?([\d.]+)%\)"[^>]*\bd="([^"]+)"~', $page, $paths, \PREG_SET_ORDER);
        foreach ($paths as $path) {
            if (max((float) $path[1], (float) $path[2], (float) $path[3]) > 45.0) {
                continue;
            }
            foreach (preg_split('~(?=M )~', $path[4], -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $shape) {
                if (preg_match_all('~(-?[\d.]+) (-?[\d.]+)~', $shape, $points) < 3) {
                    continue;
                }
                $x1 = (float) min($points[1]);
                $x2 = (float) max($points[1]);
                $y1 = (float) min($points[2]);
                $y2 = (float) max($points[2]);
                if ($y2 - $y1 < self::LINE_WIDTH && $x2 - $x1 > 2 * self::LINE_WIDTH) {
                    $horizontal[] = ['at' => ($y1 + $y2) / 2, 'from' => $x1, 'to' => $x2];
                } elseif ($x2 - $x1 < self::LINE_WIDTH && $y2 - $y1 > 2 * self::LINE_WIDTH) {
                    $vertical[] = ['at' => ($x1 + $x2) / 2, 'from' => $y1, 'to' => $y2];
                }
            }
        }

        return [$horizontal, $vertical];
    }

    /**
     * The cells of the table: the smallest boxes of the ruling, joined across
     * every border that is not drawn (a booking over three hours is one box).
     *
     * @param list<float>                                                         $xs
     * @param list<float>                                                         $ys
     * @param list<array{at: float, from: float, to: float}>                      $horizontal
     * @param list<array{at: float, from: float, to: float}>                      $vertical
     * @param list<array{x1: float, y1: float, x2: float, y2: float, text: string}> $words
     *
     * @return list<array{x1: float, y1: float, x2: float, y2: float, text: string}>
     */
    private static function cells(array $xs, array $ys, array $horizontal, array $vertical, array $words): array
    {
        $columns = \count($xs) - 1;
        $lines = \count($ys) - 1;
        $parent = range(0, $columns * $lines - 1);
        $find = static function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) {
                $parent[$i] = $parent[$parent[$i]];
                $i = $parent[$i];
            }

            return $i;
        };

        for ($line = 0; $line < $lines; ++$line) {
            for ($column = 0; $column < $columns; ++$column) {
                $here = $line * $columns + $column;
                if ($column + 1 < $columns && !self::drawn($vertical, $xs[$column + 1], $ys[$line], $ys[$line + 1])) {
                    $parent[$find($here)] = $find($here + 1);
                }
                if ($line + 1 < $lines && !self::drawn($horizontal, $ys[$line + 1], $xs[$column], $xs[$column + 1])) {
                    $parent[$find($here)] = $find($here + $columns);
                }
            }
        }

        $cells = [];
        for ($i = 0; $i < $columns * $lines; ++$i) {
            $root = $find($i);
            $column = $i % $columns;
            $line = intdiv($i, $columns);
            $cell = $cells[$root] ?? ['x1' => $xs[$column], 'y1' => $ys[$line], 'x2' => $xs[$column + 1], 'y2' => $ys[$line + 1], 'words' => []];
            $cell['x1'] = min($cell['x1'], $xs[$column]);
            $cell['y1'] = min($cell['y1'], $ys[$line]);
            $cell['x2'] = max($cell['x2'], $xs[$column + 1]);
            $cell['y2'] = max($cell['y2'], $ys[$line + 1]);
            $cells[$root] = $cell;
        }

        foreach ($words as $word) {
            $column = self::slot($xs, ($word['x1'] + $word['x2']) / 2);
            $line = self::slot($ys, ($word['y1'] + $word['y2']) / 2);
            if ($column !== null && $line !== null) {
                $cells[$find($line * $columns + $column)]['words'][] = $word;
            }
        }

        return array_values(array_map(static function (array $cell): array {
            // Reading order: line by line, each from the left.
            usort($cell['words'], static fn (array $a, array $b): int => abs($a['y1'] - $b['y1']) > 3.0 ? $a['y1'] <=> $b['y1'] : $a['x1'] <=> $b['x1']);

            return ['x1' => $cell['x1'], 'y1' => $cell['y1'], 'x2' => $cell['x2'], 'y2' => $cell['y2'], 'text' => trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_column($cell['words'], 'text'))))];
        }, $cells));
    }

    /**
     * Whether the border at $at is drawn between $from and $to.
     *
     * @param list<array{at: float, from: float, to: float}> $lines
     */
    private static function drawn(array $lines, float $at, float $from, float $to): bool
    {
        $covered = 0.0;
        foreach ($lines as $line) {
            if (abs($line['at'] - $at) <= self::SNAP) {
                $covered += max(0.0, min($line['to'], $to) - max($line['from'], $from));
            }
        }

        return $covered >= self::DRAWN * ($to - $from);
    }

    /**
     * @param list<float> $values
     *
     * @return list<float> the distinct positions, in order
     */
    private static function cluster(array $values): array
    {
        sort($values);
        $distinct = [];
        foreach ($values as $value) {
            if ($distinct === [] || $value - $distinct[\count($distinct) - 1] > self::SNAP) {
                $distinct[] = $value;
            }
        }

        return $distinct;
    }

    /** @param list<float> $edges */
    private static function slot(array $edges, float $at): ?int
    {
        for ($i = 0, $n = \count($edges) - 1; $i < $n; ++$i) {
            if ($at >= $edges[$i] && $at < $edges[$i + 1]) {
                return $i;
            }
        }

        return null;
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }
}
