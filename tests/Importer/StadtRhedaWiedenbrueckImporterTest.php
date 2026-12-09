<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\StadtRhedaWiedenbrueckImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StadtRhedaWiedenbrueckImporterTest extends TestCase
{
    private const BASE = 'https://www.rheda-wiedenbrueck.de';

    /** @return list<ImportedEvent> */
    private function import(string $body): array
    {
        $source = new Source('flora', 'Flora', SourceType::Ics, new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));

        return iterator_to_array((new StadtRhedaWiedenbrueckImporter(new MockHttpClient([new MockResponse($body)])))->import($source), false);
    }

    private function calendar(string ...$events): string
    {
        return "BEGIN:VCALENDAR\r\nPRODID:-//IONAS//TVM//DE\r\nVERSION:2.0\r\n"
            ."BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:18930401T000000\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            .implode('', $events)."END:VCALENDAR\r\n";
    }

    /** @param list<string> $lines */
    private function event(string $uid, string $title, array $lines): string
    {
        return "BEGIN:VEVENT\r\n".implode("\r\n", ['UID:'.$uid, 'SUMMARY:'.$title, ...$lines])."\r\nEND:VEVENT\r\n";
    }

    /** @return list<string> */
    private function timed(\DateTimeImmutable $start, string $duration = '+2 hours'): array
    {
        return [
            'DTSTART;TZID=Europe/Berlin:'.$start->format('Ymd\THis'),
            'DTEND;TZID=Europe/Berlin:'.$start->modify($duration)->format('Ymd\THis'),
        ];
    }

    private function day(string $offset): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today '.$offset, new \DateTimeZone('Europe/Berlin'));
    }

    public function testMapsAnEveningInTheTownHall(): void
    {
        $start = $this->day('+30 days')->setTime(20, 0);
        $date = $start->format('Y-m-d');

        $events = $this->import($this->calendar($this->event('1b2c3d4e-0000-4000-8000-000000000001:'.$date, 'Erika Beispiel: Alles\, was geht', [
            ...$this->timed($start),
            'DESCRIPTION:Comedy\n\n\n\nEin Abend voller Pointen\, garantiert erfunden',
            // A folded line: the leading space belongs to the folding.
            '  und über zwei Zeilen gefaltet.',
            'LOCATION:Stadthalle',
            'X-LOCATION-NAME:Stadthalle',
            'X-STREET-ADDRESS:Musterstraße 1',
            'X-POSTAL-CODE:33378',
            'X-LOCALITY:Rheda - Wiedenbrück',
            'X-IONAS-CATEGORY:Kunst & Kultur',
            'CATEGORIES:Kunst & Kultur,Highlight,Comedy',
            'ATTACH;FMTTYPE=image/jpeg;X-COPYRIGHT="Foto: Atelier Muster; Köln":'.self::BASE.'/kalender/termine/stadthalle/'.$date.'-erika-beispiel/erika.jpg?cid=a.b',
            'X-PRICE:15 €',
        ])));

        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame('Erika Beispiel: Alles, was geht', $event->title);
        self::assertSame($start->format('Y-m-d H:i e'), $event->startsAt->format('Y-m-d H:i e'));
        self::assertSame($start->modify('+2 hours')->format('Y-m-d H:i'), $event->endsAt?->format('Y-m-d H:i'));
        self::assertFalse($event->allDay);
        self::assertSame("Comedy\n\nEin Abend voller Pointen, garantiert erfunden und über zwei Zeilen gefaltet.", $event->description);
        self::assertSame('Stadthalle', $event->venueName);
        self::assertSame('Rheda-Wiedenbrück', $event->city);
        self::assertSame('Stadthalle, Musterstraße 1, 33378 Rheda - Wiedenbrück', $event->locationText);
        self::assertSame(self::BASE.'/kalender/termine/stadthalle/'.$date.'-erika-beispiel/', $event->sourceUrl);
        self::assertSame(self::BASE.'/kalender/termine/stadthalle/'.$date.'-erika-beispiel/erika.jpg?cid=a.b', $event->imageUrl);
        self::assertSame('Foto: Atelier Muster; Köln', $event->imageCredit);
        self::assertSame('15 €', $event->price);
        self::assertSame(['buehne'], $event->allCategorySlugs());
        self::assertSame('1b2c3d4e-0000-4000-8000-000000000001:'.$date, $event->externalId);
    }

    public function testPastEventsAreDroppedButARunningOneStays(): void
    {
        $events = $this->import($this->calendar(
            $this->event('past:1', 'Vorbei', $this->timed($this->day('-40 days')->setTime(19, 0))),
            $this->event('running:1', 'Eisbahn', [
                'DTSTART;VALUE=DATE:'.$this->day('-20 days')->format('Ymd'),
                'DTEND;VALUE=DATE:'.$this->day('+11 days')->format('Ymd'),
            ]),
            $this->event('ended:1', 'Ausstellung von gestern', [
                'DTSTART;VALUE=DATE:'.$this->day('-20 days')->format('Ymd'),
                // Exclusive end: the last day was yesterday.
                'DTEND;VALUE=DATE:'.$this->day('')->format('Ymd'),
            ]),
            $this->event('future:1', 'Kommt noch', $this->timed($this->day('+3 days')->setTime(19, 0))),
        ));

        self::assertSame(['Eisbahn', 'Kommt noch'], array_map(static fn (ImportedEvent $e) => $e->title, $events));
        self::assertTrue($events[0]->allDay);
        self::assertSame($this->day('-20 days')->format('Y-m-d H:i'), $events[0]->startsAt->format('Y-m-d H:i'));
        // The date-only end is exclusive in the export, inclusive for us.
        self::assertSame($this->day('+10 days')->format('Y-m-d'), $events[0]->endsAt?->format('Y-m-d'));
    }

    public function testASingleAllDayEventHasNoEnd(): void
    {
        $day = $this->day('+5 days');

        $events = $this->import($this->calendar($this->event('day:1', 'Frühlingsmarkt', [
            'DTSTART;VALUE=DATE:'.$day->format('Ymd'),
            'DTEND;VALUE=DATE:'.$day->modify('+1 day')->format('Ymd'),
            'CATEGORIES:Freizeit & Tourismus,Markt',
            'X-PRICE:Frei',
        ])));

        self::assertTrue($events[0]->allDay);
        self::assertNull($events[0]->endsAt);
        self::assertSame('Eintritt frei', $events[0]->price);
        self::assertSame(['markt'], $events[0]->allCategorySlugs());
    }

    public function testTheReminderDoesNotReplaceTheDescription(): void
    {
        $events = $this->import($this->calendar($this->event('alarm:1', 'Kinderkonzert Kunterbunt', [
            ...$this->timed($this->day('+8 days')->setTime(15, 30), '+1 hour'),
            'DESCRIPTION:Musik zum Mitmachen',
            'CATEGORIES:Kunst & Kultur,Kinderkonzert',
            'X-PRICE:Keine Angabe',
            'BEGIN:VALARM',
            'TRIGGER:-P3D',
            'ACTION:DISPLAY',
            'DESCRIPTION:Benachrichtigung',
            'END:VALARM',
        ])));

        self::assertSame('Musik zum Mitmachen', $events[0]->description);
        self::assertSame(['musik', 'familie'], $events[0]->allCategorySlugs());
        self::assertNull($events[0]->price);
    }

    public function testNoContactDataLeavesTheImporter(): void
    {
        $events = $this->import($this->calendar($this->event('contact:1', 'Offener Stricktreff', [
            ...$this->timed($this->day('+4 days')->setTime(18, 0)),
            'X-LOCATION-NAME:Bürgerhaus',
            'ORGANIZER;CN=Max Mustermann:mailto:max@example.org',
            'X-ORGANIZER-NAME:Max Mustermann',
            'X-ORGANIZER-EMAIL:max@example.org',
            'X-ORGANIZER-TELEPHONE:05555 123456',
            'X-ORGANIZER-FAXNUMBER:05555 123457',
            'X-ORGANIZER-ADDRESS-STREET:Privatweg 7',
            'CONTACT:erika@example.org',
            'X-CONTACT-EMAIL:erika@example.org',
            'ATTACH;X-COPYRIGHT="max@example.org":'.self::BASE.'/dateien/allgemein/wolle.jpg',
        ])));

        self::assertCount(1, $events);
        self::assertNull($events[0]->organizer);
        self::assertNull($events[0]->imageCredit);
        $dump = (string) json_encode(get_object_vars($events[0]), \JSON_UNESCAPED_UNICODE);
        foreach (['example.org', 'Mustermann', '05555', 'Privatweg'] as $needle) {
            self::assertStringNotContainsString($needle, $dump);
        }
    }

    public function testFallsBackToTheEventsWebsiteAndThenToTheCalendar(): void
    {
        $start = $this->day('+12 days')->setTime(19, 0);

        $events = $this->import($this->calendar(
            // Reused image from another event's page: no detail page of its own.
            $this->event('url:1', 'Lesung im Kloster', [
                ...$this->timed($start),
                'URL:https://example.org/lesung/?a=1&b=2',
                'ATTACH;FMTTYPE=image/png:'.self::BASE.'/kalender/termine/feste/2020-01-01-altes-fest/logo.png',
            ]),
            $this->event('url:2', 'Ohne alles', $this->timed($start)),
        ));

        self::assertSame('https://example.org/lesung/?a=1&b=2', $events[0]->sourceUrl);
        self::assertSame(self::BASE.'/kalender/termine/feste/2020-01-01-altes-fest/logo.png', $events[0]->imageUrl);
        self::assertSame(self::BASE.'/veranstaltungen/', $events[1]->sourceUrl);
        self::assertNull($events[1]->imageUrl);
    }

    public function testTheEventsOwnImageWinsOverAReusedOne(): void
    {
        $start = $this->day('+20 days')->setTime(20, 0);
        $date = $start->format('Y-m-d');

        $events = $this->import($this->calendar($this->event('img:1', 'Jahresrückblick', [
            ...$this->timed($start),
            'ATTACH;FMTTYPE=image/jpeg:'.self::BASE.'/kalender/termine/stadthalle/reihe/2020-02-02-anderer-abend/sender-logo.jpg',
            'ATTACH;FMTTYPE=image/jpeg;X-COPYRIGHT=Atelier Muster:'.self::BASE.'/kalender/termine/stadthalle/reihe/'.$date.'-jahresrueckblick/buehne.jpg',
        ])));

        self::assertStringEndsWith('/buehne.jpg', (string) $events[0]->imageUrl);
        self::assertSame('Atelier Muster', $events[0]->imageCredit);
        self::assertSame(self::BASE.'/kalender/termine/stadthalle/reihe/'.$date.'-jahresrueckblick/', $events[0]->sourceUrl);
    }

    public function testRepeatedDatesStayApartAndAnotherTownKeepsItsName(): void
    {
        $first = $this->day('+6 days')->setTime(10, 0);
        $second = $first->modify('+7 days');

        $events = $this->import($this->calendar(
            $this->event('serie:'.$first->format('Y-m-d'), 'Stadtführung', [...$this->timed($first), 'CATEGORIES:Umwelt\, Bauen & Verkehr,Führung']),
            $this->event('serie:'.$second->format('Y-m-d'), 'Stadtführung', [...$this->timed($second), 'X-LOCALITY:Musterdorf']),
            // The same date twice in one answer is one event.
            $this->event('serie:'.$second->format('Y-m-d'), 'Stadtführung', $this->timed($second)),
        ));

        self::assertCount(2, $events);
        self::assertNotSame($events[0]->externalId, $events[1]->externalId);
        self::assertSame(['Umwelt, Bauen & Verkehr', 'Führung'], $events[0]->raw['categories']);
        self::assertSame(['bildung'], $events[0]->allCategorySlugs());
        self::assertSame('Rheda-Wiedenbrück', $events[0]->city);
        self::assertSame('Musterdorf', $events[1]->city);
    }

    public function testAnEventWithoutUidOrStartIsSkipped(): void
    {
        $start = $this->day('+2 days')->setTime(19, 0);

        $events = $this->import($this->calendar(
            "BEGIN:VEVENT\r\nSUMMARY:Ohne Kennung\r\n".implode("\r\n", $this->timed($start))."\r\nEND:VEVENT\r\n",
            $this->event('bad:1', 'Unmögliches Datum', ['DTSTART;TZID=Europe/Berlin:20270231T190000']),
            $this->event('ok:1', 'Gültig', $this->timed($start)),
        ));

        self::assertSame(['Gültig'], array_map(static fn (ImportedEvent $e) => $e->title, $events));
    }

    public function testAnErrorPageThrowsInsteadOfLookingEmpty(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->import('<!doctype html><html><body>Wartungsarbeiten</body></html>');
    }

    public function testACalendarWithoutEventsThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->import($this->calendar());
    }
}
