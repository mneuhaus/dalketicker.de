<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\SlotList;
use PHPUnit\Framework\TestCase;

final class SlotListTest extends TestCase
{
    /** The ruling's vertical lines: time, club, group, summer, winter. */
    private const EDGES = [10.0, 50.0, 150.0, 250.0, 300.0, 350.0];

    public function testRowsThatSayTheSameAreOneBookingThatEndsWhereTheNextSlotBegins(): void
    {
        $plan = SlotList::hallPlan($this->page([
            'Montag' => [
                ['16:00', 'TV Muster', 'Turnen', 'X', 'X'],
                ['17:00', 'TV Muster', 'Turnen', 'X', 'X'],
                ['18:00'],
                ['19:00', 'SC Beispiel', 'Yoga', 'X', ''],
                ['20:00'],
            ],
            'Dienstag' => [
                ['16:00', 'Offene Ganztagsschule', 'Musterschule', 'X', 'X'],
                ['17:00', 'Musterschule', 'Sport', 'X', 'X'],
                ['18:00', 'TV Muster', 'Judo', 'X', 'X'],
                ['19:00', 'TV Muster', 'Judo', 'X', 'X'],
            ],
            'Mittwoch' => [
                ['16:00', 'Tanzschule Muster', 'Ballett', 'X', 'X'],
                ['17:00'],
            ],
        ]), self::EDGES);

        self::assertSame(
            "## Belegung Turnhalle Musterschule\n\n"
            ."Montag 16:00–18:00 Uhr: Turnen, TV Muster\n"
            ."Montag 19:00–20:00 Uhr: Yoga, SC Beispiel, nur im Sommer\n"
            // The day's last slot lasts as long as the one before; the school's own hours are no offer.
            ."Dienstag 18:00–20:00 Uhr: Judo, TV Muster\n"
            .'Mittwoch 16:00–17:00 Uhr: Ballett, Tanzschule Muster',
            $plan,
        );
    }

    public function testAPageWithoutSuchAListIsLeftToTheOrdinaryReading(): void
    {
        self::assertNull(SlotList::hallPlan($this->page(['Montag' => [['16:00', 'TV Muster', 'Turnen', 'X', 'X']]]), self::EDGES));
        self::assertNull(SlotList::hallPlan($this->page([]), []));
    }

    /**
     * @param array<string, list<list<string>>> $days weekday => rows of [time, club, group, summer, winter]
     *
     * @return list<array{x1: float, y1: float, x2: float, y2: float, text: string}>
     */
    private function page(array $days): array
    {
        $y = 0.0;
        $words = $this->cell(10.0, $y, 'Belegung Turnhalle Musterschule');
        foreach ($days as $day => $rows) {
            array_push($words, ...$this->cell(10.0, $y += 12.0, $day));
            $y += 10.0;
            // Headings stand in the middle of their column, the cells below start at its left edge.
            foreach (['Zeit' => 18.0, 'Verein' => 85.0, 'Abteilung' => 180.0, 'Sommer' => 262.0, 'Winter' => 312.0] as $heading => $x) {
                array_push($words, ...$this->cell($x, $y, $heading));
            }
            foreach ($rows as $row) {
                $y += 10.0;
                foreach ($row as $column => $text) {
                    if ($text !== '') {
                        array_push($words, ...$this->cell(self::EDGES[$column] + 2.0, $y, $text));
                    }
                }
            }
        }

        return $words;
    }

    /** @return list<array{x1: float, y1: float, x2: float, y2: float, text: string}> */
    private function cell(float $x, float $y, string $text): array
    {
        $words = [];
        foreach (explode(' ', $text) as $word) {
            $width = mb_strlen($word) * 4.0;
            $words[] = ['x1' => $x, 'y1' => $y, 'x2' => $x + $width, 'y2' => $y + 6.0, 'text' => $word];
            $x += $width + 3.0;
        }

        return $words;
    }
}
