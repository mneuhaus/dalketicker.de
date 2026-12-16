<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Region;
use App\Entity\SportOffer;
use App\Entity\SportProvider;
use PHPUnit\Framework\TestCase;

final class SportOfferTest extends TestCase
{
    public function testAcceptingShowsANewOfferAndRejectingRemembersTheNo(): void
    {
        $now = new \DateTimeImmutable('2031-03-10');

        $accepted = $this->offer()->accept($now);
        self::assertTrue($accepted->isPublished());
        self::assertEquals($now, $accepted->getLastConfirmedAt());

        $rejected = $this->offer()->reject($now);
        self::assertSame(SportOffer::STATUS_REJECTED, $rejected->getStatus());
        self::assertFalse($rejected->needsReview());
    }

    public function testAcceptingAProposedChangeAppliesItAndRejectingKeepsWhatIsShown(): void
    {
        $now = new \DateTimeImmutable('2031-03-10');
        $change = ['start' => 20 * 60, 'location' => 'Neue Halle'];

        $offer = $this->offer()->accept($now);
        $offer->proposeChange(array_merge($offer->fields(), $change))->accept($now);
        self::assertSame('20:00 – 22:00', $offer->getTimeLabel());
        self::assertSame('Neue Halle · Verl', $offer->getPlaceLabel());
        self::assertFalse($offer->needsReview());

        $kept = $this->offer()->accept($now);
        $kept->proposeChange(array_merge($kept->fields(), $change))->reject($now);
        self::assertSame('19:30 – 22:00', $kept->getTimeLabel());
        self::assertTrue($kept->isPublished());
    }

    public function testAcceptingAProposedRemovalTakesTheOfferDown(): void
    {
        $now = new \DateTimeImmutable('2031-03-10');
        $offer = $this->offer()->accept($now);
        $offer->markMissing($now);

        self::assertSame(SportOffer::STATUS_GONE, $offer->accept($now)->getStatus());
    }

    public function testLabelsSayWhatThePageSaidAndNothingMore(): void
    {
        self::assertSame('ab 15:00', $this->offer(['end' => null, 'start' => 15 * 60])->getTimeLabel());
        self::assertSame('Verl', $this->offer(['location' => null])->getPlaceLabel());
        self::assertSame('Sporthalle Verl-Kaunitz', $this->offer(['location' => 'Sporthalle Verl-Kaunitz'])->getPlaceLabel(), 'the town is not repeated');

        self::assertNull($this->offer()->getAgeLabel());
        self::assertSame('6 bis 8 Jahre', $this->offer(['ageMin' => 6, 'ageMax' => 8])->getAgeLabel());
        self::assertSame('ab 16 Jahren', $this->offer(['ageMin' => 16])->getAgeLabel());
        self::assertSame('bis 10 Jahre', $this->offer(['ageMax' => 10])->getAgeLabel());

        self::assertNull($this->offer()->getGenderLabel(), 'no word on the page, no label');
        self::assertSame('nur Mädchen', $this->offer(['gender' => 'weiblich', 'audiences' => ['kinder', 'jugend']])->getGenderLabel());
        self::assertSame('nur Männer', $this->offer(['gender' => 'maennlich', 'audiences' => ['erwachsene']])->getGenderLabel());
        self::assertSame('nur Mädchen und Frauen', $this->offer(['gender' => 'weiblich', 'audiences' => []])->getGenderLabel());
        self::assertSame('gemischt', $this->offer(['gender' => 'gemischt'])->getGenderLabel());
    }

    public function testTheCatchAllSportShowsThePagesOwnWord(): void
    {
        self::assertSame('Ultimate Quidditch', $this->offer(['sport' => 'sonstiges', 'sportLabel' => 'Ultimate Quidditch'])->getSportName());
        self::assertSame('Tischtennis', $this->offer(['sportLabel' => 'TT'])->getSportName());
        self::assertSame('weitere', $this->offer(['sport' => 'gibt-es-nicht'])->getGroup());
    }

    /** @param array<string, mixed> $fields */
    private function offer(array $fields = []): SportOffer
    {
        $provider = new SportProvider(new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'), 'tv-muster', 'TV Muster', 'Verl');

        return new SportOffer($provider, $fields + [
            'sport' => 'tischtennis', 'sportLabel' => 'Tischtennis', 'title' => 'Tischtennis Erwachsene', 'weekday' => 2,
            'start' => 19 * 60 + 30, 'end' => 22 * 60, 'location' => 'Turnhalle Musterschule', 'city' => 'Verl',
            'ageMin' => null, 'ageMax' => null, 'audiences' => ['erwachsene'], 'gender' => null, 'course' => false,
            'note' => null, 'sourceUrl' => 'https://verein.example/training',
        ], new \DateTimeImmutable('2031-01-01'));
    }
}
