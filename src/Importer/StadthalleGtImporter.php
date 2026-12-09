<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Bespoke importer for the Stadthalle Gütersloh (TYPO3 "events" extension).
 *
 * The site exposes no ICS/RSS/JSON-LD. The full programme is one unpaginated
 * list at /erleben/programm/; the home page only teases the next handful of
 * dates and links to that list ("Zum gesamten Programm"). Until the relaunch
 * the home page carried an AJAX "Mehr Termine" chain instead, which is gone.
 *
 * Each list row is a `div.teaser` with (same theme as theater-gt.de):
 *   - `.teaser-detail-date .date` with "Donnerstag, 21. Januar" (no year; a
 *     date range adds a second `.date` for the last day),
 *   - `.event-time` with "20.00", `.event-locations` with the room,
 *   - `.teaser-detail h2` with the title, wrapped in `/veranstaltung/<slug>/`.
 * A series shows up as one teaser per date, all pointing at the same slug.
 *
 * For accurate data we visit each /veranstaltung/<slug> detail page, which
 * carries the full date ("21. Oktober 2026"), time ("20.00 Uhr"), room, price,
 * organizer and a per-occurrence list (div.event-date-block) for series. The
 * list teasers only serve as a fallback when a detail page cannot be read.
 *
 * The per-event hero image is taken from the detail page's og:image meta tag
 * (already loaded while parsing, so no extra requests) and hotlinked as-is.
 * sourceUrl always points at the detail page.
 *
 * A list without a single readable event is treated as a failure, so a markup
 * change surfaces as a failed run instead of "OK, 0 gesehen".
 */
#[AutoconfigureTag('app.source_importer')]
final class StadthalleGtImporter implements SourceImporter
{
    private const BASE = 'https://www.stadthalle-gt.de';
    /**
     * The full programme. Hardcoded on purpose: the source record points at the
     * home page, which only teases the next few dates.
     */
    private const PROGRAMME = self::BASE . '/erleben/programm/';
    private const UA = 'Dalketicker/1.0 (+https://dalketicker.de)';

    /** German month name => month number (full + common abbreviations). */
    private const MONTHS = [
        'jan' => 1, 'januar' => 1,
        'feb' => 2, 'februar' => 2,
        'mär' => 3, 'maerz' => 3, 'märz' => 3, 'mrz' => 3,
        'apr' => 4, 'april' => 4,
        'mai' => 5,
        'jun' => 6, 'juni' => 6,
        'jul' => 7, 'juli' => 7,
        'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'okt' => 10, 'oktober' => 10,
        'nov' => 11, 'november' => 11,
        'dez' => 12, 'dezember' => 12,
    ];

    /** TYPO3 category slug => Dalketicker category slug. */
    private const CATEGORY_MAP = [
        'konzert' => 'musik',
        'musical' => 'musik',
        'musiktheater' => 'buehne',
        'comedy' => 'buehne',
        'kabarett' => 'buehne',
        'show' => 'buehne',
        'theater' => 'buehne',
        'lesung' => 'buehne',
        'vortrag' => 'bildung',
        'kinder' => 'familie',
        'familie' => 'familie',
        'ausstellung' => 'kunst',
        'kunst' => 'kunst',
    ];

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'stadthalle_gt';
    }

    public function import(Source $source): iterable
    {
        $config = $source->getConfig();
        $city = $config['city'] ?? 'Gütersloh';
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('now', $tz);

        // A dead list page throws here and fails the run.
        $teasers = $this->collectTeasers($this->fetch(self::PROGRAMME), $tz, $now);

        $seen = [];
        foreach ($teasers as $slug => $rows) {
            try {
                $events = $this->parseDetail($slug, $city, $tz);
            } catch (\Throwable) {
                $events = [];
            }

            if ($events === []) {
                // Detail page unreachable/unparseable: emit minimal events from
                // the list teasers so the occurrences are not silently lost.
                foreach ($rows as $row) {
                    $fallback = $this->buildFromList($slug, $row, $city);
                    if ($fallback !== null) {
                        $events[] = $fallback;
                    }
                }
            }

            foreach ($events as $event) {
                $key = $event->externalId ?? $event->dedupKey();
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                yield $event;
            }
        }

        if ($seen === []) {
            throw new \RuntimeException(sprintf('%s lists no readable event (markup changed?).', self::PROGRAMME));
        }
    }

    /**
     * Reads the programme list into a map of detail slug => its teaser rows
     * (one per listed date), in page order.
     *
     * The list dates carry no year. The list is sorted ascending by start, so
     * the first date is anchored to the year that puts it closest to today (a
     * running exhibition may have started last year) and every later month
     * rollback means the next calendar year.
     *
     * @return array<string, list<array{start: ?\DateTimeImmutable, allDay: bool, title: ?string, room: ?string, rawDate: ?string}>>
     */
    private function collectTeasers(string $html, \DateTimeZone $tz, \DateTimeImmutable $now): array
    {
        $teasers = [];
        $year = null;
        $prevMonth = null;

        foreach ((new Crawler($html))->filter('div.teaser') as $node) {
            $teaser = new Crawler($node);

            $link = $teaser->filter('a[href*="/veranstaltung/"]');
            $slug = $link->count() ? $this->slugFromHref($link->first()->attr('href') ?? '') : null;
            if ($slug === null) {
                continue;
            }

            $rawDate = $this->firstText($teaser, '.teaser-detail-date .date');
            $start = null;
            $allDay = true;
            if ($rawDate !== null && preg_match('/(\d{1,2})\.\s*(\p{L}+)/u', $rawDate, $m)) {
                $day = (int) $m[1];
                $month = $this->monthNumber($m[2]);
                if ($month !== null) {
                    if ($year === null) {
                        $year = $this->closestYear($month, $day, $tz, $now);
                    } elseif ($month < $prevMonth) {
                        ++$year;
                    }
                    $prevMonth = $month;

                    $hour = 0;
                    $minute = 0;
                    $time = $this->firstText($teaser, '.event-time');
                    if ($time !== null && preg_match('/(\d{1,2})[.:](\d{2})/', $time, $tm)) {
                        [$hour, $minute, $allDay] = [(int) $tm[1], (int) $tm[2], false];
                    }
                    $start = SafeDate::create($year, $month, $day, $hour, $minute, $tz);
                }
            }

            $teasers[$slug][] = [
                'start' => $start,
                'allDay' => $allDay,
                'title' => $this->firstText($teaser, '.teaser-detail h2'),
                'room' => $this->firstText($teaser, '.event-locations'),
                'rawDate' => $rawDate,
            ];
        }

        return $teasers;
    }

    /** Year (last, this or next) that puts the given day closest to today. */
    private function closestYear(int $month, int $day, \DateTimeZone $tz, \DateTimeImmutable $now): int
    {
        $thisYear = (int) $now->format('Y');
        $best = $thisYear;
        $bestDistance = null;
        foreach ([$thisYear - 1, $thisYear, $thisYear + 1] as $candidate) {
            $date = SafeDate::create($candidate, $month, $day, 0, 0, $tz);
            if ($date === null) {
                continue;
            }
            $distance = abs($date->getTimestamp() - $now->getTimestamp());
            if ($bestDistance === null || $distance < $bestDistance) {
                [$best, $bestDistance] = [$candidate, $distance];
            }
        }

        return $best;
    }

    /**
     * Parses a detail page into one ImportedEvent per occurrence.
     *
     * @return list<ImportedEvent>
     */
    private function parseDetail(string $slug, string $city, \DateTimeZone $tz): array
    {
        $url = self::BASE . '/veranstaltung/' . $slug;
        $html = $this->tryFetch($url);
        if ($html === null) {
            return [];
        }

        $crawler = new Crawler($html);

        $title = $this->firstText($crawler, 'h1');
        if ($title === null || $title === '') {
            return [];
        }

        $subtitle = $this->firstText($crawler, '.main-title-subtitle');
        $cancelled = stripos($html, 'ABGESAGT') !== false;

        $categorySlug = null;
        $catNode = $crawler->filter('.event-categories a');
        if ($catNode->count()) {
            $catHref = $catNode->first()->attr('href') ?? '';
            if (preg_match('#/kategorie/([a-z0-9-]+)#', $catHref, $m)) {
                $categorySlug = self::CATEGORY_MAP[$m[1]] ?? null;
            }
        }

        $description = $this->metaDescription($crawler);
        $imageUrl = $this->ogImage($crawler);

        // Venue: room head + venue name ("Großer Saal" / "Stadthalle").
        $room = $this->firstText($crawler, '.event-location-head');
        $venueName = $room !== null && $room !== '' ? 'Stadthalle Gütersloh – ' . $room : 'Stadthalle Gütersloh';

        $organizer = null;
        $orgNode = $crawler->filter('.event-organizer span:not(.event-organizer-head)');
        if ($orgNode->count()) {
            $organizer = trim($orgNode->first()->text('')) ?: null;
        }

        $events = [];
        $blocks = $crawler->filter('.event-date-block');
        $occurrence = 0;
        $blocks->each(function (Crawler $block) use (
            &$events,
            &$occurrence,
            $slug,
            $url,
            $title,
            $subtitle,
            $description,
            $imageUrl,
            $venueName,
            $city,
            $organizer,
            $categorySlug,
            $cancelled,
            $tz,
        ): void {
            // A single date block carries one h3; a date range ("23. Januar
            // 2026 — 10. Juni 2026") splits the start and end over two h3s.
            $h3 = $block->filter('h3');
            $dateText = $h3->count() ? trim($h3->first()->text('')) : null;
            $start = $this->parseFullDate($dateText, $tz);
            if ($start === null) {
                return;
            }
            $end = null;
            if ($h3->count() > 1) {
                $end = $this->parseFullDate(trim($h3->eq(1)->text('')), $tz);
            }

            $time = null;
            $price = null;
            $block->filter('span')->each(function (Crawler $span) use (&$time, &$price): void {
                $text = trim($span->text(''));
                if ($text === '') {
                    return;
                }
                if ($time === null && preg_match('/(\d{1,2})[:.](\d{2})\s*Uhr/u', $text, $m)) {
                    $time = [(int) $m[1], (int) $m[2]];
                } elseif ($price === null && str_contains($text, '€')) {
                    $price = trim($text);
                }
            });

            $allDay = $time === null;
            if ($time !== null) {
                $start = $start->setTime($time[0], $time[1]);
            }
            // For a multi-day range without a known end time, keep the end on
            // the last day at end-of-day so the occurrence spans the period.
            if ($end !== null) {
                $end = $time !== null ? $end->setTime($time[0], $time[1]) : $end->setTime(23, 59);
            }

            ++$occurrence;

            $events[] = new ImportedEvent(
                title: $this->composeTitle($title, $subtitle, $cancelled),
                startsAt: $start,
                endsAt: $end,
                allDay: $allDay,
                description: $description,
                venueName: $venueName,
                city: $city,
                locationText: $venueName,
                categorySlug: $categorySlug,
                sourceUrl: $url,
                imageUrl: $imageUrl,
                price: $price,
                organizer: $organizer,
                externalId: 'stadthalle_gt:' . $slug . ':' . $start->format('Y-m-d-Hi'),
                raw: [
                    'slug' => $slug,
                    'occurrence' => $occurrence,
                    'rawDate' => $dateText,
                    'cancelled' => $cancelled,
                ],
            );
        });

        return $events;
    }

    /**
     * Fallback event built purely from a list teaser when the detail page is
     * unavailable. With a known time the external id matches the one the
     * detail page would produce, so a temporary outage creates no duplicate.
     *
     * @param array{start: ?\DateTimeImmutable, allDay: bool, title: ?string, room: ?string, rawDate: ?string} $row
     */
    private function buildFromList(string $slug, array $row, string $city): ?ImportedEvent
    {
        $start = $row['start'];
        if ($start === null) {
            return null;
        }
        $venueName = $row['room'] !== null ? 'Stadthalle Gütersloh – ' . $row['room'] : 'Stadthalle Gütersloh';

        return new ImportedEvent(
            title: $row['title'] ?? ucwords(str_replace(['-', '/'], ' ', $slug)),
            startsAt: $start,
            allDay: $row['allDay'],
            description: null,
            venueName: $venueName,
            city: $city,
            locationText: $venueName,
            categorySlug: null,
            sourceUrl: self::BASE . '/veranstaltung/' . $slug,
            imageUrl: null,
            externalId: 'stadthalle_gt:' . $slug . ':' . $start->format($row['allDay'] ? 'Y-m-d' : 'Y-m-d-Hi'),
            raw: ['slug' => $slug, 'rawDate' => $row['rawDate'], 'fallback' => true],
        );
    }

    private function composeTitle(string $title, ?string $subtitle, bool $cancelled): string
    {
        $full = $title;
        if ($subtitle !== null && $subtitle !== '' && stripos($subtitle, $title) === false) {
            $full .= ': ' . $subtitle;
        }
        if ($cancelled && stripos($full, 'abgesagt') === false) {
            $full .= ' (ABGESAGT)';
        }

        return $full;
    }

    /** Parses a full German date like "21. Oktober 2026" (time set later). */
    private function parseFullDate(?string $text, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if ($text === null) {
            return null;
        }
        if (!preg_match('/(\d{1,2})\.\s*([A-Za-zÄÖÜäöü]+)\s+(\d{4})/u', $text, $m)) {
            return null;
        }
        $month = $this->monthNumber($m[2]);
        if ($month === null) {
            return null;
        }

        return SafeDate::create((int) $m[3], $month, (int) $m[1], 0, 0, $tz);
    }

    private function monthNumber(string $name): ?int
    {
        $key = mb_strtolower(trim($name), 'UTF-8');
        $key = rtrim($key, '.');
        if (isset(self::MONTHS[$key])) {
            return self::MONTHS[$key];
        }
        // Try a 3-letter abbreviation of a full name.
        $abbr = mb_substr($key, 0, 3, 'UTF-8');

        return self::MONTHS[$abbr] ?? null;
    }

    private function metaDescription(Crawler $crawler): ?string
    {
        foreach (['meta[name="description"]', 'meta[property="og:description"]'] as $sel) {
            $node = $crawler->filter($sel);
            if ($node->count()) {
                $content = trim($node->first()->attr('content') ?? '');
                if ($content !== '') {
                    return mb_substr($content, 0, 500);
                }
            }
        }

        return null;
    }

    /**
     * Returns the absolute og:image URL of a detail page (hotlinked, not
     * downloaded), or null when none is present. The source occasionally emits
     * a doubled slash after the host ("…de//fileadmin/…"), which we collapse.
     */
    private function ogImage(Crawler $crawler): ?string
    {
        foreach (['meta[property="og:image"]', 'meta[name="twitter:image"]'] as $sel) {
            $node = $crawler->filter($sel);
            if (!$node->count()) {
                continue;
            }
            $content = trim($node->first()->attr('content') ?? '');
            if ($content === '') {
                continue;
            }
            $url = $this->absolute($content);
            // Collapse a stray double slash in the path (but keep "https://").
            $url = preg_replace('#([^:])//+#', '$1/', $url) ?? $url;

            return $url;
        }

        return null;
    }

    private function firstText(Crawler $crawler, string $selector): ?string
    {
        $node = $crawler->filter($selector);
        if (!$node->count()) {
            return null;
        }

        return trim($node->first()->text('')) ?: null;
    }

    /** Detail slug of a link; may itself contain a slash (".../tribute-to-ab/cd/"). */
    private function slugFromHref(string $href): ?string
    {
        if (preg_match('#/veranstaltung/([a-z0-9/-]+)#', $href, $m)) {
            return trim($m[1], '/') ?: null;
        }

        return null;
    }

    private function absolute(string $href): string
    {
        $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
        if (str_starts_with($href, 'http')) {
            return $href;
        }

        return self::BASE . '/' . ltrim($href, '/');
    }

    /** Fetch a URL or throw, so a dead source surfaces as a failed run. */
    private function fetch(string $url): string
    {
        try {
            $response = $this->http->request('GET', $url, [
                'headers' => ['User-Agent' => self::UA],
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
            $content = $status < 400 ? $response->getContent(false) : null;
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf('Fetching %s failed: %s', $url, $e->getMessage()), 0, $e);
        }
        if ($content === null) {
            throw new \RuntimeException(sprintf('Fetching %s failed: HTTP %d', $url, $status));
        }

        return $content;
    }

    /** Tolerant variant for detail pages: one broken page must not kill the run. */
    private function tryFetch(string $url): ?string
    {
        try {
            return $this->fetch($url);
        } catch (\RuntimeException) {
            return null;
        }
    }
}
