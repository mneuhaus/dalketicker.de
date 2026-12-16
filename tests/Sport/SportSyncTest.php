<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Entity\Region;
use App\Entity\SportOffer;
use App\Entity\SportProvider;
use App\Repository\SportOfferRepository;
use App\Service\CityNormalizer;
use App\Sport\OfferDraft;
use App\Sport\SportSync;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** What a check's reading means for the offers on file. Invented data throughout. */
final class SportSyncTest extends TestCase
{
    private SportProvider $provider;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->provider = new SportProvider(new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'), 'tv-muster', 'TV Muster', 'Verl');
        $this->now = new \DateTimeImmutable('2031-03-10 06:00');
    }

    public function testAnOfferReadForTheFirstTimeWaitsForAnAdmin(): void
    {
        $result = $this->reconcile([], [$this->draft()]);

        self::assertCount(1, $result['created']);
        self::assertSame(SportOffer::STATUS_PENDING, $result['created'][0]->getStatus());
        self::assertNull($result['created'][0]->getLastConfirmedAt());
        self::assertSame('1 Zeiten gelesen, 1 neu.', $result['report']->summary());
    }

    public function testAPublishedOfferStillOnThePageIsConfirmed(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');

        $report = $this->reconcile([$offer], [$this->draft()])['report'];

        self::assertSame(1, $report->confirmed);
        self::assertFalse($report->needsReview());
        self::assertEquals($this->now, $offer->getLastConfirmedAt());
        self::assertFalse($offer->needsReview());
    }

    public function testOtherDetailsBecomeAProposalAndTheShownOfferStaysAsItIs(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');

        $report = $this->reconcile([$offer], [$this->draft(location: 'Neue Dreifachhalle', end: 21 * 60)])['report'];

        self::assertSame(1, $report->changed);
        self::assertSame('Turnhalle Musterschule', $offer->getLocation());
        self::assertSame(['Ende: 22:00 → 21:00', 'Ort: Turnhalle Musterschule → Neue Dreifachhalle'], $offer->getProposedChangeLines());
        self::assertEquals($this->now, $offer->getLastConfirmedAt(), 'day and start still hold');
    }

    public function testWordingThatDiffersBetweenTwoReadingsFollowsQuietly(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');

        $report = $this->reconcile([$offer], [$this->draft(sportLabel: 'TT', audiences: ['erwachsene', 'senioren'])])['report'];

        self::assertSame(1, $report->confirmed);
        self::assertFalse($offer->needsReview());
        self::assertSame(['erwachsene', 'senioren'], $offer->getAudiences());
    }

    public function testAGroupThatMovedToAnotherTimeIsAProposedChangeNotAConfirmation(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');

        $result = $this->reconcile([$offer], [$this->draft(start: 20 * 60)]);

        self::assertSame([], $result['created'], 'not one offer gone and one new');
        self::assertSame(1, $result['report']->changed);
        self::assertSame(['Beginn: 19:30 → 20:00'], $offer->getProposedChangeLines());
        self::assertEquals(new \DateTimeImmutable('2031-01-01'), $offer->getLastConfirmedAt(), 'the shown time is no longer right');
    }

    public function testAnOfferThePageNoLongerShowsIsTakenDownOnlyOnTheSecondMiss(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');

        $first = $this->reconcile([$offer], [$this->draft(title: 'Etwas anderes', weekday: 6, start: 600)])['report'];
        self::assertSame(1, $first->missing);
        self::assertTrue($offer->isPublished());
        self::assertTrue($offer->isRemovalProposed());

        $second = $this->reconcile([$offer], [$this->draft(title: 'Etwas anderes', weekday: 6, start: 600)])['report'];
        self::assertSame(1, $second->takenDown);
        self::assertSame(SportOffer::STATUS_GONE, $offer->getStatus());
    }

    public function testFoundAgainInBetweenTheCountStartsOver(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');
        $this->reconcile([$offer], [$this->draft(title: 'Etwas anderes', weekday: 6, start: 600)]);

        $this->reconcile([$offer], [$this->draft()]);

        self::assertSame(0, $offer->getMissingRuns());
        self::assertFalse($offer->needsReview());
    }

    public function testAnUnacceptedOfferThatLeftThePageIsDroppedAndARejectedOneStaysRejected(): void
    {
        $pending = new SportOffer($this->provider, SportOffer::fieldsOf($this->draft(title: 'Kurz da'), 'Verl'), $this->now);
        $rejected = new SportOffer($this->provider, SportOffer::fieldsOf($this->draft(), 'Verl'), $this->now);
        $rejected->reject($this->now);

        $result = $this->reconcile([$pending, $rejected], [$this->draft()]);

        self::assertSame([$pending], $result['discarded']);
        self::assertSame([], $result['created'], 'what an admin turned down is not brought up again');
        self::assertSame(SportOffer::STATUS_REJECTED, $rejected->getStatus());
    }

    public function testAnOfferThatComesBackAfterItWasGoneAsksAgain(): void
    {
        $offer = $this->published($this->draft(), '2031-01-01');
        $offer->markMissing($this->now);
        $offer->markMissing($this->now);

        $this->reconcile([$offer], [$this->draft()]);

        self::assertSame(SportOffer::STATUS_PENDING, $offer->getStatus());
    }

    public function testTheTownComesFromThePageOnlyIfItIsARealOne(): void
    {
        $created = $this->reconcile([], [
            $this->draft(title: 'A', city: 'Sürenheide'),
            $this->draft(title: 'B', city: 'Halle 2'),
            $this->draft(title: 'C', city: 'Kreis Gütersloh'),
            $this->draft(title: 'D', city: null),
        ])['created'];

        self::assertSame(['Verl', 'Verl', 'Verl', 'Verl'], array_map(static fn (SportOffer $o): string => $o->getCity(), $created));

        $elsewhere = $this->reconcile([], [
            $this->draft(title: 'E', city: 'Rietberg-Mastholte'),
            $this->draft(title: 'F', city: 'Halle (Westf.)'),
            $this->draft(title: 'G', city: 'Halle'),
            $this->draft(title: 'H', city: 'Halle Kaunitz'),
            $this->draft(title: 'I', city: 'Rietberg Mastholte'),
        ])['created'];
        self::assertSame(['Rietberg', 'Halle (Westf.)', 'Verl', 'Verl', 'Rietberg'], array_map(static fn (SportOffer $o): string => $o->getCity(), $elsewhere));
    }

    /**
     * @param list<SportOffer> $stored
     * @param list<OfferDraft> $drafts
     *
     * @return array{report: \App\Sport\SportSyncReport, created: list<SportOffer>, discarded: list<SportOffer>}
     */
    private function reconcile(array $stored, array $drafts): array
    {
        $sync = new SportSync($this->createStub(SportOfferRepository::class), $this->createStub(EntityManagerInterface::class), new CityNormalizer());

        return $sync->reconcile($this->provider, $stored, $drafts, $this->now);
    }

    private function published(OfferDraft $draft, string $confirmedAt): SportOffer
    {
        return (new SportOffer($this->provider, SportOffer::fieldsOf($draft, 'Verl'), new \DateTimeImmutable($confirmedAt)))
            ->accept(new \DateTimeImmutable($confirmedAt));
    }

    /** @param list<string> $audiences */
    private function draft(
        string $title = 'Tischtennis Erwachsene',
        int $weekday = 2,
        int $start = 19 * 60 + 30,
        ?int $end = 22 * 60,
        ?string $location = 'Turnhalle Musterschule',
        ?string $city = null,
        ?string $sportLabel = 'Tischtennis',
        array $audiences = ['erwachsene'],
    ): OfferDraft {
        return new OfferDraft('tischtennis', $sportLabel, $title, $weekday, $start, $end, $location, $city, null, null, $audiences, null, false, null, 'https://verein.example/training');
    }
}
