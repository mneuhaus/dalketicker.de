<?php

declare(strict_types=1);

namespace App\Sport;

use App\Ai\AiDeclinedException;
use App\Ai\AiUnavailableException;
use App\Entity\SportOffer;
use App\Entity\SportProvider;
use App\Repository\SportOfferRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * One check of one provider: fetch its pages, and only if they changed since
 * the last check have the model read them and compare the result with the
 * offers on file. Most weeks nothing changed, and then no model is asked.
 *
 * Whatever goes wrong (a page down, the API unreachable, a reading that looks
 * wrong) ends the check with a message and leaves the offers as they were.
 */
final class SportChecker
{
    /** With at least this many offers shown, a reading that finds fewer than half of them is not believed. */
    private const SHRINK_GUARD_FROM = 10;
    /** From this many time ranges on the pages on, a reading of fewer than half of them is pointed out. */
    private const THIN_READING_FROM = 10;
    private const THIN_READING_MARK = ' Auffällig: ';

    public function __construct(
        private readonly SportPageFetcher $fetcher,
        private readonly SportExtractor $extractor,
        private readonly SportSync $sync,
        private readonly SportOfferRepository $offers,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool $force       read the pages with the model even if they did not change
     * @param bool $trustShrink accept a reading that finds far fewer offers than are shown
     *
     * @return bool false when the check failed; status and message are on the provider
     */
    public function check(SportProvider $provider, bool $force = false, bool $trustShrink = false): bool
    {
        $now = $this->clock->now();

        $read = [];
        $changed = $force || $this->offers->hasUnconfirmedRemoval($provider);
        try {
            foreach ($provider->getPages() as $page) {
                $documents = $this->fetcher->read($page->getUrl(), $page->getFollowPattern(), $page->getFollowMode() ?? SportPageFetcher::FOLLOW_ALL);
                $hash = SportPageFetcher::checksum($documents);
                $changed = $changed || $hash !== $page->getContentHash();
                $read[] = [$page, $documents, $hash];
            }
        } catch (\RuntimeException $e) {
            return $this->fail($provider, $now, $e->getMessage());
        }
        if ($read === []) {
            return $this->fail($provider, $now, 'Für diesen Anbieter ist keine Seite hinterlegt.');
        }

        if (!$changed) {
            $confirmed = $this->sync->confirmUnchanged($provider, $now);
            foreach ($read as [$page]) {
                $page->markChecked($now);
            }
            // What the last reading pointed out is still true of an unchanged page.
            $hint = strstr((string) $provider->getLastMessage(), self::THIN_READING_MARK);
            $provider->recordRun($now, SportProvider::STATUS_UNCHANGED, sprintf('Seiten unverändert, %d Angebote bestätigt.', $confirmed).($hint !== false ? $hint : ''));
            $this->em->flush();

            return true;
        }

        if (!$this->extractor->isConfigured()) {
            return $this->fail($provider, $now, 'Seiten haben sich geändert, aber es ist kein KI-Schlüssel gesetzt.');
        }

        $drafts = [];
        $dropped = 0;
        $timeRanges = 0;
        try {
            $known = $this->knownGroups($provider);
            foreach ($read as [$page, $documents]) {
                foreach ($documents as $document) {
                    $timeRanges += PageText::timeRangeCount($document['text']);
                    $found = $this->extractor->extract($provider->getName(), $provider->getCity(), $document['text'], known: $known, pageUrl: $document['url']);
                    $dropped += $found['dropped'];
                    foreach ($found['drafts'] as $draft) {
                        // Visitors are sent to the page that was configured,
                        // not to page 3 of a list or this month's PDF.
                        $drafts[$draft->identity()] ??= $draft->withSourceUrl($page->getUrl());
                    }
                }
            }
        } catch (AiUnavailableException|AiDeclinedException $e) {
            return $this->fail($provider, $now, $e->getMessage());
        }
        // Courses a page still lists although their last session is behind.
        $allRead = \count($drafts);
        $drafts = array_values(array_filter($drafts, static fn (OfferDraft $draft): bool => !OfferDraft::remarkSaysEnded($draft->note, $now)));
        $ended = $allRead - \count($drafts);

        $shown = $this->offers->countPublished($provider);
        if ($drafts === []) {
            return $this->fail($provider, $now, 'Auf den Seiten wurde keine einzige Trainingszeit gefunden.');
        }
        if (!$trustShrink && $shown >= self::SHRINK_GUARD_FROM && \count($drafts) * 2 < $shown) {
            return $this->fail($provider, $now, sprintf('Nur %d Zeiten gelesen, gezeigt werden %d. Das sieht nach einem Lesefehler aus; nichts übernommen.', \count($drafts), $shown));
        }

        $report = $this->sync->sync($provider, $drafts, $now);
        foreach ($read as [$page, , $hash]) {
            $page->markRead($hash, $now);
        }
        $provider->recordRun($now, SportProvider::STATUS_OK, $report->summary()
            .($dropped > 0 ? sprintf(' %d gemeldete Zeiten verworfen (nicht im Seitentext).', $dropped) : '')
            .($ended > 0 ? sprintf(' %d Zeiten abgelaufener Kurse ausgelassen.', $ended) : '')
            .self::thinReadingHint($timeRanges, $allRead));
        $this->em->flush();

        return true;
    }

    /**
     * The groups on file with everything but their days and times: the model
     * keeps name and details for the same group, so two readings of one page
     * agree and the review list holds real changes only.
     *
     * @return list<array{title: string, sport: string, note: ?string, gender: ?string, ageMin: ?int, ageMax: ?int, course: bool, locations: list<string>}>
     */
    private function knownGroups(SportProvider $provider): array
    {
        $known = [];
        foreach ($this->offers->findForProvider($provider) as $offer) {
            if (!\in_array($offer->getStatus(), [SportOffer::STATUS_PUBLISHED, SportOffer::STATUS_PENDING], true)) {
                continue;
            }
            $fields = $offer->fields();
            $key = OfferDraft::titleKey($offer->getTitle());
            $known[$key] ??= [
                'title' => $offer->getTitle(), 'sport' => $offer->getSport(), 'note' => $offer->getNote(), 'gender' => $offer->getGender(),
                'ageMin' => $fields['ageMin'], 'ageMax' => $fields['ageMax'], 'course' => $offer->isCourse(), 'locations' => [],
            ];
            if ($offer->getLocation() !== null && !\in_array($offer->getLocation(), $known[$key]['locations'], true)) {
                $known[$key]['locations'][] = $offer->getLocation();
            }
        }

        return array_values($known);
    }

    /**
     * A dense plan (a grid with a column per hall, team names as codes) is
     * sometimes read only in part, and nothing in the result says so. The
     * pages' own count of time ranges does: far more of them than offers is
     * worth a look, even though opening hours and the like explain some.
     */
    private static function thinReadingHint(int $timeRanges, int $read): string
    {
        return $timeRanges >= self::THIN_READING_FROM && $read * 2 < $timeRanges
            ? sprintf('%s%d Zeitspannen im Seitentext, nur %d Zeiten gelesen. Bitte mit der Seite vergleichen.', self::THIN_READING_MARK, $timeRanges, $read)
            : '';
    }

    private function fail(SportProvider $provider, \DateTimeImmutable $now, string $message): bool
    {
        $this->logger->warning(sprintf('Sport check failed for %s: %s', $provider->getSlug(), $message));
        $provider->recordRun($now, SportProvider::STATUS_FAILED, $message);
        $this->em->flush();

        return false;
    }
}
