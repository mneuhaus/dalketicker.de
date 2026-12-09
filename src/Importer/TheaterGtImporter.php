<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Bespoke HTML scraper for the Theater Gütersloh playbill at
 * https://www.theater-gt.de/spielplan (TYPO3 site, no ICS/RSS/JSON-LD feed).
 *
 * Each event row is a `.teaser` block carrying (markup since the relaunch in
 * September 2026):
 *   - `.teaser-detail-date .date` with "Donnerstag, 10. Dezember" — no year, so
 *     the year is derived from the current date and the chronological ordering
 *     of the list (the playbill is sorted ascending, so a month rollback means
 *     the next calendar year).
 *   - `.event-time` with a "HH.MM" time (dot separator).
 *   - `.event-locations` with the venue (Studiobühne, Theatersaal, ...).
 *   - `.teaser-detail h2` with the title, wrapped in `/veranstaltung/<slug>`.
 *   - `.teaser-image img` with a processed thumbnail (relative `/fileadmin/...`).
 *
 * The list no longer names a rubric per event, so everything starts as "buehne"
 * and the nightly categorizer refines it. The processed thumbnail is hotlinked
 * as-is; sourceUrl points at the detail page.
 *
 * A page without a single readable event is treated as a failure: the old
 * markup vanished unnoticed once and the run kept reporting "OK, 0 gesehen".
 */
#[AutoconfigureTag('app.source_importer')]
final class TheaterGtImporter implements SourceImporter
{
    private const BASE = 'https://www.theater-gt.de';
    private const DEFAULT_LIST = self::BASE.'/spielplan';

    /** First three letters of the German month names the site renders. */
    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mär' => 3, 'mrz' => 3, 'apr' => 4,
        'mai' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10,
        'nov' => 11, 'dez' => 12,
    ];

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'theater_gt';
    }

    public function import(Source $source): iterable
    {
        $url = $source->getUrl() ?: self::DEFAULT_LIST;
        $config = $source->getConfig();
        $city = $config['city'] ?? 'Gütersloh';

        $html = $this->http->request('GET', $url, [
            'headers' => ['User-Agent' => 'Dalketicker/1.0 (+https://dalketicker.de)'],
            'timeout' => 30,
        ])->getContent();

        $crawler = new Crawler($html);

        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('now', $tz);
        $year = (int) $now->format('Y');
        $prevMonth = (int) $now->format('n');

        $found = 0;

        foreach ($crawler->filter('div.teaser') as $node) {
            $teaser = new Crawler($node);

            $dateRaw = $this->text($teaser, '.teaser-detail-date .date');
            // "Donnerstag, 10. Dezember"
            if ($dateRaw === null || preg_match('/(\d{1,2})\.\s*(\p{L}+)/u', $dateRaw, $dm) !== 1) {
                continue;
            }

            $dayNum = (int) $dm[1];
            $month = self::MONTHS[mb_substr(mb_strtolower($dm[2]), 0, 3)] ?? null;
            if ($dayNum < 1 || $month === null) {
                continue;
            }

            // The playbill is sorted ascending; a month going backwards means we
            // crossed into the next calendar year.
            if ($month < $prevMonth) {
                ++$year;
            }
            $prevMonth = $month;

            // closest() throws on an empty node list, so a title-less teaser
            // (promo/notice block) must be skipped instead of killing the run.
            $heading = $teaser->filter('.teaser-detail h2');
            $titleLink = $heading->count() > 0 ? $heading->closest('a') : null;
            $title = $this->text($teaser, '.teaser-detail h2');
            if ($title === null || $title === '') {
                continue;
            }

            $href = $titleLink !== null && $titleLink->count() > 0 ? $titleLink->attr('href') : null;
            $sourceUrl = $this->absolute($href);

            $time = $this->text($teaser, '.event-time');
            $start = $this->buildStart($year, $month, $dayNum, $time, $tz);
            if ($start === null) {
                continue;
            }

            // One play slug appears on several dates, so qualify the external id
            // with the date+time to keep each performance a distinct event.
            $externalId = $this->externalIdFrom($href, $start);

            $venue = $this->text($teaser, '.event-locations');
            $imageUrl = $this->absolute($this->attr($teaser, '.teaser-image img', 'src'));
            ++$found;

            yield new ImportedEvent(
                title: $title,
                startsAt: $start,
                allDay: false,
                venueName: $venue,
                city: $city,
                locationText: $venue,
                categorySlug: 'buehne',
                sourceUrl: $sourceUrl,
                imageUrl: $imageUrl,
                organizer: 'Theater Gütersloh',
                externalId: $externalId,
                raw: array_filter([
                    'date' => $dateRaw,
                    'time' => $time,
                    'venue' => $venue,
                    'href' => $href,
                ], static fn ($v) => $v !== null && $v !== ''),
            );
        }

        if ($found === 0) {
            throw new \RuntimeException(sprintf('%s lists no readable event (markup changed?).', $url));
        }
    }

    private function buildStart(int $year, int $month, int $day, ?string $time, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $hour = 0;
        $minute = 0;
        if ($time !== null && preg_match('/(\d{1,2})[.:](\d{2})/', $time, $m)) {
            $hour = (int) $m[1];
            $minute = (int) $m[2];
        }

        $date = \DateTimeImmutable::createFromFormat(
            'Y-n-j H:i',
            sprintf('%d-%d-%d %d:%02d', $year, $month, $day, $hour, $minute),
            $tz,
        );

        return $date ?: null;
    }

    private function externalIdFrom(?string $href, \DateTimeImmutable $start): ?string
    {
        if ($href === null) {
            return null;
        }
        if (preg_match('#/veranstaltung/([a-z0-9-]+)#i', $href, $m)) {
            return 'theater_gt:'.$m[1].':'.$start->format('Y-m-d-Hi');
        }

        return null;
    }

    private function absolute(?string $href): ?string
    {
        if ($href === null || $href === '') {
            return null;
        }
        if (str_starts_with($href, 'http')) {
            return $href;
        }

        return self::BASE.'/'.ltrim($href, '/');
    }

    private function text(Crawler $node, string $selector): ?string
    {
        $sub = $node->filter($selector);
        if ($sub->count() === 0) {
            return null;
        }
        $text = trim($sub->first()->text(''));

        return $text !== '' ? $text : null;
    }

    private function attr(Crawler $node, string $selector, string $attr): ?string
    {
        $sub = $node->filter($selector);
        if ($sub->count() === 0) {
            return null;
        }

        return $sub->first()->attr($attr);
    }
}
