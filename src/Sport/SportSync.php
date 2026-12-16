<?php

declare(strict_types=1);

namespace App\Sport;

use App\Entity\SportOffer;
use App\Entity\SportProvider;
use App\Repository\SportOfferRepository;
use App\Service\CityNormalizer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Compares what a check read from a provider's pages with what the ticker
 * has on file for it and decides, in plain code, what that means:
 *
 *  - on the page and on file, identical: confirmed, the "Stand" date moves on
 *  - on the page and on file, details differ: a proposed change for an admin
 *  - on the page, not on file: a new offer waiting for an admin's yes
 *  - on file, not on the page: a proposed removal; missed a second time in a
 *    row, the offer is taken down
 *
 * Nothing a visitor sees changes without an admin, except that an offer the
 * page no longer shows disappears.
 */
final class SportSync
{
    /**
     * Fields whose wording differs between two readings of the same page
     * without the offer having changed. They follow the latest reading
     * silently instead of filling the review list.
     */
    private const QUIET_FIELDS = ['sportLabel', 'audiences', 'sourceUrl'];

    public function __construct(
        private readonly SportOfferRepository $offers,
        private readonly EntityManagerInterface $em,
        private readonly CityNormalizer $cities,
    ) {
    }

    /** @param list<OfferDraft> $drafts everything read from the provider's pages in this run */
    public function sync(SportProvider $provider, array $drafts, \DateTimeImmutable $now): SportSyncReport
    {
        $result = $this->reconcile($provider, $this->offers->findForProvider($provider), $drafts, $now);
        foreach ($result['created'] as $offer) {
            $this->em->persist($offer);
        }
        foreach ($result['discarded'] as $offer) {
            $this->em->remove($offer);
        }
        $this->em->flush();

        return $result['report'];
    }

    /** The pages did not change: everything shown is confirmed as it stands. */
    public function confirmUnchanged(SportProvider $provider, \DateTimeImmutable $now): int
    {
        $confirmed = 0;
        foreach ($this->offers->findForProvider($provider) as $offer) {
            if ($offer->isPublished() && !$offer->needsReview()) {
                $offer->confirm($now);
                ++$confirmed;
            }
        }
        $this->em->flush();

        return $confirmed;
    }

    /**
     * The comparison itself, without touching the database.
     *
     * @param list<SportOffer> $stored
     * @param list<OfferDraft> $drafts
     *
     * @return array{report: SportSyncReport, created: list<SportOffer>, discarded: list<SportOffer>}
     */
    public function reconcile(SportProvider $provider, array $stored, array $drafts, \DateTimeImmutable $now): array
    {
        $report = new SportSyncReport(\count($drafts));
        $created = [];

        $onFile = [];
        foreach ($stored as $offer) {
            $onFile[$offer->identity()] ??= $offer;
        }
        $matched = [];
        $unmatched = [];
        foreach ($drafts as $draft) {
            $fields = SportOffer::fieldsOf($draft, $this->cityOf($draft, $provider));
            $offer = $onFile[$draft->identity()] ?? null;
            if ($offer === null || isset($matched[spl_object_id($offer)])) {
                $unmatched[] = $fields;
                continue;
            }
            $matched[spl_object_id($offer)] = true;
            $this->seenAgain($offer, $fields, $now, $report);
        }

        foreach ($unmatched as $fields) {
            $moved = $this->movedOffer($stored, $matched, $fields);
            if ($moved !== null) {
                // The group is still there but at another time: what is shown
                // is wrong until an admin looks, so it is not confirmed.
                $matched[spl_object_id($moved)] = true;
                $moved->proposeChange($fields);
                ++$report->changed;
                continue;
            }
            $created[] = new SportOffer($provider, $fields, $now);
            ++$report->created;
        }

        $discarded = [];
        foreach ($stored as $offer) {
            if (isset($matched[spl_object_id($offer)])) {
                continue;
            }
            if ($offer->getStatus() === SportOffer::STATUS_PENDING) {
                // Never shown and no longer on the page: nothing to keep.
                $discarded[] = $offer;
            } elseif ($offer->isPublished()) {
                $offer->markMissing($now) ? ++$report->takenDown : ++$report->missing;
            }
        }

        return ['report' => $report, 'created' => $created, 'discarded' => $discarded];
    }

    /** @param array<string, mixed> $fields */
    private function seenAgain(SportOffer $offer, array $fields, \DateTimeImmutable $now, SportSyncReport $report): void
    {
        switch ($offer->getStatus()) {
            case SportOffer::STATUS_PENDING:
                $offer->apply($fields, $now);

                return;
            case SportOffer::STATUS_GONE:
                $offer->reappear($fields, $now);
                ++$report->created;

                return;
            case SportOffer::STATUS_REJECTED:
                return;
        }

        $changes = $offer->differences($fields);
        $quiet = array_intersect_key($changes, array_flip(self::QUIET_FIELDS));
        if ($quiet !== []) {
            $offer->apply(array_merge($offer->fields(), array_map(static fn (array $change): mixed => $change[1], $quiet)), $now);
        }
        $offer->confirm($now);
        if (array_diff_key($changes, $quiet) !== []) {
            $offer->proposeChange($fields);
            ++$report->changed;
        } else {
            ++$report->confirmed;
        }
    }

    /**
     * A published offer of the same group that the page no longer shows at
     * its old time: same name and either the same day (time moved) or the
     * same start (day moved).
     *
     * @param list<SportOffer>     $stored
     * @param array<int, true>     $matched
     * @param array<string, mixed> $fields
     */
    private function movedOffer(array $stored, array $matched, array $fields): ?SportOffer
    {
        $titleKey = OfferDraft::titleKey((string) $fields['title']);
        $best = null;
        $bestDistance = \PHP_INT_MAX;
        foreach ($stored as $offer) {
            if (isset($matched[spl_object_id($offer)]) || !$offer->isPublished() || OfferDraft::titleKey($offer->getTitle()) !== $titleKey) {
                continue;
            }
            if ($offer->getWeekday() === $fields['weekday']) {
                $distance = abs($offer->getStartMinute() - (int) $fields['start']);
            } elseif ($offer->getStartMinute() === $fields['start']) {
                $distance = 10000 + abs($offer->getWeekday() - (int) $fields['weekday']);
            } else {
                continue;
            }
            if ($distance < $bestDistance) {
                $best = $offer;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /** The offer's municipality: the one the page names if it is a real one, otherwise the provider's. */
    private function cityOf(OfferDraft $draft, SportProvider $provider): string
    {
        $region = $provider->getRegion();
        $home = $this->cities->normalize($provider->getCity(), $region) ?? $provider->getCity();
        $named = trim((string) $draft->city);
        $city = $this->cities->normalize($named, $region);
        if ($city === null || $city === $home || !$this->cities->isMunicipality($city, $region)) {
            return $home;
        }

        return $this->namesTown($named, $city) ? $city : $home;
    }

    /**
     * Guards the town normalizer's generous prefix matching against things
     * that are no town: "Halle 2" and "Halle Kaunitz" are sports halls, not
     * Halle (Westf.). A district name ("Sürenheide"), the town itself or the
     * town with a suffix ("Rietberg-Mastholte", "Rietberg Mastholte") pass.
     */
    private function namesTown(string $named, string $city): bool
    {
        if (preg_match('/\d/', $named) === 1) {
            return false;
        }
        $base = mb_strtolower(trim((string) preg_replace('/\s*\(.*$/u', '', $city)));
        $named = mb_strtolower($named);
        if (!str_starts_with($named, $base)) {
            return true;
        }
        // Another town's name that is also an everyday word needs more than
        // the bare word, and more than a word after it.
        $everydayWord = $base === 'halle';
        if ($named === $base) {
            return !$everydayWord;
        }
        $rest = mb_substr($named, mb_strlen($base));

        return preg_match('/^(?:-|\/| \(| i\. ?w)/u', $rest) === 1 || (!$everydayWord && preg_match('/^ \p{L}/u', $rest) === 1);
    }
}
