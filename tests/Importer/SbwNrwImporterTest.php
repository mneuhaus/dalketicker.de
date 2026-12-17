<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\SbwNrwImporter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SbwNrwImporterTest extends TestCase
{
    private const LIST = 'https://kurse.example/musterkreis/sportkurse';

    public function testEveryCourseOfTheCategoryPagesBecomesOneEventAtItsFirstSession(): void
    {
        $requested = [];
        $events = $this->import([
            'https://kurse.example/sitemap.xml' => '<urlset><url><loc>'.self::LIST.'</loc></url><url><loc>'.self::LIST.'/fitness</loc></url><url><loc>'.self::LIST.'/fitness/zumba</loc></url><url><loc>https://kurse.example/anderswo/sportkurse/yoga</loc></url></urlset>',
            self::LIST => '<a href="/sportkurse/kurs/12030-001-0001">Kurs A</a>',
            self::LIST.'/fitness' => '<a href="/sportkurse/kurs/12030-001-0001">Kurs A</a>',
            self::LIST.'/fitness/zumba' => '<a href="/sportkurse/kurs/12030-001-0001">Kurs A</a><a href="/sportkurse/kurs/12030-001-0002">Kurs B</a>',
            'https://kurse.example/sportkurse/kurs/12030-001-0001' => $this->coursePage('Rücken-Workout', '75,00', [['07.01.2030', '17:00 - 18:00'], ['14.01.2030', '17:00 - 18:00'], ['07.01.2030', '17:00 - 18:00']]),
            'https://kurse.example/sportkurse/kurs/12030-001-0002' => $this->coursePage('Zumba am Samstag', null, [['12.01.2030', '10:30 - 11:30']]),
        ], $requested);

        self::assertCount(2, $events);
        self::assertNotContains('https://kurse.example/anderswo/sportkurse/yoga', $requested, 'another branch is not ours');
        self::assertCount(6, $requested, 'the sitemap, three category pages, each course once');

        [$workout, $zumba] = $events;
        self::assertSame('Rücken-Workout', $workout->title);
        self::assertSame('2030-01-07 17:00', $workout->startsAt->format('Y-m-d H:i'));
        self::assertSame('2030-01-07 18:00', $workout->endsAt?->format('Y-m-d H:i'));
        self::assertSame('Kurs mit 2 Terminen, montags 17:00–18:00 Uhr, bis 14.01.2030.', $workout->description, 'the day the calendar repeats counts once');
        self::assertSame(['Turnhalle Musterschule', 'Musterstadt', 'Turnhalle Musterschule, Musterweg 1, 12345 Musterstadt'], [$workout->venueName, $workout->city, $workout->locationText]);
        self::assertSame(['75,00 €', '12030-001-0001', 'sport', true], [$workout->price, $workout->externalId, $workout->categorySlug, $workout->isCourse]);
        self::assertSame('https://kurse.example/sportkurse/kurs/12030-001-0001', $workout->sourceUrl);

        self::assertSame('Einzeltermin, 10:30–11:30 Uhr.', $zumba->description);
        self::assertNull($zumba->price);
    }

    public function testTheInstructorAndTheCourseTextStayOnTheSite(): void
    {
        $events = $this->import([
            'https://kurse.example/sitemap.xml' => '<urlset></urlset>',
            self::LIST => '<a href="/sportkurse/kurs/12030-001-0001">Kurs</a>',
            'https://kurse.example/sportkurse/kurs/12030-001-0001' => $this->coursePage('Rücken-Workout', '75,00', [['07.01.2030', '17:00 - 18:00']]),
        ]);

        $everything = json_encode([$events[0]->title, $events[0]->description, $events[0]->locationText, $events[0]->raw, $events[0]->organizer], \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Beispiel', (string) $everything);
        self::assertStringNotContainsString('Trainieren Sie', (string) $everything);
    }

    public function testAListWithoutAnyCourseFailsInsteadOfEmptyingTheSource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No course found');

        $this->import(['https://kurse.example/sitemap.xml' => '<urlset></urlset>', self::LIST => '<p>Wir bauen um.</p>']);
    }

    /**
     * @param array<string, string> $pages
     * @param list<string>          $requested
     *
     * @return list<ImportedEvent>
     */
    private function import(array $pages, array &$requested = []): array
    {
        $source = new Source('sbw_muster', 'Bildungswerk Musterkreis', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
        $source->setUrl(self::LIST);
        $source->setConfig(['sitemap' => 'https://kurse.example/sitemap.xml']);
        $http = new MockHttpClient(static function (string $method, string $url) use ($pages, &$requested): MockResponse {
            $requested[] = $url;

            return isset($pages[$url]) ? new MockResponse($pages[$url]) : new MockResponse('', ['http_code' => 404]);
        });

        return iterator_to_array((new SbwNrwImporter($http, new NullLogger(), 0))->import($source), false);
    }

    /** @param list<array{0: string, 1: string}> $sessions date and time span */
    private function coursePage(string $title, ?string $fee, array $sessions): string
    {
        // As on the site: the dates of a month in one group with the hall they share, no-break spaces around the dash.
        $items = '<div class="appointment-list__group">';
        foreach ($sessions as [$date, $time]) {
            $items .= '<span class="appointment-list__date"><strong>'.$date.'</strong><span class="text-p-sm">, '.str_replace(' - ', "\u{00A0}-\u{00A0}", $time).' Uhr</span></span>';
        }
        $items .= '<div class="appointment-list__details"><span class="appointment-list__name">Turnhalle Musterschule</span>'
            .'<div class="contact-address"><span class="contact-address__street">Musterweg 1</span><span class="contact-address__postalCode-city">12345 Musterstadt</span></div>'
            .'<span class="appointment-list__room">Halle 1</span></div></div>';

        return '<html><body><h1>'.$title.'</h1><p>Trainieren Sie mit uns.</p>'
            .($fee !== null ? '<p>'.$fee.' € Kursgebühr</p>' : '')
            .'<div class="appointment-list">'.$items.'</div><dl><dt>Leitung</dt><dd>Erika Beispiel</dd></dl></body></html>';
    }
}
