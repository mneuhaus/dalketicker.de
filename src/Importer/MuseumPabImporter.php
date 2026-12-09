<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Importer for the Museum Peter August Boeckstiegel in Werther (Westf.),
 * https://www.museumpab.de (TYPO3).
 *
 * Two things are read:
 *
 * 1. The programme. The calendar page (/kunstvermittlung/kalender/) is an empty
 *    shell that a script fills from a JSON endpoint, so the endpoint is read
 *    directly. It returns a list of groups:
 *
 *      {"dates": [<unix ts of the day, midnight Europe/Berlin>, ...],
 *       "time": "<unix ts of the first start>", "endtime": <unix ts or 0>,
 *       "description": "<title>", "longdescription": "<html>",
 *       "category": ["Familien", ...], "url": ""}
 *
 *    A group with several dates is a series: every date is one event at the same
 *    time of day. The first paragraphs of `longdescription` are "//"-separated
 *    facts (price, age, registration contact, sometimes an external venue), the
 *    rest is prose.
 *
 * 2. The special exhibition (/das-museum-erleben/ausstellung/): an `<article>`
 *    with the title in `<h1>` and the run as "DD.MM.YYYY - DD.MM.YYYY" in the
 *    paragraph below. It becomes ONE all-day event spanning the run.
 *
 * Both parts are read completely before anything is returned, and an unreadable
 * part fails the run: the previous version scraped paragraphs from a page that
 * was later replaced, and kept reporting "OK, 0 gesehen". An empty programme
 * list is a valid answer; an exhibition page without an exhibition cannot be
 * told apart from changed markup and therefore counts as a failure.
 */
#[AutoconfigureTag('app.source_importer')]
final class MuseumPabImporter implements SourceImporter
{
    private const BASE = 'https://www.museumpab.de';
    private const CALENDAR_FEED = self::BASE.'/middelware/findDaysForMonthGrouped';
    private const CALENDAR_PAGE = self::BASE.'/kunstvermittlung/kalender/';
    private const EXHIBITION_PAGE = self::BASE.'/das-museum-erleben/ausstellung/';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const VENUE = 'Museum Peter August Böckstiegel';
    private const MAX_EVENTS = 500;
    private const MAX_DESCRIPTION = 500;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'museum_pab';
    }

    public function import(Source $source): iterable
    {
        $city = $source->getConfig()['city'] ?? 'Werther (Westf.)';
        $tz = new \DateTimeZone('Europe/Berlin');

        $events = [];
        foreach ([...$this->exhibitions($city, $tz), ...$this->programme($city, $tz)] as $event) {
            // The id is built from title + day, so two entries sharing both
            // would overwrite each other: the first one wins.
            $events[(string) $event->externalId] ??= $event;
            if (count($events) >= self::MAX_EVENTS) {
                break;
            }
        }

        return array_values($events);
    }

    /**
     * @return list<ImportedEvent>
     */
    private function programme(string $city, \DateTimeZone $tz): array
    {
        try {
            $groups = json_decode($this->fetch(self::CALENDAR_FEED), true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('%s did not return JSON: %s', self::CALENDAR_FEED, $e->getMessage()), 0, $e);
        }
        if (!is_array($groups) || !array_is_list($groups)) {
            throw new \RuntimeException(sprintf('%s did not return a list (format changed?).', self::CALENDAR_FEED));
        }

        $events = [];
        foreach ($groups as $group) {
            if (is_array($group)) {
                array_push($events, ...$this->groupEvents($group, $city, $tz));
            }
        }
        if ($groups !== [] && $events === []) {
            throw new \RuntimeException(sprintf('%s lists %d entries, none of them readable (format changed?).', self::CALENDAR_FEED, count($groups)));
        }

        return $events;
    }

    /**
     * One event per date of a group.
     *
     * @param array<mixed> $group
     *
     * @return list<ImportedEvent>
     */
    private function groupEvents(array $group, string $city, \DateTimeZone $tz): array
    {
        $title = is_string($group['description'] ?? null) ? $this->clean($group['description']) : '';
        $dates = $group['dates'] ?? null;
        if ($title === '' || !is_array($dates)) {
            return [];
        }

        $startTime = $this->timeOfDay($group['time'] ?? null, $tz);
        $endTime = $this->timeOfDay($group['endtime'] ?? null, $tz);
        $categories = array_values(array_filter(
            is_array($group['category'] ?? null) ? $group['category'] : [],
            static fn ($c) => is_string($c) && $c !== '',
        ));

        $longDescription = is_string($group['longdescription'] ?? null) ? $group['longdescription'] : '';
        [$facts, $description] = $this->splitLongDescription($longDescription);
        [$venue, $venueCity, $locationText] = $this->location($facts, $city);

        $url = is_string($group['url'] ?? null) ? trim($group['url']) : '';
        $sourceUrl = match (true) {
            str_starts_with($url, 'http') => $url,
            str_starts_with($url, '/') => self::BASE.$url,
            default => self::CALENDAR_PAGE,
        };

        $events = [];
        foreach ($dates as $timestamp) {
            if (!is_numeric($timestamp)) {
                continue;
            }
            $day = (new \DateTimeImmutable('@'.(int) $timestamp))->setTimezone($tz);
            $start = $this->at($day, $startTime ?? [0, 0], $tz);
            if ($start === null) {
                continue;
            }
            $end = $endTime !== null ? $this->at($day, $endTime, $tz) : null;

            $events[] = new ImportedEvent(
                title: $title,
                startsAt: $start,
                endsAt: $end !== null && $end > $start ? $end : null,
                allDay: $start->format('H:i') === '00:00',
                description: $description,
                venueName: $venue,
                city: $venueCity,
                locationText: $locationText,
                categorySlug: $this->mapCategory($title, $categories),
                sourceUrl: $sourceUrl,
                price: $this->price($facts),
                organizer: self::VENUE,
                externalId: $this->externalId($title, $start),
                raw: array_filter(['category' => $categories]),
            );
        }

        return $events;
    }

    /**
     * The exhibition(s) on the "current exhibition" page, one event each.
     *
     * @return list<ImportedEvent>
     */
    private function exhibitions(string $city, \DateTimeZone $tz): array
    {
        $crawler = new Crawler($this->fetch(self::EXHIBITION_PAGE));

        $events = [];
        foreach ($crawler->filter('article') as $node) {
            $article = new Crawler($node);
            $heading = $article->filter('h1');
            $title = $heading->count() > 0 ? $this->clean($heading->first()->text('')) : '';
            if ($title === '') {
                continue;
            }

            $run = null;
            $paragraphs = [];
            foreach ($article->filter('p') as $p) {
                $text = $this->text((new Crawler($p))->html());
                if ($run === null) {
                    // Everything above the run line is not part of the text.
                    $run = $this->run($text, $tz);
                    continue;
                }
                if ($text !== '') {
                    $paragraphs[] = $text;
                }
            }
            if ($run === null) {
                continue;
            }

            $events[] = new ImportedEvent(
                title: $title,
                startsAt: $run[0],
                endsAt: $run[1],
                allDay: true,
                description: $this->shorten($paragraphs[0] ?? ''),
                venueName: self::VENUE,
                city: $city,
                locationText: self::VENUE.', '.$city,
                categorySlug: 'kunst',
                sourceUrl: self::EXHIBITION_PAGE,
                organizer: self::VENUE,
                externalId: $this->externalId($title, $run[0]),
                raw: ['kind' => 'exhibition'],
            );
        }

        if ($events === []) {
            throw new \RuntimeException(sprintf('%s shows no exhibition with title and run (markup changed?).', self::EXHIBITION_PAGE));
        }

        return $events;
    }

    /**
     * "09.01.2027 - 25.04.2027" as [first day, last day], both at midnight.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}|null
     */
    private function run(string $text, \DateTimeZone $tz): ?array
    {
        if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})\s*[–—-]\s*(\d{1,2})\.(\d{1,2})\.(\d{4})/u', $text, $m) !== 1) {
            return null;
        }
        $start = SafeDate::create((int) $m[3], (int) $m[2], (int) $m[1], 0, 0, $tz);
        $end = SafeDate::create((int) $m[6], (int) $m[5], (int) $m[4], 0, 0, $tz);

        return $start !== null && $end !== null && $end >= $start ? [$start, $end] : null;
    }

    /**
     * Hour and minute of a unix timestamp in local time; null when unset.
     *
     * @return array{int, int}|null
     */
    private function timeOfDay(mixed $timestamp, \DateTimeZone $tz): ?array
    {
        if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
            return null;
        }
        $time = (new \DateTimeImmutable('@'.(int) $timestamp))->setTimezone($tz);

        return [(int) $time->format('G'), (int) $time->format('i')];
    }

    /**
     * A day combined with a time of day. Built from calendar fields rather than
     * by adding seconds, so a series keeps its time across a DST switch.
     *
     * @param array{int, int} $time
     */
    private function at(\DateTimeImmutable $day, array $time, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        return SafeDate::create((int) $day->format('Y'), (int) $day->format('n'), (int) $day->format('j'), $time[0], $time[1], $tz);
    }

    /**
     * Split the long description into its "//" facts and the prose.
     *
     * Paragraphs with "//" are fact lines (they also carry the registration
     * contact and the names of the guides); these never reach the description.
     * Prose paragraphs that mention an e-mail address or a phone number are
     * dropped as well.
     *
     * @return array{list<string>, ?string}
     */
    private function splitLongDescription(string $html): array
    {
        $facts = [];
        $prose = [];
        foreach (preg_split('#</p>#i', $html) ?: [] as $paragraph) {
            // A line break separates two facts, but is only a space in prose.
            $isFacts = str_contains($paragraph, '//');
            $text = $this->text($paragraph, $isFacts ? ' // ' : ' ');
            if ($text === '') {
                continue;
            }
            if ($isFacts) {
                foreach (explode('//', $text) as $fact) {
                    if (($fact = trim($fact)) !== '') {
                        $facts[] = $fact;
                    }
                }
                continue;
            }
            if (!$this->hasContactData($text)) {
                $prose[] = $text;
            }
        }

        return [$facts, $this->shorten(implode(' ', $prose))];
    }

    private function hasContactData(string $text): bool
    {
        return preg_match('/[\w.+-]+@[\w-]+\.[\w.-]+|\b0\d{2,5}[\s.\/-]?\d{3,}/u', $text) === 1;
    }

    /**
     * Venue, city and location line. Most events take place in the museum; an
     * external one says so in a "Veranstaltungsort: NAME, STREET, ZIP CITY" fact.
     *
     * @param list<string> $facts
     *
     * @return array{string, string, string}
     */
    private function location(array $facts, string $city): array
    {
        foreach ($facts as $fact) {
            if (preg_match('/^Veranstaltungsort:\s*(.+)$/u', $fact, $m) !== 1) {
                continue;
            }
            $parts = array_map('trim', explode(',', $m[1]));
            if (preg_match('/\b\d{5}\s+(.+)$/u', $m[1], $zipCity) === 1 && $parts[0] !== '') {
                return [$parts[0], trim($zipCity[1]), implode(', ', $parts)];
            }
        }

        return [self::VENUE, $city, self::VENUE.', '.$city];
    }

    /** @param list<string> $facts */
    private function price(array $facts): ?string
    {
        foreach ($facts as $fact) {
            if (preg_match('/\bEuro\b|€|Eintritt/u', $fact) === 1 && !$this->hasContactData($fact)) {
                return $fact;
            }
        }

        return null;
    }

    /** @param list<string> $categories */
    private function mapCategory(string $title, array $categories): string
    {
        $audience = mb_strtolower(implode(' ', $categories));
        $haystack = mb_strtolower($title).' '.$audience;

        return match (true) {
            str_contains($audience, 'familie'),
            str_contains($audience, 'kinder'),
            str_contains($haystack, 'familie') => 'familie',

            str_contains($haystack, 'konzert') => 'musik',

            str_contains($haystack, 'workshop'),
            str_contains($haystack, 'führung'),
            str_contains($haystack, 'vortrag'),
            str_contains($haystack, 'seminar'),
            str_contains($haystack, 'kurs') => 'bildung',

            default => 'kunst',
        };
    }

    private function externalId(string $title, \DateTimeImmutable $start): string
    {
        return 'museum_pab:'.substr(sha1(ImportedEvent::normalizeTitle($title).$start->format('Y-m-d')), 0, 16);
    }

    private function shorten(string $text): ?string
    {
        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > self::MAX_DESCRIPTION ? mb_substr($text, 0, self::MAX_DESCRIPTION - 3).'...' : $text;
    }

    /** Fetch a URL or throw, so a dead source surfaces as a failed run. */
    private function fetch(string $url): string
    {
        try {
            $response = $this->http->request('GET', $url, [
                'headers' => ['User-Agent' => self::USER_AGENT],
                'timeout' => 20,
            ]);
            $status = $response->getStatusCode();
            $content = $status < 400 ? $response->getContent() : null;
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf('Fetching %s failed: %s', $url, $e->getMessage()), 0, $e);
        }
        if ($content === null) {
            throw new \RuntimeException(sprintf('Fetching %s failed: HTTP %d', $url, $status));
        }

        return $content;
    }

    /** Plain text of an HTML fragment, with line breaks turned into $break. */
    private function text(string $html, string $break = ' '): string
    {
        return $this->clean(strip_tags(preg_replace('#<br\s*/?>#i', $break, $html) ?? $html));
    }

    private function clean(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        $value = str_replace("\u{00a0}", ' ', $value);

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
