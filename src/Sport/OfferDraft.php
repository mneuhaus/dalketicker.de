<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * One weekly time of one group as read from a provider's page: "Tischtennis
 * Erwachsene, mittwochs 19:30 bis 22:00, Turnhalle Marienschule". A group that
 * meets twice a week is two drafts. These are the only fields that ever leave
 * the extraction; a page's names and phone numbers have no place to go.
 */
final class OfferDraft
{
    /** @var array<string, int> short German weekday => ISO day number */
    public const WEEKDAYS = ['mo' => 1, 'di' => 2, 'mi' => 3, 'do' => 4, 'fr' => 5, 'sa' => 6, 'so' => 7];

    /** @var array<string, array{0: int, 1: int}> audience => age span in years */
    public const AUDIENCES = ['kinder' => [0, 12], 'jugend' => [13, 17], 'erwachsene' => [18, 59], 'senioren' => [60, 120]];

    public const GENDERS = ['weiblich', 'maennlich', 'gemischt'];

    /**
     * @param int          $weekday   1 (Monday) to 7 (Sunday)
     * @param int          $start     minute of the day
     * @param int|null     $end       minute of the day, null when the page names none
     * @param list<string> $audiences keys of {@see self::AUDIENCES}; empty when the page does not say
     * @param string|null  $gender    one of {@see self::GENDERS}; null when the page does not say
     */
    public function __construct(
        public readonly string $sport,
        public readonly ?string $sportLabel,
        public readonly string $title,
        public readonly int $weekday,
        public readonly int $start,
        public readonly ?int $end,
        public readonly ?string $location,
        public readonly ?string $city,
        public readonly ?int $ageMin,
        public readonly ?int $ageMax,
        public readonly array $audiences,
        public readonly ?string $gender,
        public readonly bool $course,
        public readonly ?string $note,
        public readonly string $sourceUrl = '',
    ) {
    }

    /**
     * Whether the remark says the offer is over: a course that ran until a
     * date now past ("08.09.–08.12.2026"), or one of so many sessions from a
     * start date ("ab 10.09.2026, 8 Termine") whose last one lies behind.
     * Clubs leave such courses on their pages for months. A group that merely
     * names when it began ("ab 05.02.2025") is not over.
     */
    public static function remarkSaysEnded(?string $note, \DateTimeImmutable $today): bool
    {
        if ($note === null) {
            return false;
        }
        $date = '(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})(?!\d)';
        $day = static function (array $m, int $at) use ($today): ?\DateTimeImmutable {
            $year = (int) $m[$at + 2];
            $year += $year < 100 ? 2000 : 0;

            return checkdate((int) $m[$at + 1], (int) $m[$at], $year) ? $today->setDate($year, (int) $m[$at + 1], (int) $m[$at])->setTime(23, 59) : null;
        };

        // "… – 08.12.2026", "… bis 15.09.2026"
        if (preg_match_all('/(?:–|—|-|\bbis)\s*(?:zum\s+)?'.$date.'/u', $note, $ends, \PREG_SET_ORDER) > 0) {
            $last = null;
            foreach ($ends as $m) {
                $end = $day($m, 1);
                $last = $end !== null && ($last === null || $end > $last) ? $end : $last;
            }
            if ($last !== null) {
                return $last < $today;
            }
        }

        // "ab 10.09.2026, 8 Termine", "Start 05.11.2026, 7 Termine", "10 Einheiten ab 22.9.25"
        if (preg_match('/(\d{1,3})\s*(?:Kurstermine|Termine|Einheiten|Übungsabende|Abende|Wochen)\b/u', $note, $count) === 1
            && preg_match('/(?:\bab|\bStart|\bKursstart|\bBeginn|\bvom)\s*(?:dem\s+|am\s+)?'.$date.'/ui', $note, $m) === 1) {
            $start = $day($m, 1);

            // A week per session, and two more for the breaks a course takes.
            return $start !== null && $start->modify(sprintf('+%d days', ((int) $count[1] - 1) * 7 + 14)) < $today;
        }

        return false;
    }

    public function withSourceUrl(string $url): self
    {
        return new self(
            $this->sport, $this->sportLabel, $this->title, $this->weekday, $this->start, $this->end,
            $this->location, $this->city, $this->ageMin, $this->ageMax, $this->audiences,
            $this->gender, $this->course, $this->note, $url,
        );
    }

    /**
     * What makes two readings the same weekly time: group, day and start. The
     * sport is left out on purpose: whether "Fitness & Funktionsgymnastik" is
     * filed under fitness or gymnastics can differ between two readings of
     * the same page, and that must not look like one offer gone and one new.
     */
    public function identity(): string
    {
        return self::identityOf($this->title, $this->weekday, $this->start);
    }

    public static function identityOf(string $title, int $weekday, int $start): string
    {
        return self::titleKey($title).'|'.$weekday.'|'.$start;
    }

    /** The group name reduced to letters and digits, so "1. Herren" and "1.Herren " are one group. */
    public static function titleKey(string $title): string
    {
        $title = strtr(mb_strtolower($title), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);

        return preg_replace('/[^a-z0-9]+/', '', $title) ?? '';
    }

    /**
     * The audiences an age span covers. An open upper end ("ab 16") stops at
     * the adults, unless the offer starts at 50 or later. Without any age the
     * audiences the page states count.
     *
     * @param list<string> $stated
     *
     * @return list<string>
     */
    public static function audiencesFor(?int $ageMin, ?int $ageMax, array $stated): array
    {
        if ($ageMin === null && $ageMax === null) {
            return array_values(array_intersect(array_keys(self::AUDIENCES), $stated));
        }

        $from = $ageMin ?? 0;
        $to = $ageMax ?? ($from >= 50 ? 120 : 59);
        $audiences = [];
        foreach (self::AUDIENCES as $audience => [$low, $high]) {
            if ($from <= $high && $to >= $low) {
                $audiences[] = $audience;
            }
        }

        return $audiences;
    }
}
