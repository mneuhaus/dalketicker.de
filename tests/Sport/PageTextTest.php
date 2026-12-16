<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\PageText;
use PHPUnit\Framework\TestCase;

final class PageTextTest extends TestCase
{
    public function testKeepsTheStructureOfATrainingPlanAndDropsTheSiteAroundIt(): void
    {
        $text = PageText::fromHtml(<<<'HTML'
            <html><body>
              <header><a href="/">Musterverein</a></header>
              <nav><a href="/kontakt">Kontakt</a></nav>
              <main>
                <h2>Tischtennis</h2>
                <table>
                  <tr><th>Gruppe</th><th>Tag</th><th>Zeit</th></tr>
                  <tr><td>Jugend</td><td>Montag</td><td>18:00 – 19:30</td></tr>
                </table>
                <article><header>Lauftreff</header><p>Dienstag 19 Uhr<br>Treffpunkt Waldparkplatz</p></article>
                <script>track()</script>
              </main>
              <footer>Impressum</footer>
            </body></html>
            HTML);

        self::assertStringContainsString("## Tischtennis\n", $text);
        self::assertStringContainsString('| Jugend | Montag | 18:00 – 19:30', $text);
        self::assertStringContainsString("Lauftreff\n", $text, 'a card keeps its own header');
        self::assertStringContainsString("Dienstag 19 Uhr\nTreffpunkt Waldparkplatz", $text);
        foreach (['Musterverein', 'Kontakt', 'Impressum', 'track()'] as $gone) {
            self::assertStringNotContainsString($gone, $text);
        }
    }

    public function testAListInsideAFormIsStillRead(): void
    {
        $text = PageText::fromHtml('<body><form><input name="q"><select><option>Alle</option></select><ul><li>Yoga, Mittwoch 18:00</li></ul></form></body>');

        self::assertSame('Yoga, Mittwoch 18:00', $text);
    }

    public function testATinyMainDoesNotHideThePage(): void
    {
        $plan = str_repeat('<p>Gymnastik Montag 09:00 – 10:00</p>', 20);
        $text = PageText::fromHtml("<body><main><p>Willkommen</p></main><div>$plan</div></body>");

        self::assertStringContainsString('Gymnastik Montag 09:00 – 10:00', $text);
    }

    public function testContactDataIsRedactedButTimesAndDatesStay(): void
    {
        $text = PageText::redact("Montag 18.00-19.00 Uhr, Di 09:15 – 10:15, Pause 23.12.–6.1., ab 01.03.2031\nTel. 0171-5550123, (05241) 55 501 23, +49 5241 5550123, info@verein.example, info (at) verein.example");

        self::assertStringContainsString('Montag 18.00-19.00 Uhr, Di 09:15 – 10:15, Pause 23.12.–6.1., ab 01.03.2031', $text);
        self::assertSame(3, substr_count($text, '[Telefon]'));
        self::assertSame(2, substr_count($text, '[E-Mail]'));
        self::assertStringNotContainsString('555', $text);
    }

    public function testCountsTimeRangesInTheirCommonSpellings(): void
    {
        self::assertSame(4, PageText::timeRangeCount('Mo 18:00–19:30 | Di 9.30 - 10.30 Uhr | Mi 17.00 Uhr bis 18.00 Uhr | Do 19-20 Uhr | Fr 15:00'));
    }

    public function testKnowsWhetherATextNamesATime(): void
    {
        $text = 'Dienstag 19 Uhr, Mittwoch 9.30-10.30, Freitag 18-20 Uhr, Halle 1, ab 16 Jahren';

        self::assertTrue(PageText::mentionsTime($text, 19 * 60));
        self::assertTrue(PageText::mentionsTime($text, 9 * 60 + 30));
        self::assertTrue(PageText::mentionsTime($text, 18 * 60));
        self::assertFalse(PageText::mentionsTime($text, 16 * 60), 'an age is no time');
        self::assertFalse(PageText::mentionsTime($text, 9 * 60), '9.30 is not 9:00');
        self::assertFalse(PageText::mentionsTime($text, 17 * 60));
    }

    public function testALongTextIsCutAtHeadingsAndLaterPartsKnowTheirHeading(): void
    {
        $text = "## Turnen\n\n".implode("\n\n", array_fill(0, 30, 'Kinderturnen Montag 15:00'))."\n\n## Wasser\n\n".implode("\n\n", array_fill(0, 30, 'Schwimmen Freitag 17:00'));
        $parts = PageText::parts($text, 600);

        self::assertGreaterThan(2, \count($parts));
        self::assertSame('', $parts[0]['context']);
        self::assertSame('## Turnen', $parts[1]['context'], 'a part that starts inside a section is told its heading');
        $last = $parts[array_key_last($parts)];
        self::assertTrue($last['context'] === '## Wasser' || str_contains($last['body'], '## Wasser'), 'the last part knows it is about water');
        self::assertSame($text, implode("\n\n", array_column($parts, 'body')), 'nothing is lost or repeated');
    }

    public function testAShortTextStaysWhole(): void
    {
        self::assertSame([['context' => '', 'body' => 'Yoga Mittwoch 18:00']], PageText::parts(" Yoga Mittwoch 18:00\n", 1000));
        self::assertSame([], PageText::parts('   ', 1000));
    }
}
