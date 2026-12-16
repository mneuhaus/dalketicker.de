<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Importer for "Auf Schlür", the Gütersloh event calendar of Gütersloh
 * Marketing GmbH at https://veranstaltungen-gt.de/. It reads the calendar's
 * documented JSON interface ("Technische Hinweise zur Datenschnittstelle",
 * V 1.2), which Gütersloh Marketing pointed us to on 2026-12-09 together with
 * the permission to show descriptions, images and image credits:
 *
 *   /times/index/from:2026-12-09/to:2027-03-09/limit:500.json
 *
 * One entry is one date ("Time") of an event; an event with several dates
 * comes back several times. A request returns at most 500 entries; the rest
 * follows on /page:2 and so on, announced in the answer's "paging" block. The
 * period cannot be used to cut the list into smaller pieces: the interface
 * ignores a "from" in the future and answers with everything up to "to".
 *
 * The interface also hands out the name, phone number and e-mail address of
 * whoever submitted an event. None of that is read: only the fields mapped
 * below ever leave this class.
 */
#[AutoconfigureTag('app.source_importer')]
final class AufSchluerImporter implements SourceImporter
{
    private const BASE_URL = 'https://veranstaltungen-gt.de';
    private const TZ = 'Europe/Berlin';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const LIMIT = 500;
    /** Far more than the calendar holds; only stops a paging loop that never ends. */
    private const MAX_PAGES = 20;
    private const MONTHS_AHEAD = 18;

    /** Maps the calendar's category names onto our category slugs. */
    private const CATEGORY_MAP = [
        'kunst und kultur' => 'kunst',
        'konzerte und parties' => 'musik',
        'kinder und familie' => 'familie',
        'freizeit' => 'sonstiges',
        '(stadt)feste' => 'markt',
        'sonstiges' => 'sonstiges',
        'sport' => 'sport',
    ];

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'auf_schluer';
    }

    public function import(Source $source): iterable
    {
        $city = $source->getConfig()['city'] ?? 'Gütersloh';
        $tz = new \DateTimeZone(self::TZ);
        $from = new \DateTimeImmutable('today', $tz);
        $seen = [];

        foreach ($this->fetch($from, $from->modify('+'.self::MONTHS_AHEAD.' months')) as $entry) {
            $event = $this->mapEntry($entry, \is_string($city) ? $city : 'Gütersloh', $tz);
            // A date can come back twice when the list shifts between two pages.
            if ($event !== null && !isset($seen[(string) $event->externalId])) {
                $seen[(string) $event->externalId] = true;
                yield $event;
            }
        }
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private function fetch(\DateTimeImmutable $from, \DateTimeImmutable $to): iterable
    {
        $ids = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $url = sprintf('%s/times/index/from:%s/to:%s/limit:%d/page:%d.json', self::BASE_URL, $from->format('Y-m-d'), $to->format('Y-m-d'), self::LIMIT, $page);
            $data = json_decode($this->http->request('GET', $url, [
                'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'],
                'timeout' => 60,
            ])->getContent(), true);

            if (!\is_array($data) || !\is_array($data['times'] ?? null)) {
                // Fail loudly: an unreadable answer must not look like "no events".
                throw new \RuntimeException(sprintf('%s did not return the expected JSON.', $url));
            }

            foreach ($data['times'] as $entry) {
                $ids[(string) ($entry['Time']['id'] ?? '')] = true;
                yield $entry;
            }

            if (!$this->hasNextPage($data, $url)) {
                $this->assertComplete($data, \count($ids));

                return;
            }
        }

        throw new \RuntimeException(sprintf('More than %d pages of %d entries.', self::MAX_PAGES, self::LIMIT));
    }

    /**
     * The pages are sorted by start time only, so dates starting at the same
     * minute can swap places between two requests: one then comes twice and
     * another not at all. The announced total gives that away.
     *
     * @param array<string, mixed> $data
     */
    private function assertComplete(array $data, int $received): void
    {
        $announced = \is_array($data['paging'] ?? null) ? ($data['paging']['count'] ?? null) : null;
        if (\is_int($announced) && $announced !== $received) {
            throw new \RuntimeException(sprintf('The interface announced %d entries, %d different ones arrived.', $announced, $received));
        }
    }

    /** @param array<string, mixed> $data */
    private function hasNextPage(array $data, string $url): bool
    {
        $next = \is_array($data['paging'] ?? null) ? ($data['paging']['nextPage'] ?? null) : null;
        if (\is_bool($next)) {
            return $next;
        }

        // No paging block: a full answer may hide more, and we cannot tell.
        if (\count($data['times']) >= self::LIMIT) {
            throw new \RuntimeException(sprintf('%s is full but does not say whether more follows.', $url));
        }

        return false;
    }

    /** @param array<string, mixed> $entry */
    private function mapEntry(array $entry, string $city, \DateTimeZone $tz): ?ImportedEvent
    {
        $time = \is_array($entry['Time'] ?? null) ? $entry['Time'] : [];
        $event = \is_array($entry['Event'] ?? null) ? $entry['Event'] : [];

        $timeId = self::str($time['id'] ?? null);
        $eventId = self::str($event['id'] ?? null);
        $title = self::str($event['title'] ?? null);
        $start = self::date($time['from'] ?? null, $tz);
        if ($timeId === '' || $eventId === '' || $title === '' || $start === null || ($event['is_public'] ?? true) !== true) {
            return null;
        }

        $end = self::date($time['to'] ?? null, $tz);
        if ($end !== null && $end <= $start) {
            $end = null;
        }

        $location = \is_array($event['Location'] ?? null) ? $event['Location'] : [];
        $venue = self::str($location['name'] ?? null);
        $image = self::str($event['img_name'] ?? null);

        return new ImportedEvent(
            title: $title,
            startsAt: $start,
            endsAt: $end,
            // Midnight on both ends is the calendar's way of saying "no time".
            allDay: $start->format('H:i') === '00:00' && ($end === null || $end->format('H:i') === '00:00'),
            description: $this->description($event),
            venueName: $venue !== '' ? $venue : null,
            city: $city,
            locationText: $this->locationText($event, $venue),
            sourceUrl: self::BASE_URL.'/events/view/'.$eventId,
            imageUrl: $image !== '' ? self::BASE_URL.'/img/events/'.rawurlencode($image) : null,
            price: $this->price($event),
            externalId: 'auf_schluer:t'.$timeId,
            raw: ['time' => $timeId, 'event' => $eventId, 'license' => self::str($event['license'] ?? null)],
            categorySlugs: $this->categories($event),
            imageCredit: $image !== '' ? $this->imageCredit($event) : null,
        );
    }

    /** @param array<string, mixed> $event */
    private function description(array $event): ?string
    {
        $parts = array_filter([
            self::str($event['subtitle'] ?? null),
            trim((string) preg_replace('/\R{3,}/', "\n\n", str_replace("\r\n", "\n", self::rawStr($event['description'] ?? null)))),
        ], static fn (string $part) => $part !== '');

        return $parts === [] ? null : implode("\n\n", $parts);
    }

    /**
     * The location is often only a district ("Innenstadt"); the address line
     * then names the actual place.
     *
     * @param array<string, mixed> $event
     */
    private function locationText(array $event, string $venue): ?string
    {
        $address = self::str($event['address_addition'] ?? null);
        if ($address !== '') {
            return mb_substr($address, 0, 255);
        }

        $parts = array_filter([$venue, self::str($event['sublocation'] ?? null)], static fn (string $part) => $part !== '');

        return $parts === [] ? null : implode(', ', $parts);
    }

    /** @param array<string, mixed> $event */
    private function price(array $event): ?string
    {
        $price = self::str($event['eventprice'] ?? null);
        if ($price !== '') {
            return $price;
        }

        return ($event['is_gratis'] ?? false) === true ? 'Eintritt frei' : null;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return list<string>
     */
    private function categories(array $event): array
    {
        $slugs = [];
        foreach (\is_array($event['Category'] ?? null) ? $event['Category'] : [] as $category) {
            $slug = self::CATEGORY_MAP[mb_strtolower(self::str($category['name'] ?? null))] ?? null;
            if ($slug !== null) {
                $slugs[] = $slug;
            }
        }
        // "Sonstiges" is the calendar's default tick; it says nothing next to
        // a real category.
        $specific = array_values(array_unique(array_filter($slugs, static fn (string $slug) => $slug !== 'sonstiges')));

        return $specific !== [] ? $specific : array_values(array_unique($slugs));
    }

    /**
     * "© Jane Doe (CC BY-SA 4.0)": the caption as entered plus the licence.
     * Null when the calendar states neither; the source is credited then.
     *
     * @param array<string, mixed> $event
     */
    private function imageCredit(array $event): ?string
    {
        $caption = trim((string) preg_replace('/^(bild|foto)\s*:\s*/iu', '', self::str($event['caption'] ?? null)));
        // Some entries carry a contact address where the credit belongs.
        if (filter_var($caption, \FILTER_VALIDATE_EMAIL) !== false) {
            $caption = '';
        }
        // "CC_BY-SA_4.0" → "CC BY-SA 4.0"
        $license = str_replace('_', ' ', self::str($event['license'] ?? null));

        if ($caption === '' && $license === '') {
            return null;
        }
        if ($license === '') {
            return $caption;
        }

        return sprintf('%s (%s)', $caption !== '' ? $caption : 'veranstaltungen-gt.de', $license);
    }

    private static function date(mixed $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', self::str($value), $tz);

        return $date ?: null;
    }

    /** Single-line text: whitespace collapsed, trimmed. */
    private static function str(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::rawStr($value)));
    }

    private static function rawStr(mixed $value): string
    {
        return \is_string($value) || \is_int($value) ? (string) $value : '';
    }
}
