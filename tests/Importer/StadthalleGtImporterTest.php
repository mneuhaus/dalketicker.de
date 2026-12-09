<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\StadthalleGtImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * All titles, names and dates below are made up; only the markup schema
 * mirrors the real site.
 */
final class StadthalleGtImporterTest extends TestCase
{
    private const BASE = 'https://www.stadthalle-gt.de';
    private const PROGRAMME = self::BASE.'/erleben/programm/';

    private const MONTHS = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    /** @var list<string> */
    private array $requested = [];

    public function testReadsTheWholeProgrammeListAndTakesTheFactsFromTheDetailPages(): void
    {
        $list = '<html><body><div id="ajaxTeaserHolder">'
            .$this->teaser('zauberabend', 'Freitag, 15. Januar', '20.00', 'Zauberabend', 'Kleiner Saal')
            .$this->teaser('zauberabend', 'Samstag, 16. Januar', '20.00', 'Zauberabend', 'Kleiner Saal')
            .$this->teaser('tribute-to-ab/cd', 'Samstag, 17. April', '19.30', 'Tribute to AB/CD', 'Großer Saal')
            .'</div><div class="teasers-more"></div></body></html>';

        $events = $this->import([
            self::PROGRAMME => $list,
            self::BASE.'/veranstaltung/zauberabend' => $this->detail(
                'Zauberabend',
                'Karten, Tauben, Staunen',
                'show',
                'Kleiner Saal',
                [['Freitag, 15. Januar 2027', '20.00 Uhr'], ['Samstag, 16. Januar 2027', '20.00 Uhr']],
                '24,00 €',
            ),
            self::BASE.'/veranstaltung/tribute-to-ab/cd' => $this->detail(
                'Tribute to AB/CD',
                null,
                'konzert',
                'Großer Saal',
                [['Samstag, 17. April 2027', '19.30 Uhr']],
            ),
        ]);

        // The list comes from the programme page, not from the home page the
        // source record points at; each detail page is fetched once.
        self::assertSame([
            self::PROGRAMME,
            self::BASE.'/veranstaltung/zauberabend',
            self::BASE.'/veranstaltung/tribute-to-ab/cd',
        ], $this->requested);

        self::assertCount(3, $events);

        self::assertSame('Zauberabend: Karten, Tauben, Staunen', $events[0]->title);
        self::assertSame('2027-01-15 20:00', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertFalse($events[0]->allDay);
        self::assertSame('Stadthalle Gütersloh – Kleiner Saal', $events[0]->venueName);
        self::assertSame('buehne', $events[0]->categorySlug);
        self::assertSame('24,00 €', $events[0]->price);
        self::assertSame('Beispiel Konzertbüro', $events[0]->organizer);
        self::assertSame(self::BASE.'/veranstaltung/zauberabend', $events[0]->sourceUrl);
        self::assertSame(self::BASE.'/fileadmin/Veranstaltungen/zauberabend.jpg', $events[0]->imageUrl);

        // The id scheme must stay stable: existing rows are matched by it.
        self::assertSame('stadthalle_gt:zauberabend:2027-01-15-2000', $events[0]->externalId);
        self::assertSame('stadthalle_gt:zauberabend:2027-01-16-2000', $events[1]->externalId);

        // A slug may contain a slash; it must not be cut off at it.
        self::assertSame('stadthalle_gt:tribute-to-ab/cd:2027-04-17-1930', $events[2]->externalId);
        self::assertSame('musik', $events[2]->categorySlug);
        self::assertNull($events[2]->price);
    }

    public function testADateRangeBecomesOneEventSpanningThePeriod(): void
    {
        $list = '<html><body>'.$this->teaser('bauten-im-bild', 'Montag, 01. Februar', '09.00', 'Bauten im Bild', 'Galerie im Forum').'</body></html>';
        $detail = <<<'HTML'
            <html><head><title>Bauten im Bild</title></head><body>
            <div class="main-title"><h1>Bauten im Bild</h1></div>
            <div class="event-date-block clearfix"> <h3>Montag, 01. Februar 2027 &mdash;</h3> <h3>Sonntag, 28. Februar 2027</h3> <span class="time-note"> 09.00 Uhr bis 12.00 Uhr </span> </div>
            <div class="event-location-text"> <span class="event-location-head">Galerie im Forum</span> <span>Stadthalle</span> </div>
            </body></html>
            HTML;

        $events = $this->import([
            self::PROGRAMME => $list,
            self::BASE.'/veranstaltung/bauten-im-bild' => $detail,
        ]);

        self::assertCount(1, $events);
        self::assertSame('2027-02-01 09:00', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertSame('2027-02-28 09:00', $events[0]->endsAt?->format('Y-m-d H:i'));
        self::assertSame('stadthalle_gt:bauten-im-bild:2027-02-01-0900', $events[0]->externalId);
    }

    public function testAnUnreadableDetailPageFallsBackToTheListTeasers(): void
    {
        // The list is sorted ascending and names no year: the month after the
        // current one lies ahead, and eleven months later the month number has
        // either rolled back (next calendar year) or reached December.
        $first = new \DateTimeImmutable('first day of next month', new \DateTimeZone('Europe/Berlin'));
        $second = $first->modify('+11 months');

        $list = '<html><body>'
            .$this->teaser('leseabend', 'Dienstag, 05. '.self::MONTHS[(int) $first->format('n')], '19.30', 'Leseabend', 'Kleiner Saal')
            .$this->teaser('leseabend', 'Mittwoch, 06. '.self::MONTHS[(int) $second->format('n')], '18.00', 'Leseabend', 'Kleiner Saal')
            .'</body></html>';

        // No detail page registered: the mock answers 404.
        $events = $this->import([self::PROGRAMME => $list]);

        self::assertCount(2, $events);
        self::assertSame('Leseabend', $events[0]->title);
        self::assertSame($first->format('Y-m').'-05 19:30', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertSame($second->format('Y-m').'-06 18:00', $events[1]->startsAt->format('Y-m-d H:i'));
        self::assertSame('Stadthalle Gütersloh – Kleiner Saal', $events[0]->venueName);
        self::assertSame(self::BASE.'/veranstaltung/leseabend', $events[0]->sourceUrl);
        // Same id the detail page would have produced, so no duplicate later.
        self::assertSame('stadthalle_gt:leseabend:'.$first->format('Y-m').'-05-1930', $events[0]->externalId);
        self::assertTrue($events[0]->raw['fallback']);
    }

    public function testAListWithoutReadableEventsFailsInsteadOfReportingZero(): void
    {
        // Markup the importer does not know: no teaser links to a detail page.
        $list = <<<'HTML'
            <html><body>
            <article class="event-card"><h3>Zauberabend</h3><time>15.01.2027</time></article>
            </body></html>
            HTML;

        $this->expectException(\RuntimeException::class);
        $this->import([self::PROGRAMME => $list]);
    }

    public function testAnUnreachableListFailsTheRun(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import([]);
    }

    private function teaser(string $slug, string $date, string $time, string $title, string $room): string
    {
        return <<<HTML
            <div class="teaser"><div class="row"><div class="row-height">
              <div class="teaser-image"> <a href="/veranstaltung/{$slug}/"> <img loading="lazy" src="/fileadmin/_processed_/a/b/csm_{$slug}.jpg" alt=""> </a> </div>
              <div class="teaser-text inside-full-height"><div class="teaser-detail">
                <div class="teaser-detail-date"> <span class="date">{$date}</span> </div>
                <a href="/veranstaltung/{$slug}/"> <h2>{$title}</h2> </a>
                <div class="event-time"><svg></svg> {$time}</div>
                <div class="event-locations"><svg></svg> {$room}</div>
                <div class="ticket-url-container"> <a class="btn btn-secondary w-fit-content" href="/veranstaltung/{$slug}/">Weitere Infos</a> </div>
              </div></div>
            </div></div></div>
            HTML;
    }

    /** @param list<array{string, string}> $dates pairs of full date and time text */
    private function detail(string $title, ?string $subtitle, string $category, string $room, array $dates, ?string $price = null): string
    {
        $slug = strtolower($title);
        $subtitleHtml = $subtitle !== null ? '<div class="main-title-subtitle">'.$subtitle.'</div>' : '';
        $blocks = '';
        foreach ($dates as [$date, $time]) {
            $blocks .= '<div class="event-date-block clearfix"> <h3>'.$date.'</h3> <span><svg></svg> '.$time.' </span>'
                .($price !== null ? ' <span><svg></svg> '.$price.' </span>' : '').' </div>';
        }

        return <<<HTML
            <html><head><title>{$title}</title>
            <meta name="description" content="">
            <meta property="og:image" content="https://www.stadthalle-gt.de//fileadmin/Veranstaltungen/{$slug}.jpg">
            </head><body>
            <div class="main-title"> <h1>{$title}</h1> {$subtitleHtml} </div>
            <div class="event-categories"> <p> <a href="/kategorie/{$category}/">Kategorie</a> </p> </div>
            {$blocks}
            <div class="event-location-text"> <span class="event-location-head">{$room}</span> <span>Stadthalle</span> </div>
            <div class="event-organizer"> <span class="event-organizer-head">Veranstalter:</span> <span>Beispiel Konzertbüro</span> </div>
            </body></html>
            HTML;
    }

    /**
     * @param array<string, string> $pages URL => body; every other URL is a 404
     *
     * @return list<ImportedEvent>
     */
    private function import(array $pages): array
    {
        $this->requested = [];
        $http = new MockHttpClient(function (string $method, string $url) use ($pages): MockResponse {
            $this->requested[] = $url;

            return isset($pages[$url])
                ? new MockResponse($pages[$url])
                : new MockResponse('not found', ['http_code' => 404]);
        });

        $source = new Source('stadthalle_gt', 'Stadthalle Gütersloh', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
        // The catalog record points at the home page.
        $source->setUrl(self::BASE.'/');

        return iterator_to_array((new StadthalleGtImporter($http))->import($source), false);
    }
}
