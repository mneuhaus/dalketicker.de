<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ClubHangoverImporter;
use App\Importer\ImportedEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Invented parties in the shape of the club's events page. */
final class ClubHangoverImporterTest extends TestCase
{
    public function testAPartyIsItsHeadingAndTheTextBelow(): void
    {
        $events = $this->import('<h1>EVENTS</h1><p>Alle Termine im Überblick.</p>'
            .'<h1>Musterparty</h1><p>📅 Samstag, 14.06.2031</p><p>Beginn: 22:00 Uhr</p><p>Die beste Musik der Stadt.</p>');

        self::assertCount(1, $events);
        self::assertSame('Musterparty', $events[0]->title);
        self::assertSame('2031-06-14 22:00', $events[0]->startsAt->format('Y-m-d H:i'));
        self::assertFalse($events[0]->allDay);
        self::assertSame('party', $events[0]->categorySlug);
        self::assertStringContainsString('Die beste Musik der Stadt.', (string) $events[0]->description);
    }

    public function testTextUnderAnEmptyHeadingBelongsToTheTitleBeforeIt(): void
    {
        $events = $this->import('<h1>EVENTS</h1>'
            .'<h1>Erste Musterparty</h1><h1> </h1><p>Am 20. Juni 2031 wird gefeiert.</p>'
            .'<h1>Zweite Musterparty</h1><h1></h1><h1></h1><p>📅 Freitag, 27.06.2031</p>');

        self::assertSame(
            ['Erste Musterparty 2031-06-20', 'Zweite Musterparty 2031-06-27'],
            array_map(static fn (ImportedEvent $e): string => $e->title.' '.$e->startsAt->format('Y-m-d'), $events),
        );
    }

    public function testTheDateNamedFirstIsThePartysDate(): void
    {
        $events = $this->import('<h1>Musterparty</h1><p>Am 24.12.2031 holen wir die Klassiker raus.</p><p>#12Dezember2031 war auch schön.</p>'
            .'<h1>Sommerfest</h1><p>Am 5. Juli 2031 im Garten, Karten bis 01.07.2031.</p>');

        self::assertSame(['2031-12-24', '2031-07-05'], array_map(static fn (ImportedEvent $e): string => $e->startsAt->format('Y-m-d'), $events));
    }

    public function testAWeekdayThatFitsNoNearbyYearMarksALeftoverText(): void
    {
        // Next year's 16th of December, announced on the weekday before the right one.
        $date = new \DateTimeImmutable('first day of December next year');
        $date = $date->setDate((int) $date->format('Y'), 12, 16);
        $days = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        $right = $days[(int) $date->format('N') - 1];
        // A weekday no 16.12. has in last, this or next year.
        $taken = [];
        foreach ([-1, 0, 1] as $offset) {
            $taken[] = $days[(int) $date->modify(sprintf('%+d year', $offset - 1))->format('N') - 1];
        }
        $wrong = array_values(array_diff($days, $taken))[0];

        self::assertSame([], $this->import("<h1>Alte Party</h1><p>Am $wrong, 16.12. heißt es wieder tanzen.</p>"));
        self::assertCount(1, $this->import("<h1>Musterparty</h1><p>Am $right, 16.12.".$date->format('Y').' heißt es tanzen.</p>'));
    }

    public function testAHeadingWithoutADateIsNoParty(): void
    {
        self::assertSame([], $this->import('<h1>Location</h1><p>Unsere Räume mitten in der Stadt.</p>'));
    }

    public function testTheSamePartyAnnouncedInTwoLanguagesIsOneEvent(): void
    {
        $events = $this->import('<h1>Musterparty</h1><p>14.06.2031 – wir feiern!</p><h1>Musterparty</h1><p>14.06.2031 – świętujemy!</p>');

        self::assertCount(1, $events);
    }

    /** @return list<ImportedEvent> */
    private function import(string $body): array
    {
        $importer = new ClubHangoverImporter(new MockHttpClient(new MockResponse('<html><body>'.$body.'</body></html>')));
        $source = new Source('club_hangover', 'Club Hangover', SourceType::Html, new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));

        return iterator_to_array($importer->import($source), false);
    }
}
