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
