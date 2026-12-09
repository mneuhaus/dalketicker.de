<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Importer for the event calendar of the town of Rheda-Wiedenbrück, which is
 * also where Flora Westfalica publishes the whole Stadthalle programme. The
 * calendar page offers its own export ("Termine exportieren"):
 *
 *   https://www.rheda-wiedenbrueck.de/kalender/event.ics?weekends=false&tagMode=ALL
 *
 * It is the complete calendar in one answer, past year included, while the
 * RSS feed of the same site only carries the next handful of dates. The CMS
 * (IONAS) puts most of the useful data into extensions:
 *
 *   X-LOCATION-NAME / X-STREET-ADDRESS / X-POSTAL-CODE / X-LOCALITY
 *   X-PRICE:15 €
 *   CATEGORIES:Kunst & Kultur,Highlight,Comedy
 *   ATTACH;FMTTYPE=image/jpeg;X-COPYRIGHT="Jane Doe":https://…/2027-04-15-title/image.jpg
 *   UID:<uuid>:2027-04-15            (one per date, also for repeated events)
 *
 * The export also hands out e-mail address, phone and fax number of the
 * organizer and of a contact person, and organizers are sometimes private
 * people. None of that is read: only the properties mapped below ever leave
 * this class.
 *
 * Optional source config:
 *   - city: city for every event whose locality is the town itself
 *           (default: Rheda-Wiedenbrück)
 */
#[AutoconfigureTag('app.source_importer')]
final class StadtRhedaWiedenbrueckImporter implements SourceImporter
{
    private const BASE_URL = 'https://www.rheda-wiedenbrueck.de';
    private const EXPORT_URL = self::BASE_URL.'/kalender/event.ics?weekends=false&tagMode=ALL';
    private const CALENDAR_URL = self::BASE_URL.'/veranstaltungen/';
    private const TZ = 'Europe/Berlin';
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const CITY = 'Rheda-Wiedenbrück';

    /**
     * Maps the calendar's tags (the CATEGORIES after the first, which is only
     * the section of the town's website) onto our category slugs.
     */
    private const TAG_MAP = [
        'konzert' => 'musik',
        'klassik' => 'musik',
        'kinderkonzert' => 'musik',
        'musikfestival' => 'musik',
        'singen' => 'musik',
        'treffen mit musik' => 'musik',
        'comedy' => 'buehne',
        'kabarett' => 'buehne',
        'kleinkunst' => 'buehne',
        'kleinkunst-sixpack' => 'buehne',
        'theater' => 'buehne',
        'kindertheater' => 'buehne',
        'musical' => 'buehne',
        'show' => 'buehne',
        'ballett' => 'buehne',
        'lesung' => 'buehne',
        'hörspiel' => 'buehne',
        'kino' => 'kino',
        'film' => 'kino',
        'ausstellung' => 'kunst',
        'kinderspaß' => 'familie',
        'sport' => 'sport',
        'markt' => 'markt',
        'weihnachtsmarkt' => 'markt',
        'stoffmarkt' => 'markt',
        'stadtfest' => 'markt',
        'kirmes' => 'markt',
        'karneval' => 'markt',
        'weinfest' => 'genuss',
        'streetfood-festival' => 'genuss',
        'tanzen' => 'party',
        'führung' => 'bildung',
        'vortrag' => 'bildung',
        'vhs-vortrag' => 'bildung',
        'vhs-kurs' => 'bildung',
    ];

    /** Tags that add "familie" next to what the event is. */
    private const FAMILY_TAGS = ['kinderkonzert', 'kindertheater', 'kinderspaß'];

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public static function getKey(): string
    {
        return 'stadt_rheda_wiedenbrueck';
    }

    public function import(Source $source): iterable
    {
        $url = $source->getUrl() ?: self::EXPORT_URL;
        $body = $this->unfold($this->http->request('GET', $url, [
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/calendar'],
            'timeout' => 60,
        ])->getContent());

        $blocks = $this->vevents($body);
        if (!str_contains($body, 'BEGIN:VCALENDAR') || $blocks === []) {
            // Fail loudly: an error page or an empty calendar must not look
            // like "no events", or the prune pass would hide the whole source.
            throw new \RuntimeException(sprintf('%s did not return a calendar with events.', $url));
        }

        $city = $source->getConfig()['city'] ?? null;
        $city = \is_string($city) && trim($city) !== '' ? trim($city) : self::CITY;
        $tz = new \DateTimeZone(self::TZ);
        $today = new \DateTimeImmutable('today', $tz);
        $seen = [];

        foreach ($blocks as $block) {
            $event = $this->mapEvent($this->properties($block), $city, $tz);
            // The export reaches back a year. An event that is still running
            // (ice rink, exhibition) stays, even though it started earlier.
            if ($event === null || ($event->endsAt ?? $event->startsAt) < $today || isset($seen[(string) $event->externalId])) {
                continue;
            }
            $seen[(string) $event->externalId] = true;
            yield $event;
        }
    }

    /** Unfolds RFC 5545 folded lines (continuation lines start with space/tab). */
    private function unfold(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);

        return preg_replace('/\n[ \t]/', '', $body) ?? $body;
    }

    /**
     * The VEVENT blocks without their reminders: a VALARM carries its own
     * DESCRIPTION ("Benachrichtigung"), which would replace the event's.
     *
     * @return list<string>
     */
    private function vevents(string $body): array
    {
        preg_match_all('/^BEGIN:VEVENT\n(.*?)^END:VEVENT$/ms', $body, $matches);

        return array_map(
            static fn (string $block) => preg_replace('/^BEGIN:VALARM\n.*?^END:VALARM\n?/ms', '', $block) ?? $block,
            $matches[1],
        );
    }

    /**
     * Property name → all its occurrences, each with value and parameters.
     *
     * @return array<string, list<array{value: string, params: array<string, string>}>>
     */
    private function properties(string $block): array
    {
        $properties = [];
        foreach (explode("\n", $block) as $line) {
            // Name and parameters end at the first colon outside quotes:
            // ATTACH;X-COPYRIGHT="Foto: Jane Doe":https://…
            if (preg_match('/^([A-Za-z0-9-]+)((?:;[^=;:]+=(?:"[^"]*"|[^;:]*))*):(.*)$/', $line, $m) !== 1) {
                continue;
            }
            $params = [];
            preg_match_all('/;([^=;:]+)=(?:"([^"]*)"|([^;:]*))/', $m[2], $pairs, \PREG_SET_ORDER);
            foreach ($pairs as $pair) {
                $params[strtoupper($pair[1])] = $pair[2] !== '' ? $pair[2] : ($pair[3] ?? '');
            }
            $properties[strtoupper($m[1])][] = ['value' => $m[3], 'params' => $params];
        }

        return $properties;
    }

    /** @param array<string, list<array{value: string, params: array<string, string>}>> $properties */
    private function mapEvent(array $properties, string $city, \DateTimeZone $tz): ?ImportedEvent
    {
        $uid = $this->text($properties, 'UID');
        $title = $this->text($properties, 'SUMMARY');
        $startProperty = $properties['DTSTART'][0] ?? null;
        $start = $startProperty !== null ? $this->date($startProperty, $tz) : null;
        if ($uid === '' || $title === '' || $startProperty === null || $start === null) {
            return null;
        }

        $allDay = $this->isDateOnly($startProperty);
        $endProperty = $properties['DTEND'][0] ?? null;
        $end = $endProperty !== null ? $this->date($endProperty, $tz) : null;
        // RFC 5545: a date-only DTEND is the day after the last day.
        if ($end !== null && $this->isDateOnly($endProperty)) {
            $end = $end->modify('-1 day');
        }
        if ($end !== null && $end <= $start) {
            $end = null;
        }

        $venue = $this->text($properties, 'X-LOCATION-NAME') ?: $this->text($properties, 'LOCATION');
        $image = $this->image($properties, $start);
        $description = trim((string) preg_replace('/\n{3,}/', "\n\n", $this->multilineText($properties, 'DESCRIPTION')));
        $categories = $this->categories($properties);

        return new ImportedEvent(
            title: $title,
            startsAt: $start,
            endsAt: $end,
            allDay: $allDay,
            description: $description !== '' ? $description : null,
            venueName: $venue !== '' ? $venue : null,
            city: $this->city($this->text($properties, 'X-LOCALITY'), $city),
            locationText: $this->locationText($properties, $venue),
            sourceUrl: $this->detailUrl($properties, $start) ?? $this->website($properties) ?? self::CALENDAR_URL,
            imageUrl: $image['url'] ?? null,
            price: $this->price($this->text($properties, 'X-PRICE')),
            externalId: $uid,
            raw: ['uid' => $uid, 'categories' => $this->labels($properties)],
            categorySlugs: $categories,
            imageCredit: $image['credit'] ?? null,
        );
    }

    /**
     * The town is spelled in several ways ("Rheda - Wiedenbrück", "Rheda
     * Wiedenbrück"); only a genuinely different place overrides the city.
     */
    private function city(string $locality, string $city): string
    {
        $normalized = ImportedEvent::normalize($locality);
        if ($normalized === '' || str_contains($normalized, 'rheda') || str_contains($normalized, 'wiedenbr')) {
            return $city;
        }

        return $locality;
    }

    /** @param array<string, list<array{value: string, params: array<string, string>}>> $properties */
    private function locationText(array $properties, string $venue): ?string
    {
        $parts = array_filter([
            $venue,
            $this->text($properties, 'X-STREET-ADDRESS'),
            trim($this->text($properties, 'X-POSTAL-CODE').' '.$this->text($properties, 'X-LOCALITY')),
        ], static fn (string $part) => $part !== '');

        return $parts === [] ? null : mb_substr(implode(', ', $parts), 0, 255);
    }

    /**
     * The export does not name an event's page on the town's website, but the
     * image lives in that page's folder ("/kalender/termine/stadthalle/
     * 2027-04-15-title/image.jpg"). Only trusted when the folder carries the
     * event's own date: images are reused across events.
     *
     * @param array<string, list<array{value: string, params: array<string, string>}>> $properties
     */
    private function detailUrl(array $properties, \DateTimeImmutable $start): ?string
    {
        $pattern = '#^'.preg_quote(self::BASE_URL, '#').'/kalender/(?:[a-z0-9._-]+/)*'.$start->format('Y-m-d').'-[^/?\#]+/#i';
        foreach ($properties['ATTACH'] ?? [] as $attachment) {
            if (preg_match($pattern, trim($attachment['value']), $m) === 1) {
                return $m[0];
            }
        }

        return null;
    }

    /**
     * The event's own website (ticket shop, organizer's page), where given.
     *
     * @param array<string, list<array{value: string, params: array<string, string>}>> $properties
     */
    private function website(array $properties): ?string
    {
        $url = $this->text($properties, 'URL');

        return preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /**
     * First image of the event; one from the event's own page wins over a
     * reused one (a broadcaster's logo next to the artist's photo).
     *
     * @param array<string, list<array{value: string, params: array<string, string>}>> $properties
     *
     * @return array{url: string, credit: ?string}|null
     */
    private function image(array $properties, \DateTimeImmutable $start): ?array
    {
        $images = [];
        foreach ($properties['ATTACH'] ?? [] as $attachment) {
            $url = trim($attachment['value']);
            $type = strtolower($attachment['params']['FMTTYPE'] ?? '');
            if (preg_match('#^https?://#i', $url) !== 1 || ($type !== '' && !str_starts_with($type, 'image/'))) {
                continue;
            }
            $credit = trim((string) preg_replace('/\s+/u', ' ', $attachment['params']['X-COPYRIGHT'] ?? ''));
            // A contact address is no credit.
            if (preg_match('/\S+@\S+\.\S+/', $credit) === 1) {
                $credit = '';
            }
            $image = ['url' => $url, 'credit' => $credit !== '' ? $credit : null];
            if (str_contains($url, '/'.$start->format('Y-m-d').'-')) {
                return $image;
            }
            $images[] = $image;
        }

        return $images[0] ?? null;
    }

    /** "Keine Angabe" is the form's default and says nothing. */
    private function price(string $price): ?string
    {
        return match (mb_strtolower($price)) {
            '', 'keine angabe' => null,
            'frei', 'kostenlos', 'eintritt frei' => 'Eintritt frei',
            default => $price,
        };
    }

    /**
     * @param array<string, list<array{value: string, params: array<string, string>}>> $properties
     *
     * @return list<string>
     */
    private function categories(array $properties): array
    {
        $slugs = [];
        foreach ($this->labels($properties) as $label) {
            $tag = mb_strtolower($label);
            if (isset(self::TAG_MAP[$tag])) {
                $slugs[] = self::TAG_MAP[$tag];
            }
            if (\in_array($tag, self::FAMILY_TAGS, true)) {
                $slugs[] = 'familie';
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * The CATEGORIES labels, split on unescaped commas only: the section
     * "Umwelt\, Bauen & Verkehr" is one label.
     *
     * @param array<string, list<array{value: string, params: array<string, string>}>> $properties
     *
     * @return list<string>
     */
    private function labels(array $properties): array
    {
        $labels = [];
        foreach ($properties['CATEGORIES'] ?? [] as $property) {
            foreach (preg_split('/(?<!\\\\),/', $property['value']) ?: [] as $label) {
                $label = trim($this->unescape($label));
                if ($label !== '') {
                    $labels[] = $label;
                }
            }
        }

        return array_values(array_unique($labels));
    }

    /** @param array{value: string, params: array<string, string>} $property */
    private function isDateOnly(array $property): bool
    {
        return ($property['params']['VALUE'] ?? null) === 'DATE' || preg_match('/^\d{8}$/', trim($property['value'])) === 1;
    }

    /** @param array{value: string, params: array<string, string>} $property */
    private function date(array $property, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})\d{2}(Z)?)?$/', trim($property['value']), $m, \PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $zone = $tz;
        if ($m[6] !== null) {
            $zone = new \DateTimeZone('UTC');
        } elseif (isset($property['params']['TZID'])) {
            try {
                $zone = new \DateTimeZone($property['params']['TZID']);
            } catch (\Exception) {
                // Unknown zone name: the calendar is local, keep Europe/Berlin.
            }
        }

        return SafeDate::create((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), $zone)?->setTimezone($tz);
    }

    /**
     * Single-line text of a property's first occurrence.
     *
     * @param array<string, list<array{value: string, params: array<string, string>}>> $properties
     */
    private function text(array $properties, string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->multilineText($properties, $name)));
    }

    /** @param array<string, list<array{value: string, params: array<string, string>}>> $properties */
    private function multilineText(array $properties, string $name): string
    {
        return trim($this->unescape($properties[$name][0]['value'] ?? ''));
    }

    private function unescape(string $value): string
    {
        return strtr($value, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\"' => '"', '\\\\' => '\\']);
    }
}
