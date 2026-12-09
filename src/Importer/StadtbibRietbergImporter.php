<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use App\Enum\BookingStatus;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Bespoke HTML scraper for events at the Stadtbibliothek Rietberg.
 *
 * The library does not enter its events (Lesewiese, Bilderbuchkino,
 * Mitmachsamstag, readings) into the town's event calendar on rietberg.de; its
 * own page links to the town's instance of the state participation portal
 * "Beteiligung NRW" instead, where they are listed and booked. There is no
 * ICS/RSS/JSON-LD feed, so the server-rendered list is read:
 *
 *   .ui-datalist-content
 *     .nbp-teaser                              one per event
 *       .nbp-teaser-title a                    title, href /portal/rietberg/beteiligung/themen/<id>
 *       .nbp-teaser-text                       short text
 *       .nbp-statistik--laufzeit               "DD.MM.YYYY HH:MM Uhr"
 *       .nbp-statistik--teilnehmer             "Warteliste" / "6 freie Plätze"
 *       .nbp-teaser-image img                  teaser image
 *     .ui-datalist-empty-message               instead of teasers when nothing is listed
 *
 * The list is filtered by topic and format, not by venue, so every event's
 * detail page is read as well. Its `.nbp-va-list--item` rows carry the venue
 * ("Veranstaltungsort") and the full time span ("Veranstaltungstermin"); only
 * events held at the library are kept.
 *
 * Only the first list page (10 events, in calendar order) is read: further
 * pages need a stateful form post. The list moves up as events pass, so later
 * ones are picked up by the following runs.
 *
 * A list without its container, teasers that cannot be read, or detail pages
 * that all fail count as a failure. The explicit empty-list marker, or a list
 * whose events all take place elsewhere, is a valid "no events".
 */
#[AutoconfigureTag('app.source_importer')]
final class StadtbibRietbergImporter implements SourceImporter
{
    private const HOST = 'beteiligung.nrw.de';
    private const BASE = 'https://'.self::HOST;
    private const DEFAULT_LIST = self::BASE.'/portal/rietberg/beteiligung/themen?thema=7&format=Veranstaltung&sortierung=KALENDARISCH';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const VENUE = 'Stadtbibliothek Rietberg';
    private const MAX_EVENTS = 30;
    private const MAX_DESCRIPTION = 500;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'stadtbib_rietberg';
    }

    public function import(Source $source): iterable
    {
        $city = $source->getConfig()['city'] ?? 'Rietberg';
        $tz = new \DateTimeZone('Europe/Berlin');
        $listUrl = $this->listUrl($source);

        $crawler = new Crawler($this->fetch($listUrl));
        $list = $crawler->filter('.ui-datalist-content');
        if ($list->count() === 0) {
            throw new \RuntimeException(sprintf('%s has no event list (markup changed?).', $listUrl));
        }

        $teasers = $list->filter('.nbp-teaser');
        if ($teasers->count() === 0) {
            if ($list->filter('.ui-datalist-empty-message')->count() > 0) {
                return [];
            }
            throw new \RuntimeException(sprintf('%s has neither events nor the empty-list marker (markup changed?).', $listUrl));
        }

        $listed = [];
        foreach ($teasers as $node) {
            $teaser = $this->parseTeaser(new Crawler($node), $tz);
            if ($teaser !== null && count($listed) < self::MAX_EVENTS) {
                $listed[$teaser['id'].'|'.$teaser['start']->format('Y-m-d H:i')] ??= $teaser;
            }
        }
        if ($listed === []) {
            throw new \RuntimeException(sprintf('%s lists %d events, none of them readable (markup changed?).', $listUrl, $teasers->count()));
        }

        $events = [];
        $readableDetails = 0;
        foreach ($listed as $teaser) {
            $detail = $this->detail($teaser['url']);
            if ($detail === null) {
                continue;
            }
            ++$readableDetails;
            if (!str_contains(ImportedEvent::normalize($detail['location']), ImportedEvent::normalize('Stadtbibliothek'))) {
                continue;
            }

            $end = $this->endTime($detail['when'], $teaser['start']);
            $events[] = new ImportedEvent(
                title: $teaser['title'],
                startsAt: $teaser['start'],
                endsAt: $end,
                allDay: false,
                description: $teaser['description'],
                venueName: self::VENUE,
                city: $city,
                locationText: $detail['location'],
                categorySlug: $this->mapCategory($teaser['title']),
                sourceUrl: $teaser['url'],
                imageUrl: $teaser['image'],
                externalId: 'stadtbib_rietberg:'.$teaser['id'].':'.$teaser['start']->format('Y-m-d-Hi'),
                raw: array_filter([
                    'booking' => $teaser['booking'],
                    'when' => $detail['when'],
                ], static fn ($v) => $v !== null && $v !== ''),
                bookingStatus: BookingStatus::fromText($teaser['booking']),
                imageCredit: $detail['imageCredit'],
            );
        }
        if ($readableDetails === 0) {
            throw new \RuntimeException(sprintf('%s lists %d events, but no detail page was readable (markup changed?).', $listUrl, count($listed)));
        }

        return $events;
    }

    /** The configured list, as long as it points at the portal; else the default. */
    private function listUrl(Source $source): string
    {
        $url = (string) $source->getUrl();

        return parse_url($url, PHP_URL_HOST) === self::HOST ? $url : self::DEFAULT_LIST;
    }

    /**
     * @return array{id: string, url: string, title: string, start: \DateTimeImmutable, description: ?string, image: ?string, booking: ?string}|null
     */
    private function parseTeaser(Crawler $teaser, \DateTimeZone $tz): ?array
    {
        $link = $teaser->filter('.nbp-teaser-title a');
        if ($link->count() === 0) {
            return null;
        }
        $title = $this->clean($link->first()->text(''));
        $href = (string) $link->first()->attr('href');
        if ($title === '' || preg_match('#/themen/(\d+)#', $href, $id) !== 1) {
            return null;
        }

        $when = $this->text($teaser, '.nbp-statistik--laufzeit') ?? '';
        if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})\s+(\d{1,2}):(\d{2})/', $when, $m) !== 1) {
            return null;
        }
        $start = SafeDate::create((int) $m[3], (int) $m[2], (int) $m[1], (int) $m[4], (int) $m[5], $tz);
        if ($start === null) {
            return null;
        }

        $image = $teaser->filter('.nbp-teaser-image img');
        $src = $image->count() > 0 ? trim((string) $image->first()->attr('src')) : '';
        $description = $this->text($teaser, '.nbp-teaser-text');
        if ($description !== null && mb_strlen($description) > self::MAX_DESCRIPTION) {
            $description = mb_substr($description, 0, self::MAX_DESCRIPTION - 3).'...';
        }
        $booking = $this->text($teaser, '.nbp-statistik--teilnehmer');

        return [
            'id' => $id[1],
            'url' => $this->absolute($href),
            'title' => $title,
            'start' => $start,
            'description' => $description,
            'image' => $src !== '' ? $this->absolute($src) : null,
            // The label is for screen readers only ("Buchungsstatus Warteliste").
            'booking' => $booking !== null ? trim(preg_replace('/^Buchungsstatus\s*/u', '', $booking) ?? $booking) : null,
        ];
    }

    /**
     * Venue line and time span of a detail page; null when the page cannot be
     * fetched or has no venue row.
     *
     * @return array{location: string, when: ?string, imageCredit: ?string}|null
     */
    private function detail(string $url): ?array
    {
        try {
            $crawler = new Crawler($this->fetch($url));
        } catch (\RuntimeException) {
            return null;
        }

        $rows = [];
        foreach ($crawler->filter('.nbp-va-list--item') as $node) {
            $row = new Crawler($node);
            $key = $this->text($row, '.nbp-va-list--key');
            $value = $row->filter('.nbp-va-list--value');
            if ($key !== null && $value->count() > 0) {
                $rows[$key] ??= $value->first();
            }
        }
        if (!isset($rows['Veranstaltungsort'])) {
            return null;
        }

        return [
            'location' => $this->location($rows['Veranstaltungsort']),
            'when' => isset($rows['Veranstaltungstermin']) ? $this->clean($rows['Veranstaltungstermin']->text('')) : null,
            'imageCredit' => $this->text($crawler, '.nbp-media-caption'),
        ];
    }

    /** "ROOM/VENUE" plus the address block below it, joined with a comma. */
    private function location(Crawler $value): string
    {
        $parts = [];
        foreach ($value->getNode(0)->childNodes ?? [] as $child) {
            $text = $this->clean($child->textContent ?? '');
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode(', ', $parts);
    }

    /** "Samstag 19.12.2026 11:15 - 12:00 Uhr": the end on the day of the start. */
    private function endTime(?string $when, \DateTimeImmutable $start): ?\DateTimeImmutable
    {
        if ($when === null || preg_match('/\d{1,2}:\d{2}\s*[–—-]\s*(\d{1,2}):(\d{2})/u', $when, $m) !== 1) {
            return null;
        }
        $end = SafeDate::create((int) $start->format('Y'), (int) $start->format('n'), (int) $start->format('j'), (int) $m[1], (int) $m[2], $start->getTimezone());

        return $end !== null && $end > $start ? $end : null;
    }

    private function mapCategory(string $title): ?string
    {
        $haystack = mb_strtolower($title);

        // Children's formats first: a storytelling theatre for four-year-olds
        // is a family event, not a stage production.
        $map = [
            'familie' => ['kinder', 'familie', 'jugend', 'bilderbuch', 'kamishibai', 'basteln', 'lesewiese', 'mitmach'],
            'musik' => ['konzert', 'musik', 'chor', 'band', 'jazz'],
            'buehne' => ['theater', 'kabarett', 'comedy', 'lesung', 'vorlesen', 'erzähl', 'bühne'],
            'kunst' => ['ausstellung', 'kunst', 'vernissage'],
            'markt' => ['flohmarkt', 'basar', 'trödel', 'markt'],
            'bildung' => ['vortrag', 'seminar', 'workshop', 'kurs', 'führung', 'lesekreis', 'sprechstunde', 'beratung'],
        ];

        foreach ($map as $slug => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    return $slug;
                }
            }
        }

        return null;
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

    private function absolute(string $href): string
    {
        $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
        if (str_starts_with($href, 'http://') || str_starts_with($href, 'https://')) {
            return $href;
        }

        return self::BASE.'/'.ltrim($href, '/');
    }

    private function text(Crawler $scope, string $selector): ?string
    {
        $nodes = $scope->filter($selector);
        if ($nodes->count() === 0) {
            return null;
        }
        $text = $this->clean($nodes->first()->text(''));

        return $text !== '' ? $text : null;
    }

    private function clean(string $value): string
    {
        $value = str_replace("\u{00a0}", ' ', $value);

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
