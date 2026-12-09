<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Importer for the event feed of the WordPress plugin "WP Event Manager"
 * (`?feed=event_feed`). Unlike a plain blog feed it carries the real start in
 * a namespaced element, so nothing has to be guessed from prose:
 *
 *   <event_listing:start_date>2027-01-23 19:00:00</event_listing:start_date>
 *   <event_listing:location>Farmhouse Jazzclub Harsewinkel</event_listing:location>
 *   <event_listing:ticket_price>Kostenlos</event_listing:ticket_price>
 *
 * The namespace URI is the site's own address, so the elements are looked up
 * by their `event_listing` prefix. The feed keeps past events; those are
 * dropped. First used for the Farmhouse Jazzclub in Harsewinkel.
 *
 * Optional source config:
 *   - city:     city for every event
 *   - venue:    venue name (default: the feed's location)
 *   - category: category slug for every event
 */
#[AutoconfigureTag('app.source_importer')]
final class WpEventManagerImporter implements SourceImporter
{
    private const TZ = 'Europe/Berlin';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const NS_PREFIX = 'event_listing';

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'wp_event_manager';
    }

    public function import(Source $source): iterable
    {
        $url = $source->getUrl();
        if (!$url) {
            throw new \RuntimeException('WP Event Manager source has no URL.');
        }

        $body = $this->http->request('GET', $url, [
            'headers' => ['User-Agent' => self::USER_AGENT],
            'timeout' => 30,
        ])->getContent();

        $xml = $this->parseXml($body);
        $namespace = $xml?->getDocNamespaces(true)[self::NS_PREFIX] ?? null;
        if ($xml === null || $namespace === null || !isset($xml->channel)) {
            // Fail loudly: a silently empty run would count as healthy and
            // eventually let the prune pass hide all events of this source.
            throw new \RuntimeException(sprintf('%s is not a WP Event Manager feed.', $url));
        }

        $config = $source->getConfig();
        $tz = new \DateTimeZone(self::TZ);
        $today = new \DateTimeImmutable('today', $tz);

        foreach ($xml->channel->item as $item) {
            $event = $this->mapItem($item, $namespace, $config, $tz);
            if ($event !== null && $event->startsAt >= $today) {
                yield $event;
            }
        }
    }

    /** @param array<string, mixed> $config */
    private function mapItem(\SimpleXMLElement $item, string $namespace, array $config, \DateTimeZone $tz): ?ImportedEvent
    {
        $listing = $item->children($namespace);
        $title = trim((string) $item->title);
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim((string) $listing->start_date), $tz);
        if ($title === '' || $start === false) {
            return null;
        }

        $link = trim((string) $item->link);
        $content = trim((string) $item->children('content', true)->encoded) ?: trim((string) $item->description);
        $venue = self::stringOrNull($config['venue'] ?? null) ?? self::stringOrNull((string) $listing->location);
        $guid = trim((string) $item->guid) ?: $link;

        return new ImportedEvent(
            title: html_entity_decode($title, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
            startsAt: $start,
            description: $content !== '' ? $content : null,
            venueName: $venue,
            city: self::stringOrNull($config['city'] ?? null),
            categorySlug: self::stringOrNull($config['category'] ?? null),
            sourceUrl: $link !== '' ? $link : null,
            imageUrl: $this->firstImage($content),
            price: $this->price((string) $listing->ticket_price),
            externalId: $guid !== '' ? $guid : null,
            raw: ['guid' => $guid, 'start_date' => (string) $listing->start_date],
        );
    }

    /** The plugin only knows "free" or "paid"; only "free" is worth showing. */
    private function price(string $label): ?string
    {
        return mb_strtolower(trim($label)) === 'kostenlos' ? 'Eintritt frei' : null;
    }

    private function firstImage(string $html): ?string
    {
        if (preg_match('/<img[^>]+src=["\'](https?:\/\/[^"\']+)["\']/i', $html, $m) === 1) {
            return html_entity_decode($m[1], \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        }

        return null;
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

    private static function stringOrNull(mixed $value): ?string
    {
        $value = \is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
