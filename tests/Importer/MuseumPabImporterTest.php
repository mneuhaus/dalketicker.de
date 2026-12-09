<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\MuseumPabImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MuseumPabImporterTest extends TestCase
{
    private const FEED = 'https://www.museumpab.de/middelware/findDaysForMonthGrouped';
    private const EXHIBITION = 'https://www.museumpab.de/das-museum-erleben/ausstellung/';

    private const EXHIBITION_HTML = <<<'HTML'
        <html><head><meta charset="utf-8"></head><body>
        <section><div class="max-w-screen-md mx-auto text-center"><article>
          <h1>Farbe im Feld: Landschaften aus Ostwestfalen</h1>
          <p class="text-ptmono uppercase">
              06.03.2027 - 20.06.2027
          </p>
          <p>Rund 50 Landschaften.<br><br>Aus privaten Sammlungen.</p>
          <p>Danke an alle Leihgeber.</p>
        </article></div></section>
        </body></html>
        HTML;

    public function testTheExhibitionIsOneEventSpanningItsRun(): void
    {
        $events = $this->import('[]', self::EXHIBITION_HTML);

        self::assertCount(1, $events);
        self::assertSame('Farbe im Feld: Landschaften aus Ostwestfalen', $events[0]->title);
        self::assertTrue($events[0]->allDay);
        self::assertSame('2027-03-06 00:00', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertSame('2027-06-20', $events[0]->endsAt?->format('Y-m-d'));
        self::assertSame('Rund 50 Landschaften. Aus privaten Sammlungen.', $events[0]->description);
        self::assertSame('kunst', $events[0]->categorySlug);
        self::assertSame(self::EXHIBITION, $events[0]->sourceUrl);
        self::assertSame('Museum Peter August Böckstiegel', $events[0]->venueName);
    }

    public function testASeriesBecomesOneEventPerDateAtTheSameTimeOfDay(): void
    {
        // Saturdays across the switch to summer time on 28.03.2027.
        $feed = $this->feed([[
            'dates' => [$this->ts('2027-03-20 00:00'), $this->ts('2027-03-27 00:00'), $this->ts('2027-04-03 00:00')],
            'time' => (string) $this->ts('2027-03-20 15:00'),
            'endtime' => $this->ts('2027-03-20 16:30'),
            'description' => 'Rundgang am Samstag',
            'longdescription' => '<p>// Eintritt + 3 Euro<br />// Ohne Anmeldung</p><p>Ein Rundgang durch die Ausstellung.</p>',
            'category' => ['Führungen'],
            'url' => '',
        ]]);

        $events = $this->programme($feed);

        self::assertCount(3, $events);
        self::assertSame(
            ['2027-03-20 15:00', '2027-03-27 15:00', '2027-04-03 15:00'],
            array_map(static fn (ImportedEvent $e) => $e->startsAt->format('Y-m-d H:i'), $events),
        );
        self::assertSame('2027-04-03 16:30', $events[2]->endsAt?->format('Y-m-d H:i'));
        self::assertFalse($events[0]->allDay);
        self::assertSame('Eintritt + 3 Euro', $events[0]->price);
        self::assertSame('Ein Rundgang durch die Ausstellung.', $events[0]->description);
        self::assertSame('bildung', $events[0]->categorySlug);
        self::assertSame('https://www.museumpab.de/kunstvermittlung/kalender/', $events[0]->sourceUrl);
        self::assertCount(3, array_unique(array_map(static fn (ImportedEvent $e) => $e->externalId, $events)));
    }

    public function testExternalIdIsBuiltFromTitleAndDayAsBefore(): void
    {
        $feed = $this->feed([$this->entry('Offenes Atelier', '2027-02-05 16:00')]);

        $events = $this->programme($feed);

        self::assertSame(
            'museum_pab:'.substr(sha1(ImportedEvent::normalizeTitle('Offenes Atelier').'2027-02-05'), 0, 16),
            $events[0]->externalId,
        );
    }

    public function testContactDataNeverReachesTheEvent(): void
    {
        $feed = $this->feed([$this->entry('Offenes Atelier', '2027-02-05 16:00', [
            'longdescription' => '<p>// 12 Euro<br />// Mit Erika Mustermann<br />// Anmeldung: <a href="mailto:atelier@example.org">atelier@example.org</a> oder 05555.1234-56</p>'
                ."\r\n".'<p>Wir malen und drucken gemeinsam.</p>'
                ."\r\n".'<p>Fragen an atelier@example.org oder 05555 123456.</p>',
        ])]);

        $events = $this->programme($feed);

        self::assertSame('Wir malen und drucken gemeinsam.', $events[0]->description);
        self::assertSame('12 Euro', $events[0]->price);
        $dump = json_encode([$events[0]->description, $events[0]->price, $events[0]->locationText, $events[0]->raw], \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('example.org', $dump);
        self::assertStringNotContainsString('1234', $dump);
        self::assertStringNotContainsString('Mustermann', $dump);
    }

    public function testALineBreakInProseIsASpaceNotAFactSeparator(): void
    {
        $feed = $this->feed([$this->entry('Offenes Atelier', '2027-02-05 16:00', [
            'longdescription' => '<p>// 12 Euro</p><p>Wir malen gemeinsam.<br />Material ist vorhanden.<br />&nbsp;</p>',
        ])]);

        $events = $this->programme($feed);

        self::assertSame('Wir malen gemeinsam. Material ist vorhanden.', $events[0]->description);
    }

    public function testAnExternalVenueReplacesTheMuseum(): void
    {
        $feed = $this->feed([
            $this->entry('Atelier unterwegs', '2027-02-05 16:00', [
                'longdescription' => '<p>// Eintritt frei<br />// Veranstaltungsort: Kulturhaus Beispiel, Musterweg 7, 33602 Bielefeld</p><p>Offen für alle.</p>',
            ]),
            $this->entry('Atelier im Haus', '2027-02-06 16:00'),
        ]);

        $events = $this->programme($feed);

        self::assertSame('Kulturhaus Beispiel', $events[0]->venueName);
        self::assertSame('Bielefeld', $events[0]->city);
        self::assertSame('Kulturhaus Beispiel, Musterweg 7, 33602 Bielefeld', $events[0]->locationText);
        self::assertSame('Eintritt frei', $events[0]->price);
        self::assertSame('Museum Peter August Böckstiegel', $events[1]->venueName);
        self::assertSame('Werther (Westf.)', $events[1]->city);
    }

    public function testAnEntryWithoutTimeIsAllDay(): void
    {
        $feed = $this->feed([$this->entry('Tag der offenen Tür', '2027-02-21 00:00', ['endtime' => 0, 'category' => ['Familien']])]);

        $events = $this->programme($feed);

        self::assertTrue($events[0]->allDay);
        self::assertNull($events[0]->endsAt);
        self::assertSame('familie', $events[0]->categorySlug);
    }

    public function testAnEmptyProgrammeIsNotAnError(): void
    {
        self::assertSame([], $this->programme('[]'));
    }

    public function testAFeedThatIsNotAListFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import('{"error": "Oops"}', self::EXHIBITION_HTML);
    }

    public function testAnHtmlErrorPageInsteadOfTheFeedFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import('<!DOCTYPE html><title>Oops, an error occurred!</title>', self::EXHIBITION_HTML);
    }

    public function testAFeedWhoseEntriesLostTheirFieldsFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import('[{"title": "Offenes Atelier", "start": "2027-02-05T16:00"}]', self::EXHIBITION_HTML);
    }

    public function testAnExhibitionPageWithoutTitleAndRunFails(): void
    {
        // The paragraph markup the previous version of the importer scraped.
        $html = '<html><body><p><strong>Offenes Atelier</strong> // Fr 05.02.2027 // 16–18 Uhr<br>Text</p></body></html>';

        $this->expectException(\RuntimeException::class);
        $this->import('[]', $html);
    }

    public function testAFailingRequestFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->import('[]', self::EXHIBITION_HTML, feedStatus: 500);
    }

    /**
     * The programme only, without the exhibition that every run also returns.
     *
     * @return list<ImportedEvent>
     */
    private function programme(string $feed): array
    {
        return array_values(array_filter(
            $this->import($feed, self::EXHIBITION_HTML),
            static fn (ImportedEvent $e) => ($e->raw['kind'] ?? null) !== 'exhibition',
        ));
    }

    /** @return list<ImportedEvent> */
    private function import(string $feed, string $exhibitionHtml, int $feedStatus = 200): array
    {
        $http = new MockHttpClient(static fn (string $method, string $url) => match ($url) {
            self::FEED => new MockResponse($feed, ['http_code' => $feedStatus]),
            self::EXHIBITION => new MockResponse($exhibitionHtml),
            default => new MockResponse('', ['http_code' => 404]),
        });
        $source = new Source('museum_pab', 'Museum Peter August Böckstiegel', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));

        $events = (new MuseumPabImporter($http))->import($source);

        return is_array($events) ? array_values($events) : iterator_to_array($events, false);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function entry(string $title, string $start, array $override = []): array
    {
        $day = substr($start, 0, 10);

        return $override + [
            'month' => $this->ts($day.' 00:00'),
            'dates' => [$this->ts($day.' 00:00')],
            'time' => (string) $this->ts($start),
            'endtime' => $this->ts($start) + 5400,
            'description' => $title,
            'longdescription' => '<p>// Eintritt frei</p><p>Ein Beispieltext.</p>',
            'sponsor' => [],
            'category' => ['Erwachsene'],
            'url' => '',
        ];
    }

    /** @param list<array<string, mixed>> $entries */
    private function feed(array $entries): string
    {
        return json_encode($entries, \JSON_THROW_ON_ERROR);
    }

    private function ts(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    }
}
