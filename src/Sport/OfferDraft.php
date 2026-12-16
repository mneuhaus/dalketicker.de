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
