<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\OfferDraft;
use PHPUnit\Framework\TestCase;

final class OfferDraftTest extends TestCase
{
    public function testAnAgeSpanDecidesTheAudiences(): void
    {
        self::assertSame(['kinder'], OfferDraft::audiencesFor(6, 8, []));
        self::assertSame(['kinder', 'jugend'], OfferDraft::audiencesFor(10, 17, []));
        self::assertSame(['jugend', 'erwachsene', 'senioren'], OfferDraft::audiencesFor(16, 80, []));
        self::assertSame(['kinder'], OfferDraft::audiencesFor(null, 10, ['erwachsene']), 'a stated age beats a stated audience');
    }

    public function testAnOpenUpperEndStopsAtTheAdultsUnlessItStartsLate(): void
    {
        self::assertSame(['jugend', 'erwachsene'], OfferDraft::audiencesFor(16, null, []));
        self::assertSame(['erwachsene', 'senioren'], OfferDraft::audiencesFor(50, null, []));
        self::assertSame(['senioren'], OfferDraft::audiencesFor(60, null, []));
    }

    public function testARemarkTellsWhenACourseIsOver(): void
    {
        $today = new \DateTimeImmutable('2026-12-17 10:00', new \DateTimeZone('Europe/Berlin'));
        $ended = static fn (?string $note): bool => OfferDraft::remarkSaysEnded($note, $today);

        self::assertTrue($ended('Kurs 08.09.–08.12.2026, 12 Einheiten'));
        self::assertTrue($ended('8 Termine, 29.10. bis 17.12.2025'));
        self::assertTrue($ended('ab 10.09.2026, 8 Termine'));
        self::assertTrue($ended('ab 22.9.25, 10 Termine'));
        self::assertTrue($ended('Kursstart 3.11.2025, Anmeldung bis 12.10.2025'));

        self::assertFalse($ended('10 Termine 04.01.–08.03.2027'), 'still to come');
        self::assertFalse($ended('Start 15.01.2027, 10 Termine'));
        self::assertFalse($ended('Neu, Start 05.11.2026, 7 Termine'), 'the last session is this week');
        self::assertFalse($ended('Ab 05.02.2025'), 'a group that says when it began goes on');
        self::assertFalse($ended('Trainingspause 22.12.–7.1.'), 'no year, no verdict');
        self::assertFalse($ended('nicht in den Ferien'));
        self::assertFalse($ended(null));
    }

    public function testWithoutAnAgeTheStatedAudiencesCountInTheirFixedOrder(): void
    {
        self::assertSame(['jugend', 'senioren'], OfferDraft::audiencesFor(null, null, ['senioren', 'jugend', 'unbekannt']));
        self::assertSame([], OfferDraft::audiencesFor(null, null, []));
    }

    public function testTheSameGroupAtTheSameTimeIsOneOfferHoweverItIsSpelledOrFiled(): void
    {
        self::assertSame(
            OfferDraft::identityOf('1. Herren', 2, 1140),
            OfferDraft::identityOf(' 1.Herren', 2, 1140),
        );
        self::assertSame(OfferDraft::identityOf('Mädchen Fußball', 2, 1140), OfferDraft::identityOf('Maedchen-Fussball', 2, 1140));
        self::assertNotSame(OfferDraft::identityOf('1. Herren', 2, 1140), OfferDraft::identityOf('1. Herren', 4, 1140));
        self::assertNotSame(OfferDraft::identityOf('1. Herren', 2, 1140), OfferDraft::identityOf('2. Herren', 2, 1140));
    }
}
