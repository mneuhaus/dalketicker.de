<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * Reads a hall plan that is written as a list of time slots: under each
 * weekday a table with one row per slot ("17:00"), and in the row who has the
 * hall then: club and group, for one hall or for several side by side. A
 * booking of two hours is two rows saying the same, and a free slot is a row
 * with nothing in it.
 *
 * Read as running text, every row looks like a group of its own, and the
 * columns run into each other. Here the words are sorted into the columns the
 * table's ruling draws, and the rows are put back together: what stands in the same column in consecutive
 * slots is one booking, and it ends where the next slot begins. One booking
 * per line comes out: "Freitag 14:30–18:00 Uhr: Mutter-Kind-Turnen, FC
 * Musterdorf".
 */
final class SlotList
{
    private const DAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

    /** Bookings that are no offer to anyone: the school's own lessons and its day care. */
    private const SCHOOL_USE = '/(?:grund|haupt|real|gesamt|sekundar|förder|berufs|ganztags)sch\w{0,3}le|gymnasium|kindergarten|\bkita\b|\bogg?s\b|ganztag|schulsport|schul-?\s?ag\b/iu';

    /**
     * The plan as one booking per line, under the plan's own title; null when
     * the page is no such list.
     *
     * @param list<array{x1: float, y1: float, x2: float, y2: float, text: string}> $words the page's words with their boxes, in points from the top left
     * @param list<float>                                                         $edges the vertical lines of the table's ruling, left to right
     */
    public static function hallPlan(array $words, array $edges): ?string
    {
        if (\count($edges) < 4) {
            return null;
        }
        $column = static function (array $word) use ($edges): ?int {
            $centre = ($word['x1'] + $word['x2']) / 2;
            for ($i = 0, $n = \count($edges) - 1; $i < $n; ++$i) {
                if ($centre >= $edges[$i] && $centre < $edges[$i + 1]) {
                    return $i;
                }
            }

            return null;
        };
        $title = '';
        $day = null;
        $columns = [];
        /** @var array<string, list<array{time: int, cells: array<int, string>}>> $rows */
        $rows = [];
        /** @var array<string, array<int, string>> $layout what each column of a day's table holds */
        $layout = [];
        $hallCount = 1;

        foreach (self::textLines($words) as $i => $line) {
            $text = implode(' ', array_column($line, 'text'));
            if (\in_array($text, self::DAYS, true)) {
                $day = $text;
                $columns = [];
                continue;
            }
            if ($day === null) {
                $title = $i === 0 ? $text : $title;
                continue;
            }
            $names = array_column($line, 'text');
            if (\in_array('Verein', $names, true) && \in_array('Abteilung', $names, true)) {
                $columns = [];
                foreach ($line as $word) {
                    $at = $column($word);
                    if ($at !== null && \in_array($word['text'], ['Verein', 'Abteilung', 'Sommer', 'Winter'], true)) {
                        $columns[$at] = $word['text'];
                    }
                }
                $layout[$day] = $columns;
                $hallCount = max($hallCount, \count(array_keys($columns, 'Verein', true)));
                continue;
            }
            if ($columns === [] || preg_match('/^(\d{1,2})[:.](\d{2})$/', $line[0]['text'], $m) !== 1) {
                continue;
            }
            $cells = [];
            foreach (\array_slice($line, 1) as $word) {
                $at = $column($word);
                if ($at !== null && isset($columns[$at])) {
                    $cells[$at] = trim(($cells[$at] ?? '').' '.$word['text']);
                }
            }
            $rows[$day][] = ['time' => (int) $m[1] * 60 + (int) $m[2], 'cells' => $cells];
        }

        // day|from|until|what => the halls it is in
        $bookings = [];
        foreach ($rows as $day => $slots) {
            $kinds = $layout[$day] ?? [];
            $halls = array_keys($kinds, 'Verein', true);
            $summer = array_search('Sommer', $kinds, true);
            $winter = array_search('Winter', $kinds, true);
            // The day's last slot is taken to last as long as the one before it.
            $times = array_column($slots, 'time');
            $close = \count($times) > 1 ? 2 * $times[\count($times) - 1] - $times[\count($times) - 2] : null;
            foreach ($halls as $number => $clubColumn) {
                $open = null;
                foreach ([...$slots, null] as $slot) {
                    $club = $slot['cells'][$clubColumn] ?? '';
                    $group = ($kinds[$clubColumn + 1] ?? '') === 'Abteilung' ? ($slot['cells'][$clubColumn + 1] ?? '') : '';
                    $season = $slot === null || $summer === false || $winter === false ? ''
                        : match ([($slot['cells'][$summer] ?? '') !== '', ($slot['cells'][$winter] ?? '') !== '']) {
                            [true, false] => 'nur im Sommer',
                            [false, true] => 'nur im Winter',
                            default => '',
                        };
                    $same = $open !== null && $slot !== null && [$club, $group, $season] === [$open['club'], $open['group'], $open['season']];
                    if ($open !== null && !$same) {
                        $what = self::what($open);
                        if ($what !== null) {
                            $until = $slot['time'] ?? $close;
                            $when = $day.' '.self::clock($open['from']).($until !== null && $until > $open['from'] ? '–'.self::clock($until) : '').' Uhr';
                            $bookings[$when.': '.$what][] = $number + 1;
                        }
                        $open = null;
                    }
                    if ($open === null && $slot !== null && $club.$group !== '') {
                        $open = ['from' => $slot['time'], 'club' => $club, 'group' => $group, 'season' => $season];
                    }
                }
            }
        }
        if (\count($rows) < 3 || \count($bookings) < 3) {
            return null;
        }

        $lines = [];
        foreach ($bookings as $booking => $in) {
            // Worth saying only where a group has part of several halls.
            $lines[] = $booking.(\count($in) < $hallCount ? ', Halle '.implode('+', $in) : '');
        }

        return ($title !== '' ? '## '.$title."\n\n" : '').implode("\n", $lines);
    }

    /**
     * What a booking is, "group, club, season"; null for what is no offer to
     * anyone or names someone's contact.
     *
     * @param array{from: int, club: string, group: string, season: string} $booking
     */
    private static function what(array $booking): ?string
    {
        $what = implode(', ', array_filter([$booking['group'], $booking['club']]));
        if (preg_match(self::SCHOOL_USE, $what) === 1
            // The hall's own school ("Michaelschule"), but not a dance or ball school that rents it.
            || preg_match('/(?<!tanz)(?<!ball)(?<!musik)(?<!hoch)(?<!schwimm)schule$/iu', $booking['club']) === 1
            || PageText::containsContactData($what)) {
            return null;
        }

        return implode(', ', array_filter([$what, $booking['season']]));
    }

    /**
     * The words as lines of text, top to bottom, each from the left.
     *
     * @param list<array{x1: float, y1: float, x2: float, y2: float, text: string}> $words
     *
     * @return list<non-empty-list<array{x1: float, y1: float, x2: float, y2: float, text: string}>>
     */
    private static function textLines(array $words): array
    {
        usort($words, static fn (array $a, array $b): int => $a['y1'] <=> $b['y1']);
        $lines = [];
        $top = null;
        foreach ($words as $word) {
            if ($top === null || $word['y1'] - $top > 3.0) {
                $lines[] = [];
                $top = $word['y1'];
            }
            $lines[\count($lines) - 1][] = $word;
        }
        foreach ($lines as $i => $line) {
            usort($line, static fn (array $a, array $b): int => $a['x1'] <=> $b['x1']);
            $lines[$i] = $line;
        }

        return $lines;
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }
}
