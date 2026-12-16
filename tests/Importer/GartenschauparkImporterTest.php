<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\GartenschauparkImporter;
use App\Importer\ImportedEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * All titles, dates and paths below are invented; only the markup follows the
 * calendar's real structure.
 */
final class GartenschauparkImporterTest extends TestCase
{
    private const LIST_URL = 'https://www.gartenschaupark-rietberg.de/veranstaltungen/veranstaltungen-konzerte-feste-etc.html';
    private const EVENT_PATH = '/veranstaltungen/veranstaltungen-konzerte-feste-etc/event/';

    public function testReadsASingleRowWithAllItsFields(): void
    {
        $events = $this->import([
            $this->page([$this->row('2031-06-14T11:00', 'Seifenkistenfest', 'seifenkistenfest-101', end: '2031-06-14T18:00')]),
        ]);

        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame('Seifenkistenfest', $event->title);
        self::assertSame('2031-06-14 11:00:00', $event->startsAt->format('Y-m-d H:i:s'));
        self::assertSame('2031-06-14 18:00', $event->endsAt?->format('Y-m-d H:i'));
        self::assertFalse($event->allDay);
        self::assertSame('Musterpark - Wiese', $event->venueName);
        self::assertSame('Rietberg', $event->city);
        self::assertSame('familie', $event->categorySlug);
        self::assertSame('https://www.gartenschaupark-rietberg.de'.self::EVENT_PATH.'seifenkistenfest-101.html', $event->sourceUrl);
        self::assertSame('https://www.gartenschaupark-rietberg.de/fileadmin/_processed_/seifenkistenfest-101.jpg', $event->imageUrl);
        self::assertSame('gartenschaupark:seifenkistenfest-101', $event->externalId);
        self::assertNull($event->imageCredit);
    }

    public function testNamesThePhotographerCaptionedUnderTheImage(): void
    {
        $row = str_replace(
            ' alt="" /></a></div>',
            ' alt="" /></a><figcaption>Foto: Erika Beispiel</figcaption></div>',
            $this->row('2031-06-14T11:00', 'Seifenkistenfest', 'seifenkistenfest-101'),
        );

        $events = $this->import([$this->page([$row])]);

        self::assertSame('Erika Beispiel', $events[0]->imageCredit);
    }

    public function testFollowsThePaginationAnchorsAndMergesARunAcrossPages(): void
    {
        $page2 = '/veranstaltungen/veranstaltungen-konzerte-feste-etc.html?tx_cyteventcalendar_calendarlist%5Bpage%5D=2&cHash=abc123';
        $requested = [];

        $events = $this->import([
            $this->page([
                $this->row('2031-07-01T12:00', 'Wasserwoche', 'wasserwoche-201', end: '2031-07-01T19:00'),
                $this->row('2031-07-02T12:00', 'Wasserwoche', 'wasserwoche-202', end: '2031-07-02T19:00'),
            ], pager: [1 => self::LIST_URL.'?page=1', 2 => $page2], current: 1),
            $this->page([
                $this->row('2031-07-03T12:00', 'Wasserwoche', 'wasserwoche-203', end: '2031-07-03T19:00'),
                $this->row('2031-07-20T20:00', 'Sommerkonzert', 'sommerkonzert-210'),
            ], pager: [1 => self::LIST_URL.'?page=1', 2 => $page2], current: 2),
        ], $requested);

        self::assertSame([self::LIST_URL, 'https://www.gartenschaupark-rietberg.de'.$page2], $requested);
        self::assertSame(['Wasserwoche', 'Sommerkonzert'], array_map(static fn (ImportedEvent $e) => $e->title, $events));

        $run = $events[0];
        self::assertSame('2031-07-01 12:00', $run->startsAt->format('Y-m-d H:i'));
        self::assertSame('2031-07-03 19:00', $run->endsAt?->format('Y-m-d H:i'));
        // Link of the next day to come, identity of the last day of the run.
        self::assertStringEndsWith('wasserwoche-201.html', (string) $run->sourceUrl);
        self::assertSame('gartenschaupark:wasserwoche-203', $run->externalId);
        self::assertSame(3, $run->raw['days']);
    }

    public function testARunKeepsItsExternalIdWhenPastDaysLeaveTheList(): void
    {
        $rows = [
            $this->row('2031-07-01T12:00', 'Wasserwoche', 'wasserwoche-201'),
            $this->row('2031-07-02T12:00', 'Wasserwoche', 'wasserwoche-202'),
            $this->row('2031-07-03T12:00', 'Wasserwoche', 'wasserwoche-203'),
        ];

        $before = $this->import([$this->page($rows)]);
        $dayLater = $this->import([$this->page(\array_slice($rows, 1))]);

        self::assertCount(1, $dayLater);
        self::assertSame($before[0]->externalId, $dayLater[0]->externalId);
        self::assertSame('2031-07-02', $dayLater[0]->startsAt->format('Y-m-d'));
        // No end time on the rows: the run ends with the start of its last day.
        self::assertSame('2031-07-03 12:00', $dayLater[0]->endsAt?->format('Y-m-d H:i'));
    }

    public function testAGapDayAVenueChangeOrAMonthlyRepeatStartANewEvent(): void
    {
        $events = $this->import([$this->page([
            $this->row('2031-08-01T10:00', 'Huepfwiese', 'huepfwiese-301'),
            $this->row('2031-08-02T10:00', 'Huepfwiese', 'huepfwiese-302'),
            // 3 August is missing.
            $this->row('2031-08-04T10:00', 'Huepfwiese', 'huepfwiese-304'),
            $this->row('2031-08-05T10:00', 'Huepfwiese', 'huepfwiese-305', venue: 'Musterpark - Arena'),
            $this->row('2031-09-07T15:00', 'Figurentheater', 'figurentheater-311'),
            $this->row('2031-10-05T15:00', 'Figurentheater', 'figurentheater-312'),
        ])]);

        self::assertSame(
            [
                'gartenschaupark:huepfwiese-302',
                'gartenschaupark:huepfwiese-304',
                'gartenschaupark:huepfwiese-305',
                'gartenschaupark:figurentheater-311',
                'gartenschaupark:figurentheater-312',
            ],
            array_map(static fn (ImportedEvent $e) => $e->externalId, $events),
        );
        self::assertSame('2031-08-02', $events[0]->endsAt?->format('Y-m-d'));
        self::assertNull($events[1]->endsAt);
    }

    public function testTwoShowingsADayBecomeTwoParallelRuns(): void
    {
        $events = $this->import([$this->page([
            $this->row('2031-04-01T14:30', 'Zeltzauber', 'zeltzauber-401'),
            $this->row('2031-04-01T16:30', 'Zeltzauber', 'zeltzauber-411'),
            $this->row('2031-04-02T14:30', 'Zeltzauber', 'zeltzauber-402'),
            $this->row('2031-04-02T16:30', 'Zeltzauber', 'zeltzauber-412'),
        ])]);

        self::assertCount(2, $events);
        self::assertSame('2031-04-01 14:30', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertSame('2031-04-02 14:30', $events[0]->endsAt?->format('Y-m-d H:i'));
        self::assertSame('gartenschaupark:zeltzauber-402', $events[0]->externalId);
        self::assertSame('2031-04-01 16:30', $events[1]->startsAt->format('Y-m-d H:i'));
        self::assertSame('gartenschaupark:zeltzauber-412', $events[1]->externalId);
    }

    public function testAPageWithoutReadableEventsFailsInsteadOfReportingZero(): void
    {
        $html = '<html><body><ul class="events"><li class="event"><a href="/x.html">Seifenkistenfest</a></li></ul></body></html>';

        $this->expectException(\RuntimeException::class);
        $this->import([$html]);
    }

    public function testAnEmptyFollowUpPageFailsTheWholeRun(): void
    {
        $pager = [1 => self::LIST_URL.'?page=1', 2 => self::LIST_URL.'?page=2'];

        $this->expectException(\RuntimeException::class);
        $this->import([
            $this->page([$this->row('2031-06-14T11:00', 'Seifenkistenfest', 'seifenkistenfest-101')], pager: $pager, current: 1),
            $this->page([], pager: $pager, current: 2),
        ]);
    }

    public function testAFailingFollowUpPageFailsTheWholeRun(): void
    {
        $pager = [1 => self::LIST_URL.'?page=1', 2 => self::LIST_URL.'?page=2'];

        $this->expectException(\RuntimeException::class);
        $this->import([
            $this->page([$this->row('2031-06-14T11:00', 'Seifenkistenfest', 'seifenkistenfest-101')], pager: $pager, current: 1),
            new MockResponse('', ['http_code' => 503]),
        ]);
    }

    /**
     * @param list<string|MockResponse> $pages     responses in request order
     * @param list<string>              $requested filled with the URLs actually requested
     *
     * @return list<ImportedEvent>
     */
    private function import(array $pages, array &$requested = []): array
    {
        $responses = array_map(static fn (string|MockResponse $page) => \is_string($page) ? new MockResponse($page) : $page, $pages);
        $http = new MockHttpClient(static function (string $method, string $url) use (&$responses, &$requested): MockResponse {
            $requested[] = $url;

            return array_shift($responses) ?? throw new \LogicException('Unexpected request to '.$url);
        });

        $source = new Source('gartenschaupark', 'Gartenschaupark Rietberg', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
        $source->setUrl(self::LIST_URL);

        return iterator_to_array((new GartenschauparkImporter($http))->import($source), false);
    }

    /**
     * @param list<string>       $rows
     * @param array<int, string> $pager href by page number
     */
    private function page(array $rows, array $pager = [], int $current = 1): string
    {
        $links = '';
        foreach ($pager as $number => $href) {
            $links .= sprintf(
                '<li%s><a data-page="%d" href="%s">%d</a></li>',
                $number === $current ? ' class="current"' : '',
                $number,
                htmlspecialchars($href),
                $number,
            );
        }

        return sprintf(
            '<html><body><form><ul class="cyt-eventcalendar-list">%s</ul><ul class="cyt-eventcalendar-pagination">%s</ul></form></body></html>',
            implode('', $rows),
            $links,
        );
    }

    private function row(string $start, string $title, string $slug, ?string $end = null, string $venue = 'Musterpark - Wiese'): string
    {
        $href = self::EVENT_PATH.$slug.'.html';

        return sprintf(
            <<<'HTML'
                <li class="cyt-eventcalendar-list-item" itemscope itemtype="http://schema.org/Event">
                  <a href="%1$s"><div class="cyt-eventcalendar-list-item-date"><div class="data"><span class="day">1.</span></div></div></a>
                  <div class="cyt-eventcalendar-list-item-image"><a href="%1$s"><img itemprop="image" src="/fileadmin/_processed_/%2$s.jpg" alt="" /></a></div>
                  <div class="cyt-eventcalendar-list-item-content">
                    <div class="cyt-eventcalendar-list-item-startdate" itemprop="startDate" content="%3$s"><a href="%1$s">Termin</a></div>
                    %4$s
                    <div class="cyt-eventcalendar-list-item-title" itemprop="name"><a href="%1$s">%5$s</a></div>
                    <div class="cyt-eventcalendar-list-item-category"><span>Kinder &amp; Familie</span></div>
                    <div class="additional-information"><div class="location">
                      <div class="cyt-eventcalendar-list-item-location" itemprop="location" itemscope itemtype="http://schema.org/Place">
                        <span class="label">Veranstaltungsort:<br /></span>
                        <span itemprop="name">%6$s</span>
                        <div class="cyt-eventcalendar-list-item-location-address" itemprop="address" itemscope itemtype="http://schema.org/PostalAddress">
                          <div class="address"><span itemprop="streetAddress">Musterweg 1</span><br></div>
                          <div class="zip-city"><span itemprop="postalCode">33397</span> <span itemprop="addressLocality">Rietberg</span></div>
                        </div>
                      </div>
                    </div></div>
                  </div>
                </li>
                HTML,
            $href,
            $slug,
            $start,
            $end !== null ? sprintf('<meta itemprop="endDate" content="%s">', $end) : '',
            $title,
            $venue,
        );
    }
}
