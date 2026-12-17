<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\RuledTable;
use PHPUnit\Framework\TestCase;

final class RuledTableTest extends TestCase
{
    /** The time column and five weekdays, 50 points each. */
    private const XS = [10, 60, 110, 160, 210, 260, 310];
    /** The title row, the row of weekdays, then six half hours from 16:00 on. */
    private const YS = [10, 30, 45, 60, 75, 90, 105, 120, 135];

    public function testABookingReachesFromTheLineItStartsAtToTheLineItEndsAt(): void
    {
        $plan = RuledTable::hallPlan(...$this->page([
            // [column, first row, last row, text]: rows count from 0 at 16:00.
            [1, 0, 1, 'Judo Kinder TV Muster'],
            [3, 1, 3, 'Tischtennis TV Muster (14-tägig)'],
            [5, 5, 5, 'Lauftreff'],
        ]));

        self::assertSame(
            "## Hallenplan Turnhalle Musterdorf\n\n"
            ."Montag 16:00–17:00 Uhr: Judo Kinder TV Muster\n"
            ."Mittwoch 16:30–18:00 Uhr: Tischtennis TV Muster (14-tägig)\n"
            .'Freitag 18:30–19:00 Uhr: Lauftreff',
            $plan,
        );
    }

    public function testSchoolLessonsAndABookingWithSomeonesContactAreLeftOut(): void
    {
        $plan = (string) RuledTable::hallPlan(...$this->page([
            [1, 0, 1, 'Judo Kinder TV Muster'],
            [2, 0, 2, 'Grundschule Musterdorf'],
            [3, 1, 3, 'Tischtennis TV Muster'],
            [4, 0, 0, 'Spiele n. V. (Tel. 0171 5550123)'],
            [5, 5, 5, 'Lauftreff'],
        ]));

        self::assertStringNotContainsString('Grundschule', $plan);
        self::assertStringNotContainsString('5550123', $plan);
        self::assertSame(3, substr_count($plan, ' Uhr: '));
    }

    public function testAPageThatIsNoSuchTableIsLeftToTheOrdinaryReading(): void
    {
        self::assertNull(RuledTable::hallPlan('<svg><defs></defs></svg>', [['x1' => 10.0, 'y1' => 10.0, 'x2' => 40.0, 'y2' => 14.0, 'text' => 'Montag']]));

        // A table all right, but with too little in it to be a plan.
        self::assertNull(RuledTable::hallPlan(...$this->page([[1, 0, 1, 'Judo Kinder TV Muster']])));
    }

    /**
     * A page as the reader gets it: the ruling as thin dark shapes, the words
     * with their boxes.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: string}> $bookings
     *
     * @return array{0: string, 1: list<array{x1: float, y1: float, x2: float, y2: float, text: string}>}
     */
    private function page(array $bookings): array
    {
        $words = $this->text(0, 0, 'Hallenplan Turnhalle Musterdorf', \count(self::XS) - 1);
        foreach (['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag'] as $i => $day) {
            array_push($words, ...$this->text($i + 1, 1, $day));
        }
        for ($row = 0; $row < 6; ++$row) {
            $from = 16 * 60 + $row * 30;
            array_push($words, ...$this->text(0, $row + 2, sprintf('%02d:%02d - %02d:%02d', intdiv($from, 60), $from % 60, intdiv($from + 30, 60), ($from + 30) % 60)));
        }

        // Every border is drawn, except inside the title and inside a booking.
        $open = [];
        foreach ($bookings as [$column, $first, $last, $text]) {
            array_push($words, ...$this->text($column, $first + 2, $text));
            for ($row = $first; $row < $last; ++$row) {
                $open[$column.'|'.($row + 3)] = true;
            }
        }
        $shapes = '';
        foreach (self::YS as $line => $y) {
            for ($column = 0; $column < \count(self::XS) - 1; ++$column) {
                if (!isset($open[$column.'|'.$line])) {
                    $shapes .= sprintf('M %1$d %3$.1f L %2$d %3$.1f L %2$d %4$.1f L %1$d %4$.1f Z ', self::XS[$column], self::XS[$column + 1], $y - 0.4, $y + 0.4);
                }
            }
        }
        foreach (self::XS as $column => $x) {
            for ($line = 0; $line < \count(self::YS) - 1; ++$line) {
                $insideTitle = $line === 0 && $column > 0 && $column < \count(self::XS) - 1;
                if (!$insideTitle) {
                    $shapes .= sprintf('M %1$.1f %3$d L %2$.1f %3$d L %2$.1f %4$d L %1$.1f %4$d Z ', $x - 0.4, $x + 0.4, self::YS[$line], self::YS[$line + 1]);
                }
            }
        }

        return ['<svg><defs><path d="M 0 0 L 9 9 L 9 0 Z"/></defs><path fill-rule="nonzero" fill="rgb(0%, 0%, 0%)" fill-opacity="1" d="'.$shapes.'"/></svg>', $words];
    }

    /**
     * The words of one cell, four to a line, starting at the cell's top.
     *
     * @return list<array{x1: float, y1: float, x2: float, y2: float, text: string}>
     */
    private function text(int $column, int $line, string $text, int $columns = 1): array
    {
        $words = [];
        foreach (explode(' ', $text) as $i => $word) {
            $x = self::XS[$column] + 3.0 + ($i % 4) * 11.0 * $columns;
            $y = self::YS[$line] + 3.0 + intdiv($i, 4) * 6.0;
            $words[] = ['x1' => $x, 'y1' => $y, 'x2' => $x + 8.0, 'y2' => $y + 4.0, 'text' => $word];
        }

        return $words;
    }
}
