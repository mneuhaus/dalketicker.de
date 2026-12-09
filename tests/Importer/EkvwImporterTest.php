<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\EkvwImporter;
use App\Importer\ImportedEvent;
use App\Service\CityNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EkvwImporterTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $queries = [];

    /**
     * @param array<string, mixed> $config
     *
     * @return list<ImportedEvent>
     */
    private function import(string $events, array $config = ['region' => 19032]): array
    {
        $region = (new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'))
            ->setCities(['Gütersloh', 'Rheda-Wiedenbrück', 'Herzebrock-Clarholz']);
        $source = new Source('ekvw', 'Kirchenkreis', SourceType::Html, $region);
        $source->setConfig($config);

        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($events): MockResponse {
            $this->queries[] = $options['query'];
            $count = substr_count($events, '<Veranstaltung>');

            return new MockResponse('<?xml version="1.0" encoding="UTF-8"?><root><Export><meta><totalItems>'.$count.'</totalItems></meta>'.$events.'</Export></root>');
        });

        return iterator_to_array((new EkvwImporter($http, new CityNormalizer()))->import($source), false);
    }

    /** @param array<string, string> $fields */
    private function event(array $fields = []): string
    {
        $fields += [
            'ID' => '1001',
            'START' => '2027-03-06 19:00:00',
            'END' => '0000-00-00 00:00:00',
            'END_RFC' => '2027-03-06T20:00:00.000+01:00',
            '_event_ID' => '500',
            '_event_TITLE' => 'Orgelkonzert',
            '_event_EVENTTYPE' => 'Konzerte / Theater / Musik',
            '_event_DESTINATION' => 'öffentlich',
            '_event_LINK' => 'https://example.org/orgelkonzert',
            '_place_NAME' => 'Musterkirche, Kirchraum',
            '_place_CITY' => 'Rheda-Wiedenbrück',
            '_user_REALNAME' => 'Ev. Mustergemeinde',
            '_user_EMAIL' => 'pfarrer@example.org',
            '_user_CONTACT' => 'Tel.: 000',
        ];
        $xml = '';
        foreach ($fields as $name => $value) {
            $xml .= '<'.$name.'>'.htmlspecialchars($value, \ENT_XML1).'</'.$name.'>';
        }

        return '<Veranstaltung>'.$xml.'</Veranstaltung>';
    }

    public function testMapsAConcert(): void
    {
        $events = $this->import($this->event());

        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame('Orgelkonzert', $event->title);
        self::assertSame('2027-03-06 19:00 Europe/Berlin', $event->startsAt->format('Y-m-d H:i e'));
        self::assertSame('Musterkirche', $event->venueName);
        self::assertSame('Rheda-Wiedenbrück', $event->city);
        self::assertSame('musik', $event->categorySlug);
        self::assertSame('Ev. Mustergemeinde', $event->organizer);
        self::assertSame('https://example.org/orgelkonzert', $event->sourceUrl);
        self::assertSame('ekvw:1001', $event->externalId);
    }

    public function testTheInventedEndIsIgnoredAndARealOneKept(): void
    {
        $events = $this->import(
            $this->event().$this->event(['ID' => '1002', 'END' => '2027-03-06 21:30:00']),
        );

        self::assertNull($events[0]->endsAt);
        self::assertSame('21:30', $events[1]->endsAt?->format('H:i'));
    }

    public function testContactDataNeverEndsUpInTheEvent(): void
    {
        $serialized = json_encode($this->import($this->event())[0]);

        self::assertIsString($serialized);
        self::assertStringNotContainsString('pfarrer@', $serialized);
        self::assertStringNotContainsString('Tel.:', $serialized);
    }

    public function testPlacesOutsideTheTickersTownsAreDropped(): void
    {
        $events = $this->import(
            $this->event(['ID' => '1', '_place_CITY' => 'Beckum'])
            .$this->event(['ID' => '2', '_place_CITY' => 'Gütersloh-Isselhorst']),
        );

        self::assertCount(1, $events);
        self::assertSame('Gütersloh', $events[0]->city);
    }

    public function testTwoSlotsOfOneEventOnTheSameDayStayTwoEvents(): void
    {
        $events = $this->import(
            $this->event(['ID' => '11', '_event_ID' => '77', 'START' => '2026-12-23 16:30:00'])
            .$this->event(['ID' => '12', '_event_ID' => '77', 'START' => '2026-12-23 20:00:00']),
        );

        self::assertSame(['ekvw:11', 'ekvw:12'], array_map(static fn (ImportedEvent $e) => $e->externalId, $events));
    }

    public function testInternalEventsAreSkipped(): void
    {
        self::assertSame([], $this->import($this->event(['_event_DESTINATION' => 'intern'])));
    }

    public function testQueriesTheConfiguredRegionAndTypesFromToday(): void
    {
        $this->import($this->event(), ['region' => 19032, 'eventTypes' => [4, 6], 'months' => 6]);

        self::assertCount(2, $this->queries);
        self::assertSame([4, 6], array_column($this->queries, 'eventtype'));
        self::assertSame(19032, $this->queries[0]['region']);
        self::assertSame((new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d'), $this->queries[0]['start']);
    }

    public function testMissingRegionIsAConfigurationError(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->import($this->event(), []);
    }

    public function testUnparseableAnswerThrowsInsteadOfYieldingNothing(): void
    {
        $region = new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de');
        $source = (new Source('ekvw', 'Kirchenkreis', SourceType::Html, $region))->setConfig(['region' => 19032]);
        $importer = new EkvwImporter(new MockHttpClient([new MockResponse('<html><body>Wartung</body></html>')]), new CityNormalizer());

        $this->expectException(\RuntimeException::class);
        iterator_to_array($importer->import($source), false);
    }
}
