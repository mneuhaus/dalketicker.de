<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\SportPageFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SportPageFetcherTest extends TestCase
{
    public function testAPlainPageIsReadAsText(): void
    {
        $documents = $this->fetcher(['https://verein.example/training' => '<main><h2>Yoga</h2><p>Mittwoch 18:00 – 19:30</p></main>'])
            ->read('https://verein.example/training');

        self::assertCount(1, $documents);
        self::assertSame("## Yoga\n\nMittwoch 18:00 – 19:30", $documents[0]['text']);
        self::assertSame(1, $documents[0]['rawTimeRanges']);
    }

    public function testAListOverSeveralPagesIsReadAsAWhole(): void
    {
        $requested = [];
        $documents = $this->fetcher([
            'https://verein.example/suche' => '<p>Seite 1, Mo 10:00</p><p><a href="/suche?seite=2#liste">2</a> <a href="?seite=3">3</a> <a href="/suche?seite=2">weiter</a> <a href="https://anderswo.example/suche?seite=9">fremd</a></p>',
            'https://verein.example/suche?seite=2' => '<p>Seite 2, Di 11:00</p>',
            'https://verein.example/suche?seite=3' => '<p>Seite 3, Mi 12:00</p>',
        ], $requested)->read('https://verein.example/suche', 'seite=\d+', SportPageFetcher::FOLLOW_ALL);

        self::assertSame(["Seite 1, Mo 10:00\n\n2 3 weiter fremd", 'Seite 2, Di 11:00', 'Seite 3, Mi 12:00'], array_column($documents, 'text'));
        self::assertCount(3, $requested, 'each page once, the other host never');
    }

    public function testAPlanBehindAChangingLinkReplacesThePageAndHonoursItsBaseAddress(): void
    {
        $requested = [];
        $documents = $this->fetcher([
            'https://verein.example/index.php/plan.html' => '<base href="https://verein.example/"><a href="files/plan-2031-03.html">Plan</a><a href="files/plan-2030-10.html">alt</a>',
            'https://verein.example/files/plan-2031-03.html' => '<p>Turnen Do 16:00</p>',
        ], $requested)->read('https://verein.example/index.php/plan.html', 'plan-[\d-]+\.html', SportPageFetcher::FOLLOW_FIRST);

        self::assertSame([['url' => 'https://verein.example/files/plan-2031-03.html', 'text' => 'Turnen Do 16:00', 'rawTimeRanges' => 0]], $documents);
    }

    public function testAPageThatListsItsOlderPlansFirstIsReadFromTheLastLink(): void
    {
        $requested = [];
        $documents = $this->fetcher([
            'https://verein.example/plan' => '<a href="/files/plan-2030-07.html">Sommer</a><a href="/files/plan-2030-10.html">aktuell</a>',
            'https://verein.example/files/plan-2030-10.html' => '<p>Fußball Mi 17:30</p>',
        ], $requested)->read('https://verein.example/plan', 'plan-[\d-]+\.html', SportPageFetcher::FOLLOW_LAST);

        self::assertSame(['https://verein.example/files/plan-2030-10.html'], array_column($documents, 'url'));
        self::assertCount(2, $requested, 'the older plan is never fetched');
    }

    public function testALinkRuleThatFindsNothingFailsInsteadOfReportingAnEmptyPlan(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('findet auf https://verein.example/plan nichts mehr');

        $this->fetcher(['https://verein.example/plan' => '<p>Die Seite wurde umgebaut.</p>'])->read('https://verein.example/plan', 'plan-\d+\.pdf', SportPageFetcher::FOLLOW_FIRST);
    }

    public function testARefusalIsReportedNotWorkedAround(): void
    {
        $fetcher = new SportPageFetcher(new MockHttpClient(new MockResponse('Forbidden', ['http_code' => 403])));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');
        $fetcher->read('https://verein.example/training');
    }

    public function testTheChecksumIgnoresTheOrderOfLinesButNoticesAChangedTime(): void
    {
        $document = static fn (string $text): array => ['url' => 'https://verein.example/', 'text' => $text, 'rawTimeRanges' => 0];

        $plan = SportPageFetcher::checksum([$document("Judo Mo 17:00\nYoga Mi 18:00"), $document('Turnen Do 16:00')]);

        self::assertSame($plan, SportPageFetcher::checksum([$document("Turnen Do 16:00\n\nYoga Mi 18:00"), $document(' Judo Mo 17:00 ')]));
        self::assertNotSame($plan, SportPageFetcher::checksum([$document("Judo Mo 17:30\nYoga Mi 18:00"), $document('Turnen Do 16:00')]));
    }

    /**
     * @param array<string, string> $pages     URL => HTML
     * @param list<string>          $requested filled with every URL asked for
     */
    private function fetcher(array $pages, array &$requested = []): SportPageFetcher
    {
        return new SportPageFetcher(new MockHttpClient(static function (string $method, string $url) use ($pages, &$requested): MockResponse {
            $requested[] = $url;

            return isset($pages[$url])
                ? new MockResponse($pages[$url], ['response_headers' => ['content-type' => 'text/html; charset=utf-8']])
                : new MockResponse('not found', ['http_code' => 404]);
        }));
    }
}
