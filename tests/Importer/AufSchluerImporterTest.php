<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\AufSchluerImporter;
use App\Importer\ImportedEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AufSchluerImporterTest extends TestCase
{
    public function testMapsOneDateOfAnEvent(): void
    {
        $events = $this->import([$this->entry()]);

        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame('Hofkonzert', $event->title);
        self::assertSame('2027-05-14 19:30', $event->startsAt->format('Y-m-d H:i'));
        self::assertSame('2027-05-14 22:00', $event->endsAt?->format('Y-m-d H:i'));
        self::assertFalse($event->allDay);
        self::assertSame("Sommer im Hof\n\nErster Absatz.\nZweite Zeile.\n\nZweiter Absatz.", $event->description);
        self::assertSame('Innenstadt', $event->venueName);
        self::assertSame('Musterhof, Beispielweg 1, 33330 Gütersloh', $event->locationText);
        self::assertSame('Gütersloh', $event->city);
        self::assertSame('https://veranstaltungen-gt.de/events/view/900', $event->sourceUrl);
        self::assertSame('https://veranstaltungen-gt.de/img/events/event900.jpg', $event->imageUrl);
        self::assertSame('© Erika Beispiel (CC BY-SA 4.0)', $event->imageCredit);
        self::assertSame('12 Euro', $event->price);
        self::assertSame('auf_schluer:t7001', $event->externalId);
        self::assertSame(['musik'], $event->allCategorySlugs());
    }

    public function testNeverCarriesTheSubmittersContactData(): void
    {
        $events = $this->import([$this->entry()]);

        $dump = json_encode(get_object_vars($events[0]), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Max Einreicher', $dump);
        self::assertStringNotContainsString('0123', $dump);
        self::assertStringNotContainsString('einreicher@example.org', $dump);
    }

    public function testEveryDateOfAnEventBecomesItsOwnEntryAndRepeatsAreDropped(): void
    {
        $events = $this->import([
            $this->entry(),
            $this->entry(time: ['id' => '7002', 'from' => '2027-05-15 19:30:00', 'to' => '2027-05-15 22:00:00']),
            $this->entry(),
        ]);

        self::assertSame(['auf_schluer:t7001', 'auf_schluer:t7002'], array_map(static fn (ImportedEvent $e) => $e->externalId, $events));
    }

    public function testFreeEventsAllDayDatesAndMissingCredits(): void
    {
        $events = $this->import([$this->entry(
            time: ['from' => '2027-06-01 00:00:00', 'to' => '2027-06-03 00:00:00'],
            event: ['eventprice' => '', 'is_gratis' => true, 'caption' => '', 'license' => null, 'address_addition' => '', 'sublocation' => 'Foyer',
                'Category' => [['name' => 'Sonstiges']]],
        )]);

        self::assertTrue($events[0]->allDay);
        self::assertSame('Eintritt frei', $events[0]->price);
        self::assertNull($events[0]->imageCredit);
        self::assertSame('Innenstadt, Foyer', $events[0]->locationText);
        self::assertSame(['sonstiges'], $events[0]->allCategorySlugs());
    }

    public function testAnAddressInTheCaptionIsNotACredit(): void
    {
        $events = $this->import([$this->entry(event: ['caption' => 'kontakt@example.org', 'license' => 'CC_BY_4.0'])]);

        self::assertSame('veranstaltungen-gt.de (CC BY 4.0)', $events[0]->imageCredit);
    }

    public function testNonPublicEntriesAreSkipped(): void
    {
        self::assertSame([], $this->import([$this->entry(event: ['is_public' => false])]));
    }

    public function testFollowsThePagesTheAnswerAnnounces(): void
    {
        $requested = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;
            $page = \count($requested);

            return new MockResponse(json_encode([
                'times' => [$this->entry(time: ['id' => (string) (8000 + $page)])],
                'paging' => ['page' => $page, 'nextPage' => $page < 3],
            ], \JSON_THROW_ON_ERROR));
        });

        $events = iterator_to_array((new AufSchluerImporter($http))->import($this->source()), false);

        self::assertCount(3, $requested);
        self::assertStringEndsWith('/limit:500/page:1.json', $requested[0]);
        self::assertStringEndsWith('/limit:500/page:3.json', $requested[2]);
        self::assertSame(
            ['auf_schluer:t8001', 'auf_schluer:t8002', 'auf_schluer:t8003'],
            array_map(static fn (ImportedEvent $e) => $e->externalId, $events),
        );
    }

    public function testAFullAnswerThatDoesNotSayWhetherMoreFollowsFails(): void
    {
        $full = array_fill(0, 500, $this->entry());
        $importer = new AufSchluerImporter(new MockHttpClient([new MockResponse(json_encode(['times' => $full], \JSON_THROW_ON_ERROR))]));

        $this->expectException(\RuntimeException::class);
        iterator_to_array($importer->import($this->source()), false);
    }

    public function testFewerDifferentDatesThanAnnouncedFail(): void
    {
        $http = new MockHttpClient(function (): MockResponse {
            static $page = 0;
            ++$page;

            // The same date on both pages: another one got lost in between.
            return new MockResponse(json_encode([
                'times' => [$this->entry(time: ['id' => '8001'])],
                'paging' => ['count' => 2, 'nextPage' => $page < 2],
            ], \JSON_THROW_ON_ERROR));
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('announced 2 entries, 1 different');
        iterator_to_array((new AufSchluerImporter($http))->import($this->source()), false);
    }

    public function testPagingThatNeverEndsFails(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => new MockResponse(json_encode([
            'times' => [$this->entry()],
            'paging' => ['nextPage' => true],
        ], \JSON_THROW_ON_ERROR)));

        $this->expectException(\RuntimeException::class);
        iterator_to_array((new AufSchluerImporter($http))->import($this->source()), false);
    }

    public function testAnUnreadableAnswerFailsInsteadOfReportingZero(): void
    {
        $importer = new AufSchluerImporter(new MockHttpClient([new MockResponse('<html>Wartung</html>')]));

        $this->expectException(\RuntimeException::class);
        iterator_to_array($importer->import($this->source()), false);
    }

    /**
     * Invented data in the shape of the interface.
     *
     * @param array<string, mixed> $time
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function entry(array $time = [], array $event = []): array
    {
        return [
            'Time' => $time + ['id' => '7001', 'from' => '2027-05-14 19:30:00', 'to' => '2027-05-14 22:00:00', 'event_id' => '900', 'extid' => null],
            'Event' => $event + [
                'id' => '900',
                'title' => 'Hofkonzert',
                'subtitle' => 'Sommer im Hof',
                'caption' => 'Bild: © Erika Beispiel',
                'description' => "Erster Absatz.\r\nZweite Zeile.\r\n\r\n\r\n\r\nZweiter Absatz.\r\n",
                'eventprice' => '12 Euro',
                'is_gratis' => false,
                'sublocation' => '',
                'address_addition' => "Musterhof, Beispielweg 1,\r\n33330 Gütersloh\r\n",
                'url' => 'https://example.org/hofkonzert',
                'is_public' => true,
                'img_name' => 'event900.jpg',
                'license' => 'CC_BY-SA_4.0',
                'submitter_name' => 'Max Einreicher',
                'submitter_phone' => '0123 456789',
                'submitter_email' => 'einreicher@example.org',
                'Location' => ['id' => '6', 'name' => 'Innenstadt', 'address' => '33330 Gütersloh'],
                'Category' => [['name' => 'Konzerte und Parties'], ['name' => 'Sonstiges']],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $times
     *
     * @return list<ImportedEvent>
     */
    private function import(array $times): array
    {
        $importer = new AufSchluerImporter(new MockHttpClient([new MockResponse(json_encode(['times' => $times], \JSON_THROW_ON_ERROR))]));

        return iterator_to_array($importer->import($this->source()), false);
    }

    private function source(): Source
    {
        return new Source('auf_schluer', 'Auf Schlür', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
    }
}
