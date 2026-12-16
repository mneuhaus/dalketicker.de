<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Region;
use App\Entity\Source;
use App\Enum\EventStatus;
use App\Search\EventFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Event>
 */
class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    /**
     * Visible upcoming events, ordered chronologically. "Upcoming" means the
     * event has not finished yet: its end (or start, if no end) is >= now.
     *
     * @return Event[]
     */
    public function findUpcoming(EventFilter $filter, int $limit = 50, int $offset = 0, ?Region $region = null): array
    {
        $qb = $this->visibleQueryBuilder($filter, $region);
        $this->applyUpcomingWindow($qb, $filter);
        $this->applySeriesCollapse($qb, $filter);

        // Sort by an "effective" start: events already running (started before
        // today but not yet ended, e.g. exhibitions) sort as if they start
        // today, so long-runners don't dominate the top with old start dates.
        $todayStart = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin')));

        $events = $qb
            ->addSelect('CASE WHEN e.startsAt < :todayStart THEN :todayStart ELSE e.startsAt END AS HIDDEN effStart')
            ->setParameter('todayStart', $todayStart)
            ->orderBy('effStart', 'ASC')
            ->addOrderBy('e.startsAt', 'ASC')
            // Unique tiebreaker: without it, ties (same startsAt) have no stable
            // order and OFFSET pagination can duplicate/drop events across pages.
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
        $this->preloadCategories($events);

        return $events;
    }

    public function countUpcoming(EventFilter $filter, ?Region $region = null): int
    {
        $qb = $this->visibleQueryBuilder($filter, $region);
        $this->applyUpcomingWindow($qb, $filter);
        $this->applySeriesCollapse($qb, $filter);

        return (int) $qb->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * Series-label data for the upcoming list: for each recurring entry (same
     * title + venue, ≥2 upcoming occurrences) the total count and the last date,
     * so the (single, collapsed) card can show "täglich · bis 26. Juni" instead
     * of appearing once per day. Keyed by "<title>|<venueId>".
     *
     * @return array<string, array{count: int, last: \DateTimeImmutable, daily: bool}>
     */
    public function seriesLabelInfo(EventFilter $filter, ?Region $region = null): array
    {
        if ($filter->onlySaved) {
            return [];
        }

        $qb = $this->visibleQueryBuilder($filter, $region);
        $qb->andWhere(self::stillRelevantDql('e', 'seriesFloor'));
        self::setRelevanceFloor($qb, 'seriesFloor', $this->seriesFloor($filter));
        if ($filter->to !== null) {
            $qb->andWhere('e.startsAt < :seriesTo')->setParameter('seriesTo', $filter->to->modify('+1 day'));
        }

        $rows = $qb
            ->select('e.title AS title', 'IDENTITY(e.venue) AS venueId', 'COUNT(e.id) AS cnt', 'MAX(COALESCE(e.endsAt, e.startsAt)) AS lastAt', 'MIN(e.startsAt) AS firstAt')
            ->groupBy('e.title')->addGroupBy('e.venue')
            ->having('COUNT(e.id) > 1')
            ->getQuery()
            ->getResult();

        $info = [];
        foreach ($rows as $row) {
            $first = $this->toDate($row['firstAt']);
            $last = $this->toDate($row['lastAt']);
            $count = (int) $row['cnt'];
            $spanDays = $first->diff($last)->days + 1;
            $info[$row['title'].'|'.($row['venueId'] ?? '')] = [
                'count' => $count,
                'last' => $last,
                // "Daily" when the occurrences cover (almost) every day of the run.
                'daily' => $count >= $spanDays * 0.8,
            ];
        }

        return $info;
    }

    private function toDate(mixed $value): \DateTimeImmutable
    {
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        return new \DateTimeImmutable((string) $value, new \DateTimeZone('Europe/Berlin'));
    }

    private function seriesFloor(EventFilter $filter): \DateTimeImmutable
    {
        return $filter->from ?? $this->berlinNow();
    }

    /** "Now" in the timezone every date in this application is reasoned about in. */
    private function berlinNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * Collapse recurring series (same title + venue) to a single card: keep only
     * the soonest still-upcoming occurrence. Skipped for "Meine Events" (there the
     * user picked specific occurrences). {@see seriesLabelInfo} supplies the label.
     */
    private function applySeriesCollapse(QueryBuilder $qb, EventFilter $filter): void
    {
        if ($filter->onlySaved) {
            return;
        }

        // Keep only the soonest still-upcoming occurrence of each series
        // (same title + venue). The representative must be picked among the
        // occurrences that are actually visible under the current filter —
        // otherwise a series whose earliest occurrence doesn't match the
        // category/search filter (categories are assigned per occurrence) or
        // comes from a disabled source would suppress the whole series.
        // Title/venue/city are series-invariant and need no repetition here.
        // The :q/:categorySlugs parameters are shared with the outer query.
        // Ties on the exact same startsAt (e.g. not-yet-rededuped copies of
        // one event) break on id — a plain MIN(startsAt) would show them all.
        $joins = ' JOIN e2.source s2';
        $conditions = '';
        if ($filter->q !== null) {
            $joins .= ' LEFT JOIN e2.venue v2';
            $conditions .= ' AND (LOWER(e2.title) LIKE :q OR LOWER(e2.description) LIKE :q OR LOWER(v2.name) LIKE :q OR LOWER(v2.city) LIKE :q OR LOWER(s2.name) LIKE :q)';
        }
        if ($filter->categorySlugs !== []) {
            $joins .= ' JOIN e2.categories c2';
            $conditions .= ' AND c2.slug IN (:categorySlugs)';
        }
        if ($filter->course === 'only') {
            $conditions .= ' AND e2.isCourse = true';
        } elseif ($filter->course === 'hide') {
            $conditions .= ' AND e2.isCourse = false';
        }

        $qb->andWhere(
            'NOT EXISTS ('
            .'SELECT e2.id FROM '.Event::class.' e2'.$joins.' '
            .'WHERE e2.title = e.title '
            .'AND (IDENTITY(e2.venue) = IDENTITY(e.venue) OR (e2.venue IS NULL AND e.venue IS NULL)) '
            .'AND e2.region = e.region '
            .'AND e2.status = :published '
            .'AND s2.enabled = true '
            .'AND '.self::stillRelevantDql('e2', 'seriesFloor')
            .$conditions
            .' AND (e2.startsAt < e.startsAt OR (e2.startsAt = e.startsAt AND e2.id < e.id))'
            .')'
        );
        self::setRelevanceFloor($qb, 'seriesFloor', $this->seriesFloor($filter));
    }

    /**
     * Visible events overlapping the half-open range [$start, $end), ordered
     * chronologically. Multi-day events that straddle the bounds are included.
     *
     * @return Event[]
     */
    public function findInRange(\DateTimeImmutable $start, \DateTimeImmutable $end, EventFilter $filter, ?Region $region = null): array
    {
        // The lower bound is the shared relevance predicate (not a plain
        // COALESCE >= start), so a timed event ending exactly at the range
        // start — Sunday 00:00 — doesn't bleed into the following week.
        $qb = $this->visibleQueryBuilder($filter, $region)
            ->andWhere('e.startsAt < :end')
            ->andWhere(self::stillRelevantDql('e', 'start'))
            ->setParameter('end', $end)
            ->orderBy('e.startsAt', 'ASC')
            ->addOrderBy('e.id', 'ASC');
        self::setRelevanceFloor($qb, 'start', $start);
        $events = $qb->getQuery()->getResult();
        $this->preloadCategories($events);

        return $events;
    }

    /**
     * Visible events overlapping a given calendar month.
     *
     * @return Event[]
     */
    public function findForMonth(int $year, int $month, EventFilter $filter, ?Region $region = null): array
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $start = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $tz);

        return $this->findInRange($start, $start->modify('first day of next month'), $filter, $region);
    }

    /**
     * Events chronologically before and after $current within the same filtered,
     * visible set — for the "davor/danach" sidebar on the detail page.
     *
     * @return array{before: Event[], after: Event[]}
     */
    public function findAround(EventFilter $filter, Event $current, int $limit = 8, ?Region $region = null): array
    {
        // Same time window and series collapse as the list — otherwise the
        // neighbours would point at past events or collapsed occurrences the
        // list never shows.
        $afterQb = $this->visibleQueryBuilder($filter, $region);
        $this->applyUpcomingWindow($afterQb, $filter);
        $this->applySeriesCollapse($afterQb, $filter);
        $after = $afterQb
            ->andWhere('(e.startsAt > :start OR (e.startsAt = :start AND e.id > :id))')
            ->andWhere('e.id != :id')
            ->setParameter('start', $current->getStartsAt())
            ->setParameter('id', $current->getId())
            ->orderBy('e.startsAt', 'ASC')->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();

        $beforeQb = $this->visibleQueryBuilder($filter, $region);
        $this->applyUpcomingWindow($beforeQb, $filter);
        $this->applySeriesCollapse($beforeQb, $filter);
        $before = $beforeQb
            ->andWhere('(e.startsAt < :start OR (e.startsAt = :start AND e.id < :id))')
            ->andWhere('e.id != :id')
            ->setParameter('start', $current->getStartsAt())
            ->setParameter('id', $current->getId())
            ->orderBy('e.startsAt', 'DESC')->addOrderBy('e.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();

        return ['before' => array_reverse($before), 'after' => $after];
    }

    /**
     * Visible, still-upcoming events for the subscribable .ics feed. Honours the
     * non-temporal filters (search/category/course/city) via the shared builder
     * but ignores the period/von/bis filter — a calendar subscription always
     * spans "from now into the future" (capped at one year + a hard row limit so
     * the feed stays bounded).
     *
     * @return Event[]
     */
    public function findForFeed(EventFilter $filter, int $limit = 2000, ?Region $region = null): array
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('now', $tz);

        $qb = $this->visibleQueryBuilder($filter, $region)
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->andWhere('e.startsAt < :until')
            ->setParameter('until', $now->modify('+1 year'))
            ->orderBy('e.startsAt', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit);
        self::setRelevanceFloor($qb, 'now', $now);
        $events = $qb->getQuery()->getResult();
        $this->preloadCategories($events);

        return $events;
    }

    /**
     * Every visible occurrence in the filter's time window (default: from now
     * on), chronologically — for the JSON API. Unlike {@see findUpcoming} a
     * recurring series is NOT collapsed to one representative: API consumers
     * build their own views and need each date.
     *
     * @return Event[]
     */
    public function findOccurrences(EventFilter $filter, int $limit, int $offset = 0, ?Region $region = null): array
    {
        $qb = $this->visibleQueryBuilder($filter, $region);
        $this->applyUpcomingWindow($qb, $filter);
        $events = $qb
            ->orderBy('e.startsAt', 'ASC')
            // Unique tiebreaker, so OFFSET pagination neither repeats nor drops events.
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
        $this->preloadCategories($events);

        return $events;
    }

    public function countOccurrences(EventFilter $filter, ?Region $region = null): int
    {
        $qb = $this->visibleQueryBuilder($filter, $region);
        $this->applyUpcomingWindow($qb, $filter);

        return (int) $qb->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * Batch-initialize the lazy category collections of already-loaded events in
     * a single query (instead of one query per event when a list/feed renders
     * them). Doctrine hydrates the fetch-joined collections onto the managed
     * entities.
     *
     * @param Event[] $events
     */
    public function preloadCategories(array $events): void
    {
        if ($events === []) {
            return;
        }

        $this->createQueryBuilder('e')
            ->select('e', 'c')
            ->leftJoin('e.categories', 'c')
            ->andWhere('e.id IN (:preloadIds)')
            ->setParameter('preloadIds', array_map(static fn (Event $e) => $e->getId(), $events))
            ->getQuery()
            ->getResult();
    }

    /**
     * Upcoming published events the categorizer hasn't looked at yet, ordered by
     * date (soonest first) — so a run works through the imminent events before
     * the far-future ones. The command decides per event whether it's a "fill"
     * (no real category) or an "opinion" (already categorized).
     *
     * @return Event[]
     */
    public function findUncheckedUpcoming(int $limit = 100000, int $shards = 1, int $shard = 0, ?Region $region = null): array
    {
        $qb = $this->visibleQueryBuilder(new EventFilter(), $region)
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->andWhere('e.id NOT IN (SELECT IDENTITY(aicd.event) FROM '.\App\Entity\AiCategoryDecision::class.' aicd)')
            ->orderBy('e.startsAt', 'ASC')
            ->setMaxResults($limit);
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());
        $this->applyShard($qb, $shards, $shard);

        return $qb->getQuery()->getResult();
    }

    /** Split work across parallel runs by event id (disjoint sets, no races). */
    private function applyShard(QueryBuilder $qb, int $shards, int $shard): void
    {
        if ($shards > 1) {
            $qb->andWhere('MOD(e.id, :shards) = :shard')
                ->setParameter('shards', $shards)
                ->setParameter('shard', $shard);
        }
    }

    /**
     * Upcoming published events that still need an AI teaser: have an original
     * description but no summary yet. Date-ordered (soonest first).
     *
     * @return Event[]
     */
    public function findWithoutSummary(int $limit = 100000, int $shards = 1, int $shard = 0, ?Region $region = null): array
    {
        $qb = $this->visibleQueryBuilder(new EventFilter(), $region)
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->andWhere('e.summary IS NULL')
            ->andWhere("e.description IS NOT NULL AND e.description != ''")
            // Never summarize foreign aggregator text (legal safeguard).
            ->andWhere('s.factsOnly = false')
            ->orderBy('e.startsAt', 'ASC')
            ->setMaxResults($limit);
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());
        $this->applyShard($qb, $shards, $shard);

        return $qb->getQuery()->getResult();
    }

    /**
     * Summarized events (own sources) for the admin review list: source text +
     * generated teaser, soonest first. Empty summaries (AI had nothing to add)
     * are skipped so the list shows actual teasers.
     *
     * @return Event[]
     */
    public function findSummarized(int $limit, int $offset, ?Region $region = null): array
    {
        return $this->visibleQueryBuilder(new EventFilter(), $region)
            ->andWhere("e.summary IS NOT NULL AND e.summary != ''")
            ->andWhere('s.factsOnly = false')
            ->orderBy('e.startsAt', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()->getResult();
    }

    public function countSummarized(?Region $region = null): int
    {
        return (int) $this->visibleQueryBuilder(new EventFilter(), $region)
            ->select('COUNT(e.id)')
            ->andWhere("e.summary IS NOT NULL AND e.summary != ''")
            ->andWhere('s.factsOnly = false')
            ->getQuery()->getSingleScalarResult();
    }

    /** Events that already have an AI teaser (for admin progress). */
    public function countWithSummary(?Region $region = null): int
    {
        $qb = $this->visibleQueryBuilder(new EventFilter(), $region)
            ->select('COUNT(e.id)')
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->andWhere('e.summary IS NOT NULL')
            ->andWhere('s.factsOnly = false');
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** Events eligible for a teaser (own source, upcoming, has description). */
    public function countSummaryEligible(?Region $region = null): int
    {
        $qb = $this->visibleQueryBuilder(new EventFilter(), $region)
            ->select('COUNT(e.id)')
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->andWhere("e.description IS NOT NULL AND e.description != ''")
            ->andWhere('s.factsOnly = false');
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** Upcoming published events the categorizer hasn't looked at yet (no decision). */
    public function countWithoutCategoryDecision(?Region $region = null): int
    {
        $qb = $this->visibleQueryBuilder(new EventFilter(), $region)
            ->select('COUNT(e.id)')
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->andWhere('e.id NOT IN (SELECT IDENTITY(aicd.event) FROM '.\App\Entity\AiCategoryDecision::class.' aicd)');
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Lightweight list (id, slug, lastmod) of upcoming published events for the
     * XML sitemap. Array hydration — no entities.
     *
     * @return list<array{id:int, slug:string, lastmod:\DateTimeImmutable}>
     */
    public function findForSitemap(int $limit = 20000, ?Region $region = null): array
    {
        $qb = $this->createQueryBuilder('e')
            ->select('e.id AS id, e.slug AS slug, e.lastSeenAt AS lastmod')
            ->join('e.source', 's')
            ->andWhere('e.status = :published')
            // Disabled sources are off the site — don't advertise their URLs.
            ->andWhere('s.enabled = true')
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->setParameter('published', EventStatus::Published)
            ->orderBy('e.startsAt', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit);
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());
        if ($region !== null) {
            $qb->andWhere('e.region = :region')->setParameter('region', $region);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * A single event under the exact visibility rules of the listings (so
     * disabling a source takes its detail page and proxied image offline
     * too), with venue and source fetch-joined like there — the detail page
     * and the image proxy otherwise lazy-load both.
     */
    public function findVisible(int $id, ?Region $region = null): ?Event
    {
        return $this->visibleQueryBuilder(new EventFilter(), $region)
            ->andWhere('e.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Distinct cities present on visible events, for the location filter.
     * "Kreis Gütersloh" is the kreis-wide bucket, not a town — it's excluded
     * here and represented by the "all" option (which the UI labels accordingly).
     *
     * Restricted to what the listing can actually show: a city whose events are
     * all in the past or come from a disabled source would otherwise sit in the
     * filter bar and answer every click with "0 Veranstaltungen".
     *
     * @return list<string>
     */
    public function findUsedCities(?Region $region = null): array
    {
        $qb = $this->createQueryBuilder('e')
            ->select('DISTINCT v.city AS city')
            ->join('e.venue', 'v')
            ->join('e.source', 's')
            ->andWhere('e.status = :published')
            ->andWhere('s.enabled = true')
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->setParameter('published', EventStatus::Published)
            ->orderBy('v.city', 'ASC');
        self::setRelevanceFloor($qb, 'now', $this->berlinNow());
        if ($region !== null) {
            $qb->andWhere('e.region = :region')
                ->andWhere('v.city != :defaultCity')
                ->setParameter('region', $region)
                ->setParameter('defaultCity', $region->getDefaultCity());
        }
        $rows = $qb->getQuery()->getScalarResult();

        return array_values(array_filter(array_column($rows, 'city')));
    }

    /**
     * Lookup an existing event for upsert: by (source, externalId) when the
     * source provides a stable id, otherwise by the cross-source dedup key.
     * With an externalId the dedup key is deliberately NOT used as fallback —
     * two real events of the same source (e.g. two screenings on one day)
     * could share a key and would overwrite each other on every import.
     */
    public function findForUpsert(int $sourceId, ?string $externalId, string $dedupKey): ?Event
    {
        if ($externalId !== null && $externalId !== '') {
            return $this->findOneBy(['source' => $sourceId, 'externalId' => $externalId]);
        }

        return $this->findOneBy(['source' => $sourceId, 'dedupKey' => $dedupKey]);
    }

    /**
     * Find a visible event from a *different* source with the same dedup key —
     * used to flag cross-source duplicates.
     */
    public function findCrossSourceDuplicate(string $dedupKey, int $excludeSourceId, ?Region $region = null): ?Event
    {
        $qb = $this->createQueryBuilder('e')
            ->join('e.source', 's')
            ->andWhere('e.dedupKey = :key')
            ->andWhere('e.source != :source')
            ->andWhere('e.status = :published')
            // A disabled source's events are off the site — they must not act
            // as canonical, or the new event would vanish behind an invisible
            // duplicate target.
            ->andWhere('s.enabled = true')
            ->setParameter('key', $dedupKey)
            ->setParameter('source', $excludeSourceId)
            ->setParameter('published', EventStatus::Published)
            ->setMaxResults(1);
        if ($region !== null) {
            $qb->andWhere('e.region = :region')->setParameter('region', $region);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Events belonging to a source, newest-relevant first, with venue, category
     * and the dedup target (+ its source) eager-loaded — for the admin source
     * detail page. Includes every status so duplicates/hidden are visible too.
     *
     * @return Event[]
     */
    public function findBySource(Source $source, int $limit = 300): array
    {
        // e.categories is to-many → not fetch-joined (a join + addSelect would
        // multiply rows under the limit); batch-loaded afterwards instead of
        // one lazy query per row while the page renders.
        $events = $this->createQueryBuilder('e')
            ->leftJoin('e.venue', 'v')->addSelect('v')
            ->leftJoin('e.duplicateOf', 'd')->addSelect('d')
            ->leftJoin('d.source', 'ds')->addSelect('ds')
            ->andWhere('e.source = :source')
            ->setParameter('source', $source)
            ->orderBy('e.startsAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
        $this->preloadCategories($events);

        return $events;
    }

    /**
     * Event counts for a source, keyed by {@see EventStatus} value, plus a
     * 'total' and an 'upcoming' (visible, not yet ended) bucket.
     *
     * @return array<string, int>
     */
    public function statusCountsForSource(Source $source): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('e.status AS status, COUNT(e.id) AS cnt')
            ->andWhere('e.source = :source')
            ->setParameter('source', $source)
            ->groupBy('e.status')
            ->getQuery()
            ->getResult();

        $counts = ['total' => 0];
        foreach ($rows as $row) {
            $value = $row['status'] instanceof EventStatus ? $row['status']->value : (string) $row['status'];
            $counts[$value] = (int) $row['cnt'];
            $counts['total'] += (int) $row['cnt'];
        }

        $upcomingQb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.source = :source')
            ->andWhere('e.status = :published')
            ->andWhere(self::stillRelevantDql('e', 'now'))
            ->setParameter('source', $source)
            ->setParameter('published', EventStatus::Published);
        self::setRelevanceFloor($upcomingQb, 'now', $this->berlinNow());
        $counts['upcoming'] = (int) $upcomingQb->getQuery()->getSingleScalarResult();

        return $counts;
    }

    /**
     * How many events from *other* sources were demoted as duplicates of an
     * event from this source — i.e. cases where this source "won" the dedup.
     */
    public function countWonDuplicates(Source $source): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->join('e.duplicateOf', 'd')
            ->andWhere('d.source = :source')
            ->andWhere('e.source != :source')
            ->setParameter('source', $source)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function visibleQueryBuilder(EventFilter $filter, ?Region $region = null): QueryBuilder
    {
        // Categories are a to-many relation, so they are NOT fetch-joined here
        // (that would multiply rows and break LIMIT/COUNT); they lazy-load for
        // display, and the category filter runs as a subquery on event ids.
        $qb = $this->createQueryBuilder('e')
            ->leftJoin('e.venue', 'v')->addSelect('v')
            ->leftJoin('e.source', 's')->addSelect('s')
            ->andWhere('e.status = :published')
            // Disabling a source takes its events off the site immediately,
            // without waiting for a prune/cleanup run.
            ->andWhere('s.enabled = true')
            ->setParameter('published', EventStatus::Published);

        if ($region !== null) {
            $qb->andWhere('e.region = :region')->setParameter('region', $region);
        }

        if ($filter->q !== null) {
            // Match title, description, venue name, venue city AND the source
            // name/origin — so "Bambi" finds every film from "Bambi & Löwenherz
            // Kino", "Filmwerk" the Filmwerk programme, etc.
            $qb->andWhere('LOWER(e.title) LIKE :q OR LOWER(e.description) LIKE :q OR LOWER(v.name) LIKE :q OR LOWER(v.city) LIKE :q OR LOWER(s.name) LIKE :q')
                ->setParameter('q', '%'.mb_strtolower($filter->q).'%');
        }

        if ($filter->titleWords !== []) {
            // The title is the same for a whole series, so the series
            // collapse needs no copy of this.
            $any = [];
            foreach ($filter->titleWords as $i => $word) {
                $any[] = 'LOWER(e.title) LIKE :titleWord'.$i;
                $qb->setParameter('titleWord'.$i, '%'.addcslashes(mb_strtolower($word), '%_\\').'%');
            }
            $qb->andWhere(implode(' OR ', $any));
        }

        if ($filter->categorySlugs !== []) {
            $sub = $this->createQueryBuilder('ec')
                ->select('ec.id')
                ->join('ec.categories', 'cc')
                ->where('cc.slug IN (:categorySlugs)');
            $qb->andWhere($qb->expr()->in('e.id', $sub->getDQL()))
                ->setParameter('categorySlugs', $filter->categorySlugs);
        }

        if ($filter->city !== null) {
            $qb->andWhere('v.city = :city')->setParameter('city', $filter->city);
        }

        if ($filter->course === 'only') {
            $qb->andWhere('e.isCourse = true');
        } elseif ($filter->course === 'hide') {
            $qb->andWhere('e.isCourse = false');
        }

        if ($filter->onlySaved) {
            if ($filter->savedIds === []) {
                $qb->andWhere('1 = 0'); // "meine Events" active but nothing saved
            } else {
                $qb->andWhere('e.id IN (:savedIds)')->setParameter('savedIds', $filter->savedIds);
            }
        }

        return $qb;
    }

    private function applyUpcomingWindow(QueryBuilder $qb, EventFilter $filter): void
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('now', $tz);

        // Lower bound on OVERLAP, not on start: an event counts as inside the
        // window if it hasn't ended before it begins. So a multi-day event that
        // starts before the window (e.g. a Thu–Sun market) still shows up under
        // "Wochenende". "Von" overrides the floor; "Meine Events" drops it so
        // saved past events still show up.
        $floor = $filter->from ?? (!$filter->onlySaved ? $now : null);
        if ($floor !== null) {
            $qb->andWhere(self::stillRelevantDql('e', 'floor'));
            self::setRelevanceFloor($qb, 'floor', $floor);
        }

        if ($filter->to !== null) {
            $qb->andWhere('e.startsAt < :to')->setParameter('to', $filter->to->modify('+1 day'));
        }
    }

    /**
     * DQL predicate "the event still counts at the :<param> floor". A timed
     * event with a real end time ends exactly then — strictly: an end at
     * 00:00 (an ICS DTEND at midnight) belongs to the evening before, and
     * with ">=" a "heute" floor of 00:00 would list yesterday's concert under
     * today. All-day events and events without an end time carry midnight
     * timestamps that mark a DAY, not a clock time — they count through the
     * end of their last day, otherwise today's fest vanishes from "heute" one
     * second after midnight. "Its day is not over yet" is expressed
     * midnight-free as timestamp >= startOfDay(floor); {@see setRelevanceFloor}
     * binds both parameters.
     */
    public static function stillRelevantDql(string $alias, string $param): string
    {
        return sprintf(
            '((%1$s.allDay = false AND %1$s.endsAt IS NOT NULL AND %1$s.endsAt > :%2$s)'
            .' OR ((%1$s.allDay = true OR %1$s.endsAt IS NULL) AND COALESCE(%1$s.endsAt, %1$s.startsAt) >= :%2$sDay))',
            $alias,
            $param,
        );
    }

    /** Bind the exact floor and its Berlin day floor for {@see stillRelevantDql}. */
    public static function setRelevanceFloor(QueryBuilder $qb, string $param, \DateTimeImmutable $floor): void
    {
        $qb->setParameter($param, $floor)
            ->setParameter($param.'Day', $floor->setTimezone(new \DateTimeZone('Europe/Berlin'))->setTime(0, 0));
    }
}
