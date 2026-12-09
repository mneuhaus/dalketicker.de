<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Category;
use App\Entity\Event;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Turns an {@see Event} into the array the public JSON API hands out.
 *
 * Deliberately an explicit whitelist instead of a generic serializer: the
 * entity carries internals (raw source payload, dedup key, content hash,
 * locked fields) that must never leave the server, and the same legal gates as
 * on the site apply — for facts-only (aggregator) sources no description,
 * teaser or image, and an image only with a recorded publishing permission
 * ({@see Event::canShowImage()}).
 */
final class EventNormalizer
{
    private const TIMEZONE = 'Europe/Berlin';

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    /** @return array<string, mixed> */
    public function normalize(Event $event): array
    {
        // Absolute URLs on the region's canonical host, not the request host:
        // alias hosts serve the same API and must hand out the same links.
        $base = $event->getRegion()->getBaseUrl();
        $factsOnly = $event->isFactsOnly();

        return [
            'id' => $event->getId(),
            'title' => $event->getTitle(),
            'url' => $base.$this->urls->generate('event_show', ['id' => $event->getId(), 'slug' => $event->getSlug()]),
            'start' => $this->formatDate($event->getStartsAt(), $event->isAllDay()),
            'end' => $event->getEndsAt() !== null ? $this->formatDate($event->getEndsAt(), $event->isAllDay()) : null,
            'allDay' => $event->isAllDay(),
            'location' => $this->location($event),
            'categories' => array_map($this->normalizeCategory(...), $event->getCategories()->getValues()),
            'isCourse' => $event->isCourse(),
            'bookingStatus' => $event->getBookingStatus()?->value,
            'price' => $event->getPrice(),
            'organizer' => $event->getOrganizer(),
            'summary' => $factsOnly ? null : self::emptyToNull($event->getSummary()),
            'description' => $factsOnly ? null : self::plainText($event->getDescription()),
            'image' => $event->canShowImage()
                ? $base.$this->urls->generate('image_proxy', ['id' => $event->getId()])
                : null,
            'imageCredit' => $event->canShowImage() ? $event->getImageCreditLine() : null,
            'imageLicenseUrl' => $event->canShowImage() ? $event->getImageCreditParts()['licenseUrl'] : null,
            'source' => [
                'name' => $event->getSource()->getName(),
                'url' => self::httpUrlOrNull($event->getSourceUrl()),
            ],
        ];
    }

    /** @return array{slug: string, name: string, color: string} */
    public function normalizeCategory(Category $category): array
    {
        return [
            'slug' => $category->getSlug(),
            'name' => $category->getName(),
            'color' => $category->getColor(),
        ];
    }

    /**
     * All-day events carry a DAY, not an instant: date-only, with an inclusive
     * end. Timed events are ISO 8601 with the local (Berlin) UTC offset.
     */
    private function formatDate(\DateTimeImmutable $date, bool $allDay): string
    {
        $local = $date->setTimezone(new \DateTimeZone(self::TIMEZONE));

        return $allDay ? $local->format('Y-m-d') : $local->format(\DATE_ATOM);
    }

    /** @return array<string, string|float|null>|null */
    private function location(Event $event): ?array
    {
        $venue = $event->getVenue();
        if ($venue === null) {
            $text = self::emptyToNull($event->getLocationText());

            return $text === null ? null : [
                'name' => $text,
                'street' => null,
                'postalCode' => null,
                'city' => null,
                'latitude' => null,
                'longitude' => null,
            ];
        }

        return [
            'name' => $venue->getName(),
            'street' => $venue->getStreet(),
            'postalCode' => $venue->getPostalCode(),
            'city' => $venue->getCity(),
            'latitude' => $venue->getLatitude(),
            'longitude' => $venue->getLongitude(),
        ];
    }

    /**
     * Upstream descriptions are (sanitized) HTML; API consumers get plain text
     * with paragraph breaks kept, so nobody has to render foreign markup.
     */
    private static function plainText(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        $text = (string) preg_replace('#<br\s*/?>|</(?:p|div|li|h[1-6]|tr)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return self::emptyToNull($text);
    }

    private static function httpUrlOrNull(?string $url): ?string
    {
        return $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    private static function emptyToNull(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
