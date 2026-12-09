<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Service\CityNormalizer;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Importer for the event pool of the Evangelische Kirche von Westfalen
 * (veranstaltungen-ekvw.de), which the Kirchenkreise and their parishes feed.
 * Its XML export is queried per Kirchenkreis ("region") and event type:
 *
 *   xml.php?region=19032&eventtype=4&start=2026-12-08&end=2027-12-08
 *
 * Most of the pool is services and parish groups, which do not belong in an
 * event calendar, so only the configured event types are fetched (default: 4,
 * "Konzerte / Theater / Musik"). A Kirchenkreis does not follow district
 * borders, so events outside the ticker's own towns are dropped.
 *
 * The export also carries contact persons and their e-mail addresses. None of
 * that is read: only the fields mapped below ever leave this class.
 *
 * Source config:
 *   - region:        EKvW region id of the Kirchenkreis (required)
 *   - eventTypes:    list of EKvW event type ids (default [4])
 *   - months:        how far ahead to look (default 12)
 *   - category:      category slug for every event (default "musik")
 *   - allowedCities: override the ticker's own town list
 */
#[AutoconfigureTag('app.source_importer')]
final class EkvwImporter implements SourceImporter
{
    private const ENDPOINT = 'https://veranstaltungen-ekvw.de/Veranstalter/xml.php';
    private const TZ = 'Europe/Berlin';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const PAGE_SIZE = 200;
    private const MAX_PAGES = 10;
    private const NO_DATE = '0000-00-00 00:00:00';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly CityNormalizer $cities,
    ) {
    }

    public static function getKey(): string
    {
        return 'ekvw';
    }

    public function import(Source $source): iterable
    {
        $config = $source->getConfig();
        $regionId = (int) ($config['region'] ?? 0);
        if ($regionId <= 0) {
            throw new \RuntimeException('EKvW source has no "region" configured.');
        }

        $tz = new \DateTimeZone(self::TZ);
        $from = new \DateTimeImmutable('today', $tz);
        $until = $from->modify('+'.max(1, (int) ($config['months'] ?? 12)).' months');
        $allowed = $this->allowedCities($config, $source->getRegion());
        $seen = [];

        foreach ((array) ($config['eventTypes'] ?? [4]) as $eventType) {
            foreach ($this->fetchAll($regionId, (int) $eventType, $from, $until) as $node) {
                $event = $this->mapEvent($node, $config, $source->getRegion(), $allowed, $tz);
                // The same date can come back under two requested types.
                if ($event !== null && !isset($seen[$event->externalId])) {
                    $seen[(string) $event->externalId] = true;
                    yield $event;
                }
            }
        }
    }

    /** @return iterable<\SimpleXMLElement> */
    private function fetchAll(int $regionId, int $eventType, \DateTimeImmutable $from, \DateTimeImmutable $until): iterable
    {
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $body = $this->http->request('GET', self::ENDPOINT, [
                'headers' => ['User-Agent' => self::USER_AGENT],
                'query' => [
                    'region' => $regionId,
                    'eventtype' => $eventType,
                    'highlight' => 'all',
                    'start' => $from->format('Y-m-d'),
                    'end' => $until->format('Y-m-d'),
                    'itemsPerPage' => self::PAGE_SIZE,
                    'pageID' => $page,
                ],
                'timeout' => 30,
            ])->getContent();

            $xml = $this->parseXml($body);
            if ($xml === null || !isset($xml->Export->meta)) {
                // Fail loudly: an unreadable answer must not look like "no events".
                throw new \RuntimeException('EKvW export could not be parsed.');
            }

            $count = 0;
            foreach ($xml->Export->Veranstaltung as $node) {
                ++$count;
                yield $node;
            }
            if ($count < self::PAGE_SIZE || $page * self::PAGE_SIZE >= (int) $xml->Export->meta->totalItems) {
                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string>         $allowed
     */
    private function mapEvent(\SimpleXMLElement $node, array $config, Region $region, array $allowed, \DateTimeZone $tz): ?ImportedEvent
    {
        $id = trim((string) $node->ID);
        $title = trim((string) $node->_event_TITLE);
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim((string) $node->START), $tz);
        if ($id === '' || $title === '' || $start === false) {
            return null;
        }
        if (mb_strtolower(trim((string) $node->_event_DESTINATION)) !== 'öffentlich') {
            return null;
        }

        $city = $this->cities->normalize((string) $node->_place_CITY, $region);
        if ($city === null || ($allowed !== [] && !\in_array($city, $allowed, true))) {
            return null;
        }

        $subtitle = trim((string) $node->SUBTITLE);
        $link = trim((string) $node->_event_LINK);
        $organizerUrl = trim((string) $node->_user_URL);

        return new ImportedEvent(
            title: $subtitle !== '' ? $title.' – '.$subtitle : $title,
            startsAt: $start,
            endsAt: $this->end($node, $start, $tz),
            description: $this->description($node),
            venueName: $this->venueName((string) $node->_place_NAME),
            city: $city,
            categorySlug: \is_string($config['category'] ?? null) ? $config['category'] : 'musik',
            sourceUrl: self::httpUrl($link) ?? self::httpUrl($organizerUrl),
            imageUrl: self::httpUrl(trim((string) $node->_event_IMAGE)),
            organizer: trim((string) $node->_user_REALNAME) ?: null,
            externalId: 'ekvw:'.$id,
            raw: ['id' => $id, 'eventId' => (string) $node->_event_ID, 'type' => (string) $node->_event_EVENTTYPE],
        );
    }

    /**
     * Only a real end counts. Without one the export still fills END_RFC with
     * "start plus one hour", which is made up and must not be shown.
     */
    private function end(\SimpleXMLElement $node, \DateTimeImmutable $start, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $raw = trim((string) $node->END);
        if ($raw === '' || $raw === self::NO_DATE) {
            return null;
        }
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $tz);

        return $end !== false && $end > $start ? $end : null;
    }

    private function description(\SimpleXMLElement $node): ?string
    {
        $parts = array_filter([
            trim((string) $node->_event_SHORT_DESCRIPTION),
            trim((string) $node->_event_TEXTBOX_1),
        ], static fn (string $part) => $part !== '');

        return $parts === [] ? null : implode("\n\n", array_unique($parts));
    }

    /** "Kreuzkirche Wiedenbrück, Kirchraum" names a room; the venue is the church. */
    private function venueName(string $name): ?string
    {
        $name = trim(explode(',', $name, 2)[0]);

        return $name === '' ? null : $name;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string> empty = no restriction
     */
    private function allowedCities(array $config, Region $region): array
    {
        $configured = $config['allowedCities'] ?? null;

        return array_values(array_filter(
            \is_array($configured) ? $configured : $region->getCities(),
            static fn (mixed $city) => \is_string($city) && $city !== '',
        ));
    }

    /** Accepts absolute and protocol-relative ("//host/…") URLs. */
    private static function httpUrl(string $url): ?string
    {
        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }

        return preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    private function parseXml(string $body): ?\SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string(trim($body), \SimpleXMLElement::class, \LIBXML_NOCDATA | \LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $xml ?: null;
    }
}
