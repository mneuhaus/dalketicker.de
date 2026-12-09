<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\BookingStatus;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\StadtbibRietbergImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StadtbibRietbergImporterTest extends TestCase
{
    private const LIST = 'https://beteiligung.nrw.de/portal/rietberg/beteiligung/themen?thema=7&format=Veranstaltung&sortierung=KALENDARISCH';
    private const DETAIL = 'https://beteiligung.nrw.de/portal/rietberg/beteiligung/themen/';

    public function testReadsAnEventFromListAndDetailPage(): void
    {
        $events = $this->import(
            $this->listPage($this->teaser(900101, 'Vorlesestunde: Drachengeschichten für Kinder von 3 bis 4 Jahren', '13.02.2027 10:30 Uhr', 'Warteliste')),
            [900101 => $this->detailPage('Samstag 13.02.2027 10:30 - 11:15 Uhr', 'Kinderbereich der Stadtbibliothek Rietberg', 'Beispielweg 3, 33397 Rietberg', 'Copyright: Beispielverlag')],
        );

        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame('Vorlesestunde: Drachengeschichten für Kinder von 3 bis 4 Jahren', $event->title);
        self::assertSame('2027-02-13 10:30', $event->startsAt->format('Y-m-d H:i'));
        self::assertSame('2027-02-13 11:15', $event->endsAt?->format('Y-m-d H:i'));
        self::assertFalse($event->allDay);
        self::assertSame('Stadtbibliothek Rietberg', $event->venueName);
        self::assertSame('Rietberg', $event->city);
        self::assertSame('Kinderbereich der Stadtbibliothek Rietberg, Beispielweg 3, 33397 Rietberg', $event->locationText);
        self::assertSame('Wir lesen vor. Danach wird gebastelt.', $event->description);
        self::assertSame('familie', $event->categorySlug);
        self::assertSame(self::DETAIL.'900101', $event->sourceUrl);
        self::assertSame('https://beteiligung.nrw.de/portal/download/resources/beteiligung/900101/teaserbild/1_0/Bild.jpg', $event->imageUrl);
        self::assertSame('Copyright: Beispielverlag', $event->imageCredit);
        self::assertSame(BookingStatus::Waitlist, $event->bookingStatus);
        self::assertSame('stadtbib_rietberg:900101:2027-02-13-1030', $event->externalId);
    }

    public function testEventsHeldElsewhereAreSkipped(): void
    {
        $events = $this->import(
            $this->listPage(
                $this->teaser(900101, 'Bilderbuchkino', '03.03.2027 16:30 Uhr', '6 freie Plätze'),
                $this->teaser(900102, 'Stadtführung für Neubürger', '04.03.2027 18:00 Uhr', '12 freie Plätze'),
            ),
            [
                900101 => $this->detailPage('Mittwoch 03.03.2027 16:30 - 17:00 Uhr', 'Stadtbibliothek Rietberg', 'Beispielweg 3, 33397 Rietberg'),
                900102 => $this->detailPage('Donnerstag 04.03.2027 18:00 - 19:30 Uhr', 'Rathaus', 'Rathausstraße 1, 33397 Rietberg'),
            ],
        );

        self::assertCount(1, $events);
        self::assertSame('Bilderbuchkino', $events[0]->title);
        self::assertSame(BookingStatus::Open, $events[0]->bookingStatus);
    }

    public function testAListOfEventsThatAllTakePlaceElsewhereIsNotAnError(): void
    {
        $events = $this->import(
            $this->listPage($this->teaser(900102, 'Stadtführung für Neubürger', '04.03.2027 18:00 Uhr', '12 freie Plätze')),
            [900102 => $this->detailPage('Donnerstag 04.03.2027 18:00 - 19:30 Uhr', 'Rathaus', 'Rathausstraße 1, 33397 Rietberg')],
        );

        self::assertSame([], $events);
    }

    public function testTheEmptyListMarkerIsNotAnError(): void
    {
        self::assertSame([], $this->import($this->listPage('<div class="ui-datalist-empty-message"></div>'), []));
    }

    public function testAnUnreadableDetailPageOnlyDropsThatEvent(): void
    {
        $events = $this->import(
            $this->listPage(
                $this->teaser(900101, 'Bilderbuchkino', '03.03.2027 16:30 Uhr', 'Warteliste'),
                $this->teaser(900103, 'Mitmachsamstag', '06.03.2027 10:30 Uhr', 'Warteliste'),
            ),
            [900103 => $this->detailPage('Samstag 06.03.2027 10:30 - 12:00 Uhr', 'Stadtbibliothek Rietberg', 'Beispielweg 3, 33397 Rietberg')],
        );

        self::assertCount(1, $events);
        self::assertSame('Mitmachsamstag', $events[0]->title);
    }

    public function testAPageWithoutTheListContainerFails(): void
    {
        // The town calendar markup the previous version of the importer read.
        $html = '<html><body><ul><li class="cyt-eventcalendar-list-item"><div class="cyt-eventcalendar-list-item-title"><a href="/x-1.html">Lesung</a></div></li></ul></body></html>';

        $this->expectException(\RuntimeException::class);
        $this->import($html, []);
    }

    public function testAnEmptyListWithoutTheEmptyMarkerFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import($this->listPage(''), []);
    }

    public function testTeasersThatCannotBeReadFail(): void
    {
        $teaser = '<div class="nbp-teaser"><h3 class="nbp-teaser-title"><a href="/portal/rietberg/beteiligung/themen/900101">Bilderbuchkino</a></h3><span class="date">3. März</span></div>';

        $this->expectException(\RuntimeException::class);
        $this->import($this->listPage($teaser), []);
    }

    public function testDetailPagesThatAllFailFail(): void
    {
        $list = $this->listPage($this->teaser(900101, 'Bilderbuchkino', '03.03.2027 16:30 Uhr', 'Warteliste'));

        $this->expectException(\RuntimeException::class);
        $this->import($list, [900101 => '<html><body><main><h1>Bilderbuchkino</h1></main></body></html>']);
    }

    public function testAFailingListRequestFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import('', [], listStatus: 503);
    }

    public function testASourceUrlOutsideThePortalFallsBackToTheDefaultList(): void
    {
        $events = $this->import(
            $this->listPage($this->teaser(900101, 'Bilderbuchkino', '03.03.2027 16:30 Uhr', 'Warteliste')),
            [900101 => $this->detailPage('Mittwoch 03.03.2027 16:30 - 17:00 Uhr', 'Stadtbibliothek Rietberg', 'Beispielweg 3, 33397 Rietberg')],
            sourceUrl: 'https://www.rietberg.de/tourismus/freizeitangebote/veranstaltungen/veranstaltungsort/stadtbibliothek-rietberg-394.html',
        );

        self::assertCount(1, $events);
    }

    /**
     * @param array<int, string> $details detail page HTML by event id
     *
     * @return list<ImportedEvent>
     */
    private function import(string $listHtml, array $details, int $listStatus = 200, ?string $sourceUrl = self::LIST): array
    {
        $http = new MockHttpClient(static function (string $method, string $url) use ($listHtml, $details, $listStatus): MockResponse {
            if ($url === self::LIST) {
                return new MockResponse($listHtml, ['http_code' => $listStatus]);
            }
            $id = (int) substr($url, strlen(self::DETAIL));

            return str_starts_with($url, self::DETAIL) && isset($details[$id])
                ? new MockResponse($details[$id])
                : new MockResponse('', ['http_code' => 404]);
        });
        $source = new Source('stadtbib_rietberg', 'Stadtbibliothek Rietberg', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
        $source->setUrl($sourceUrl);

        $events = (new StadtbibRietbergImporter($http))->import($source);

        return is_array($events) ? array_values($events) : iterator_to_array($events, false);
    }

    private function listPage(string ...$teasers): string
    {
        return '<html><head><meta charset="utf-8"></head><body><main><form id="tabForm"><div class="nbp-list">'
            .'<div id="tabForm:beteiligungList:dataList" class="ui-datalist ui-widget"><div id="tabForm:beteiligungList:dataList_content" class="ui-datalist-content ui-widget-content">'
            .implode('', $teasers)
            .'</div></div></div></form></main></body></html>';
    }

    private function teaser(int $id, string $title, string $when, string $booking): string
    {
        return <<<HTML
            <div class="nbp-teaser nbp-bg-expand position-relative">
              <div class="nbp-teaser-header"><div class="nbp-teaser-taglist">
                <span class="nbp-teaser-taglist--beteiligungstyp">Veranstaltung</span>
                <span class="nbp-teaser-taglist--thema">Kunst und Kultur</span>
              </div></div>
              <h3 class="nbp-teaser-title mt-0">
                <a href="/portal/rietberg/beteiligung/themen/{$id}" class="d-block stretched-link">{$title}</a>
              </h3>
              <div class="nbp-teaser-text nbp-hyphens"><p>Wir lesen vor.</p>
            <p>Danach wird gebastelt.</p>
              </div>
              <ul class="nbp-beteiligung-status">
                <li class="nbp-statistik--status"><span class="visually-hidden">Status</span><span> Aktiv </span></li>
                <li class="nbp-statistik--laufzeit"><span class="visually-hidden">Termin</span>
                  <span><strong>{$when}</strong>
                  </span>
                </li>
                <li class="nbp-statistik--teilnehmer"><span class="visually-hidden">Buchungsstatus</span>
                  <span>{$booking}
                  </span>
                </li>
              </ul>
              <figure class="nbp-teaser-image"><img src="/portal/download/resources/beteiligung/{$id}/teaserbild/1_0/Bild.jpg" alt="" loading="lazy" /></figure>
            </div>
            HTML;
    }

    private function detailPage(string $when, string $venue, string $address, ?string $imageCredit = null): string
    {
        $caption = $imageCredit !== null ? '<figcaption class="nbp-media-caption nbp-hyphens">'.$imageCredit.'</figcaption>' : '';

        return <<<HTML
            <html><head><meta charset="utf-8"></head><body><main>
            <figure class="nbp-media-preview">{$caption}</figure>
            <div class="nbp-va-list nbp-va-uebersicht">
              <div class="nbp-va-list--item"><div class="row"><div class="col-md-8">
                <div class="nbp-va-list--key"><span class="nbp-fonticon" aria-hidden="true"></span>
                  <span>Veranstaltungstermin</span>
                </div>
                <div class="nbp-va-list--value">{$when}
                </div>
              </div></div></div>
              <div class="nbp-va-list--item"><div class="row"><div class="col-md-8">
                <div class="nbp-va-list--key"><span class="nbp-fonticon" aria-hidden="true"></span>
                  <span>Veranstaltungsort</span>
                </div>
                <div class="nbp-va-list--value">
                  {$venue}
                  <div>{$address}</div>
                </div>
              </div></div></div>
              <div class="nbp-va-list--item"><div class="row"><div class="col-md-8">
                <div class="nbp-va-list--key"><span>Anmeldung</span></div>
                <div class="nbp-va-list--value"> Anmeldung erforderlich </div>
              </div></div></div>
            </div>
            </main></body></html>
            HTML;
    }
}
