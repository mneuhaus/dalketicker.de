<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\TheaterGtImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TheaterGtImporterTest extends TestCase
{
    public function testReadsDateTimeVenueAndLinkFromATeaser(): void
    {
        // The month after the current one always lies ahead in the same
        // ascending list, whatever day the test runs on.
        $next = new \DateTimeImmutable('first day of next month', new \DateTimeZone('Europe/Berlin'));
        $months = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        $html = sprintf(<<<'HTML'
            <html><body>
            <div class="teaser">
              <div class="teaser-image"><a href="/veranstaltung/hamlet/"><img src="/fileadmin/_processed_/hamlet.jpg"></a></div>
              <div class="teaser-detail">
                <div class="teaser-detail-date"><span class="date">Samstag, 05. %s</span></div>
                <a href="/veranstaltung/hamlet/"><h2>Hamlet</h2></a>
                <div class="event-time"><svg></svg> 19.30</div>
                <div class="event-locations"><svg></svg> Theatersaal</div>
              </div>
            </div>
            </body></html>
            HTML, $months[(int) $next->format('n')]);

        $events = $this->import($html);

        self::assertCount(1, $events);
        self::assertSame('Hamlet', $events[0]->title);
        self::assertSame($next->format('Y-m').'-05 19:30', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertSame('Theatersaal', $events[0]->venueName);
        self::assertSame('https://www.theater-gt.de/veranstaltung/hamlet/', $events[0]->sourceUrl);
        self::assertSame('https://www.theater-gt.de/fileadmin/_processed_/hamlet.jpg', $events[0]->imageUrl);
        self::assertSame('theater_gt:hamlet:'.$next->format('Y-m').'-05-1930', $events[0]->externalId);
    }

    public function testTitleLessTeaserIsSkippedInsteadOfAbortingTheRun(): void
    {
        $html = <<<'HTML'
            <html><body>
            <div class="teaser">
              <div class="teaser-detail"><div class="teaser-detail-date"><span class="date">Freitag, 29. Mai</span></div></div>
            </div>
            <div class="teaser">
              <div class="teaser-detail">
                <div class="teaser-detail-date"><span class="date">Samstag, 30. Mai</span></div>
                <a href="/veranstaltung/hamlet/"><h2>Hamlet</h2></a>
              </div>
            </div>
            </body></html>
            HTML;

        $events = $this->import($html);

        self::assertCount(1, $events);
        self::assertSame('Hamlet', $events[0]->title);
    }

    public function testAPageWithoutReadableEventsFailsInsteadOfReportingZero(): void
    {
        // The markup of September 2026 and earlier: nothing matches any more.
        $html = <<<'HTML'
            <html><body>
            <div class="teaser">
              <div class="teaser-date"><span class="date">30.</span><span class="month">Mai</span></div>
              <div class="teaser-detail"><a href="/veranstaltung/hamlet"><h3>Hamlet</h3></a></div>
            </div>
            </body></html>
            HTML;

        $this->expectException(\RuntimeException::class);
        $this->import($html);
    }

    /** @return list<ImportedEvent> */
    private function import(string $html): array
    {
        $source = new Source('theater_gt', 'Theater Gütersloh', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
        $importer = new TheaterGtImporter(new MockHttpClient([new MockResponse($html)]));

        return iterator_to_array($importer->import($source), false);
    }
}
