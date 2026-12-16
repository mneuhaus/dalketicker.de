<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Bespoke HTML scraper for the Gartenschaupark Rietberg event calendar
 * (https://www.gartenschaupark-rietberg.de/veranstaltungen/...), a TYPO3 site
 * running the "cyt-eventcalendar" extension. No ICS/RSS/JSON-LD feed exists, but
 * each list row carries schema.org/Event microdata, which makes parsing robust.
 *
 * Row selector: `li.cyt-eventcalendar-list-item`.
 *   - Date: `div.cyt-eventcalendar-list-item-startdate[itemprop=startDate]` has a
 *     machine-readable `content="YYYY-MM-DDTHH:MM"` ISO 8601 attribute. An end
 *     date may appear via `[itemprop=endDate]`. A placeholder "01:00" time marks
 *     all-day entries; a real time (e.g. T10:00) marks timed events.
 *   - Title: `div.cyt-eventcalendar-list-item-title` (text of its inner <a>),
 *     also as `[itemprop=name]`.
 *   - Detail link: first <a href> in the row (relative, prepend the domain).
 *   - Image: `div.cyt-eventcalendar-list-item-image img[itemprop=image]` (src is
 *     a relative `/fileadmin/...` path).
 *   - Location: `div.cyt-eventcalendar-list-item-location [itemprop=name]` plus
 *     an address block; category label in `-category`.
 *
 * The listing shows upcoming events sorted ascending by date, ten per page.
 * The links in `ul.cyt-eventcalendar-pagination` each carry their own `cHash`,
 * so the rendered anchors are followed instead of building URLs. Every page
 * must load and contain a readable row: a hole in the middle would split a
 * multi-day run and silently drop events, so the run fails instead.
 *
 * The calendar repeats a multi-day offer as one row per day (a holiday
 * programme fills several pages that way). Rows with the same title and venue
 * on consecutive days are merged into a single event running from the first
 * listed day to the last one. Its external id is the one of the LAST day: an
 * upcoming-only listing is expected to drop days as they pass (not observed
 * yet, no run was under way when this was written), so the first row would
 * change daily while the last one stays put for the whole run.
 *
 * Optional source config:
 *   - city:      default city (defaults to "Rietberg")
 *   - maxEvents: cap on yielded (merged) events (default 200)
 *   - maxPages:  cap on list pages fetched (default 40)
 */
#[AutoconfigureTag('app.source_importer')]
final class GartenschauparkImporter implements SourceImporter
{
    private const BASE = 'https://www.gartenschaupark-rietberg.de';
    private const DEFAULT_LIST = self::BASE.'/veranstaltungen/veranstaltungen-konzerte-feste-etc.html';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const ROW_SELECTOR = 'li.cyt-eventcalendar-list-item';
    private const DEFAULT_MAX_PAGES = 40;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'gartenschaupark';
    }

    public function import(Source $source): iterable
    {
        $config = $source->getConfig();
        $city = $config['city'] ?? 'Rietberg';
        $maxEvents = (int) ($config['maxEvents'] ?? 200);
        $maxPages = max(1, (int) ($config['maxPages'] ?? self::DEFAULT_MAX_PAGES));

        $listUrl = $source->getUrl() ?: self::DEFAULT_LIST;

        // Collect everything before yielding anything: runs cross page
        // boundaries, and a page failing halfway must not leave half a run.
        $rows = $this->collectRows($listUrl, $maxPages, $city);

        yield from \array_slice($this->mergeConsecutiveDays($rows), 0, max(0, $maxEvents));
    }

    /**
     * Walk the list and all pages its pagination links to.
     *
     * @return list<ImportedEvent> one event per list row, in page order
     */
    private function collectRows(string $listUrl, int $maxPages, string $city): array
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $queue = [$listUrl];
        // Pagination entries already queued or fetched, by page number.
        $knownPages = [];
        $rows = [];

        for ($fetched = 0; $fetched < $maxPages && $queue !== []; ++$fetched) {
            $url = array_shift($queue);
            $crawler = new Crawler($this->fetch($url), $url);

            $readable = 0;
            foreach ($crawler->filter(self::ROW_SELECTOR) as $node) {
                try {
                    $event = $this->parseRow(new Crawler($node), $tz, $city);
                } catch (\Throwable) {
                    continue;
                }
                if ($event === null) {
                    continue;
                }
                ++$readable;
                // Keyed by detail link: a row that slips onto the next page
                // between two requests must not count twice.
                $rows[(string) $event->sourceUrl] ??= $event;
            }
            if ($readable === 0) {
                throw new \RuntimeException(sprintf('%s lists no readable event (markup changed?).', $url));
            }

            foreach ($this->paginationLinks($crawler) as $page => $href) {
                if (isset($knownPages[$page])) {
                    continue;
                }
                $knownPages[$page] = true;
                // Null is the page just read: known, but never fetched again.
                if ($href !== null) {
                    $queue[] = $href;
                }
            }
        }

        return array_values($rows);
    }

    /**
     * The pager's entries, as rendered.
     *
     * @return array<int|string, string|null> absolute URL by page number, null for the current page
     */
    private function paginationLinks(Crawler $crawler): array
    {
        $links = [];
        foreach ($crawler->filter('ul.cyt-eventcalendar-pagination li') as $node) {
            $item = new Crawler($node);
            $anchor = $item->filter('a[href]');
            if ($anchor->count() === 0) {
                continue;
            }
            $href = $this->absolute($anchor->first()->attr('href'));
            if ($href === null) {
                continue;
            }
            $page = $anchor->first()->attr('data-page') ?? $href;
            $links[$page] = str_contains(' '.$item->attr('class').' ', ' current ') ? null : $href;
        }

        return $links;
    }

    /**
     * Fold rows with the same title and venue on consecutive days into one
     * event spanning the whole run. Anything else passes through unchanged.
     *
     * @param list<ImportedEvent> $rows
     *
     * @return list<ImportedEvent> sorted by start
     */
    private function mergeConsecutiveDays(array $rows): array
    {
        usort($rows, static fn (ImportedEvent $a, ImportedEvent $b) => $a->startsAt <=> $b->startsAt);

        /** @var list<list<ImportedEvent>> $runs */
        $runs = [];
        /** @var array<string, list<int>> $runsByKey indexes into $runs */
        $runsByKey = [];

        foreach ($rows as $row) {
            $key = mb_strtolower($row->title).'|'.mb_strtolower($row->venueName ?? '');
            $dayBefore = $row->startsAt->modify('-1 day')->format('Y-m-d');

            // Two showings a day form two parallel runs: each row continues the
            // first run that still ends on the previous day.
            $continues = null;
            foreach ($runsByKey[$key] ?? [] as $index) {
                $lastRow = $runs[$index][array_key_last($runs[$index])];
                if ($lastRow->startsAt->format('Y-m-d') === $dayBefore) {
                    $continues = $index;
                    break;
                }
            }

            if ($continues !== null) {
                $runs[$continues][] = $row;
            } else {
                $runs[] = [$row];
                $runsByKey[$key][] = array_key_last($runs);
            }
        }

        return array_map($this->mergeRun(...), $runs);
    }

    /** @param list<ImportedEvent> $run at least one row, consecutive days */
    private function mergeRun(array $run): ImportedEvent
    {
        $first = $run[0];
        $last = $run[array_key_last($run)];
        if ($first === $last) {
            return $first;
        }

        // The first listed day supplies title, link and image (that is the
        // page a reader wants next), the last day the end and the identity.
        $event = clone $first;
        // Without an end time the last day's start is the latest moment known.
        $event->endsAt = $last->endsAt ?? $last->startsAt;
        $event->externalId = $last->externalId;
        $event->raw += [
            'days' => \count($run),
            'lastHref' => $last->raw['href'] ?? null,
        ];

        return $event;
    }

    private function parseRow(Crawler $row, \DateTimeZone $tz, string $city): ?ImportedEvent
    {
        $start = $this->parseIso($this->attr($row, '.cyt-eventcalendar-list-item-startdate', 'content'), $tz);
        if ($start === null) {
            return null;
        }
        $end = $this->parseIso($this->attr($row, '[itemprop="endDate"]', 'content'), $tz);
        if ($end !== null && $end <= $start) {
            $end = null;
        }

        $title = $this->text($row, '.cyt-eventcalendar-list-item-title');
        if ($title === null || $title === '') {
            return null;
        }

        $href = $this->detailHref($row);
        $sourceUrl = $this->absolute($href);
        if ($sourceUrl === null) {
            return null;
        }

        // The "01:00" placeholder marks all-day entries (no real start time).
        $allDay = $start->format('H:i') === '01:00' && $end === null;

        $venueName = $this->text($row, '.cyt-eventcalendar-list-item-location [itemprop="name"]');
        $locationText = $this->locationText($row);
        $category = $this->text($row, '.cyt-eventcalendar-list-item-category');
        $imageUrl = $this->absolute($this->attr($row, '.cyt-eventcalendar-list-item-image img', 'src'));

        return new ImportedEvent(
            title: $title,
            startsAt: $start,
            endsAt: $end,
            allDay: $allDay,
            venueName: $venueName,
            city: $city,
            locationText: $locationText,
            categorySlug: $this->mapCategory($category, $title),
            sourceUrl: $sourceUrl,
            imageUrl: $imageUrl,
            imageCredit: $this->imageCredit($row),
            organizer: 'Gartenschaupark Rietberg',
            externalId: $this->externalIdFrom($href),
            raw: array_filter([
                'href' => $href,
                'category' => $category,
                'startContent' => $this->attr($row, '.cyt-eventcalendar-list-item-startdate', 'content'),
            ], static fn ($v) => $v !== null && $v !== ''),
        );
    }

    private function parseIso(?string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);

        // The leading "!" zeroes every field the format does not name; without
        // it the seconds would be those of the moment the import runs.
        foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, $tz);
            if ($date instanceof \DateTimeImmutable) {
                return $date;
            }
        }

        return null;
    }

    private function detailHref(Crawler $row): ?string
    {
        $links = $row->filter('a[href]');
        if ($links->count() === 0) {
            return null;
        }

        return $links->first()->attr('href');
    }

    private function locationText(Crawler $row): ?string
    {
        $block = $row->filter('.cyt-eventcalendar-list-item-location');
        if ($block->count() === 0) {
            return null;
        }
        $text = trim(preg_replace('/\s+/', ' ', $block->first()->text('')) ?? '');
        // Drop the leading "Veranstaltungsort:" label the markup carries.
        $text = trim(preg_replace('/^Veranstaltungsort:\s*/u', '', $text) ?? $text);

        return $text !== '' ? $text : null;
    }

    private function mapCategory(?string $category, string $title): ?string
    {
        $needle = mb_strtolower(($category ?? '').' '.$title);

        return match (true) {
            str_contains($needle, 'kino') => 'kino',

            // Before "fest": a children's festival is a family event, not a party.
            str_contains($needle, 'kinder'),
            str_contains($needle, 'familie'),
            str_contains($needle, 'hüpfburg') => 'familie',

            str_contains($needle, 'konzert'),
            str_contains($needle, 'musik') => 'musik',

            str_contains($needle, 'party'),
            str_contains($needle, 'fest') => 'party',

            str_contains($needle, 'theater'),
            str_contains($needle, 'bühne'),
            str_contains($needle, 'kabarett'),
            str_contains($needle, 'comedy'),
            str_contains($needle, 'lesung') => 'buehne',

            str_contains($needle, 'kunst'),
            str_contains($needle, 'ausstellung') => 'kunst',

            str_contains($needle, 'sport'),
            str_contains($needle, 'lauf'),
            str_contains($needle, 'wander') => 'sport',

            str_contains($needle, 'markt') => 'markt',

            str_contains($needle, 'kulinar'),
            str_contains($needle, 'genuss'),
            str_contains($needle, 'wein') => 'genuss',

            str_contains($needle, 'führung'),
            str_contains($needle, 'vortrag'),
            str_contains($needle, 'natur'),
            str_contains($needle, 'umwelt') => 'bildung',

            default => 'sonstiges',
        };
    }

    private function externalIdFrom(?string $href): ?string
    {
        if ($href === null) {
            return null;
        }
        if (preg_match('#/event/([a-z0-9-]+)\.html#i', $href, $m)) {
            return 'gartenschaupark:'.$m[1];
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

    private function absolute(?string $href): ?string
    {
        if ($href === null || $href === '') {
            return null;
        }
        if (str_starts_with($href, 'http://') || str_starts_with($href, 'https://')) {
            return $href;
        }

        return self::BASE.'/'.ltrim($href, '/');
    }

    /** The photographer as captioned under the image, if the item names one. */
    private function imageCredit(Crawler $row): ?string
    {
        $caption = $this->text($row, '.cyt-eventcalendar-list-item-image figcaption, .cyt-eventcalendar-list-item-image .copyright, .cyt-eventcalendar-list-item-image .caption') ?? '';
        $caption = trim((string) preg_replace('/^(bild|foto)\s*:\s*/iu', '', $caption));

        return $caption !== '' ? mb_substr($caption, 0, 255) : null;
    }

    private function text(Crawler $node, string $selector): ?string
    {
        $sub = $node->filter($selector);
        if ($sub->count() === 0) {
            return null;
        }
        $text = trim(preg_replace('/\s+/', ' ', $sub->first()->text('')) ?? '');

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
