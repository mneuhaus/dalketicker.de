<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Region;
use App\Entity\SportOffer;
use App\Entity\SportProvider;
use App\Sport\SportCatalog;
use App\Sport\SportFilter;
use App\Sport\SportGoals;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SportOffer>
 */
class SportOfferRepository extends ServiceEntityRepository
{
    /**
     * A wrong training time is worse than none: an offer no check could
     * confirm for this long drops out of the listing until it is seen again.
     */
    public const STALE_AFTER_DAYS = 60;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SportOffer::class);
    }

    public static function staleBefore(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', self::STALE_AFTER_DAYS));
    }

    /**
     * What the listing shows, by weekday and time: the published offers, and
     * for an admin's preview also those that wait for a yes.
     *
     * @return list<SportOffer>
     */
    public function findListed(Region $region, SportFilter $filter, \DateTimeImmutable $now, bool $withPending = false): array
    {
        $qb = $this->listed($region, $now, $withPending)->addSelect('p');
        $this->applyFilter($qb, $filter);

        return array_values($qb
            ->orderBy('o.weekday', 'ASC')
            ->addOrderBy('o.startMinute', 'ASC')
            ->addOrderBy('o.title', 'ASC')
            ->getQuery()
            ->getResult());
    }

    public function countListed(Region $region, \DateTimeImmutable $now): int
    {
        return (int) $this->listed($region, $now)->select('COUNT(o.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * How many listed offers each sport has under the given filter, ignoring
     * the filter's own sport and group: the numbers next to the sport chips.
     *
     * @return array<string, int> sport slug => count
     */
    public function sportCounts(Region $region, SportFilter $filter, \DateTimeImmutable $now, bool $withPending = false): array
    {
        $qb = $this->listed($region, $now, $withPending)->select('o.sport AS sport, COUNT(o.id) AS n')->groupBy('o.sport');
        $this->applyFilter($qb, $filter, withSport: false);

        $counts = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(string) $row['sport']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * How many listed offers each town has of each sport under the given
     * filter, ignoring the filter's own town: what the map shows.
     *
     * @return array<string, array<string, int>> town => sport slug => count
     */
    public function townCounts(Region $region, SportFilter $filter, \DateTimeImmutable $now, bool $withPending = false): array
    {
        $qb = $this->listed($region, $now, $withPending)->select('o.city AS city, o.sport AS sport, COUNT(o.id) AS n')->groupBy('o.city, o.sport');
        $this->applyFilter($qb, $filter->withoutCity());

        $counts = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(string) $row['city']][(string) $row['sport']] = (int) $row['n'];
        }

        return $counts;
    }

    /** @return list<string> the towns that have listed offers */
    public function cities(Region $region, \DateTimeImmutable $now, bool $withPending = false): array
    {
        $rows = $this->listed($region, $now, $withPending)->select('DISTINCT o.city AS city')->orderBy('o.city', 'ASC')->getQuery()->getArrayResult();

        return array_values(array_filter(array_column($rows, 'city')));
    }

    /**
     * The goals at least one listed offer serves ({@see SportGoals}), in
     * display order: what the "Wofür" filter offers.
     *
     * @return list<string>
     */
    public function goals(Region $region, \DateTimeImmutable $now, bool $withPending = false): array
    {
        $rows = $this->listed($region, $now, $withPending)
            ->select('o.sport AS sport, o.title AS title, o.sportLabel AS label, o.note AS note')
            ->getQuery()
            ->getArrayResult();

        $goals = array_keys(SportGoals::labels());
        $served = [];
        foreach ($rows as $row) {
            foreach ($goals as $goal) {
                if (!isset($served[$goal]) && SportGoals::serves($goal, (string) $row['sport'], self::goalText($row))) {
                    $served[$goal] = true;
                }
            }
            if (\count($served) === \count($goals)) {
                break;
            }
        }

        return array_values(array_filter($goals, static fn (string $goal): bool => isset($served[$goal])));
    }

    /** @return list<array{slug: string, name: string, n: int}> the providers that have listed offers */
    public function providers(Region $region, \DateTimeImmutable $now, bool $withPending = false): array
    {
        $rows = $this->listed($region, $now, $withPending)
            ->select('p.slug AS slug, p.name AS name, COUNT(o.id) AS n')
            ->groupBy('p.slug, p.name')
            ->orderBy('p.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => ['slug' => (string) $row['slug'], 'name' => (string) $row['name'], 'n' => (int) $row['n']], $rows);
    }

    /** @return list<SportOffer> every offer of the provider, whatever its status */
    public function findForProvider(SportProvider $provider): array
    {
        return $this->findBy(['provider' => $provider], ['id' => 'ASC']);
    }

    public function countPublished(SportProvider $provider): int
    {
        return $this->count(['provider' => $provider, 'status' => SportOffer::STATUS_PUBLISHED]);
    }

    /**
     * Whether the last check missed a published offer once. The next check
     * then reads the page again even if it did not change, so a removal is
     * always seen twice before the offer is taken down.
     */
    public function hasUnconfirmedRemoval(SportProvider $provider): bool
    {
        return (int) $this->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->andWhere('o.provider = :provider')
            ->andWhere('o.status = :published')
            ->andWhere('o.missingRuns > 0')
            ->setParameter('provider', $provider)
            ->setParameter('published', SportOffer::STATUS_PUBLISHED)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /** @return list<SportOffer> what waits for an admin: new offers, proposed changes and removals */
    public function findNeedingReview(?Region $region = null): array
    {
        $qb = $this->createQueryBuilder('o')
            ->innerJoin('o.provider', 'p')
            ->addSelect('p')
            ->andWhere('o.status = :pending OR (o.status = :published AND o.proposed IS NOT NULL)')
            ->setParameter('pending', SportOffer::STATUS_PENDING)
            ->setParameter('published', SportOffer::STATUS_PUBLISHED)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('o.sport', 'ASC')
            ->addOrderBy('o.title', 'ASC')
            ->addOrderBy('o.weekday', 'ASC')
            ->addOrderBy('o.startMinute', 'ASC');
        if ($region !== null) {
            $qb->andWhere('p.region = :region')->setParameter('region', $region);
        }

        return array_values($qb->getQuery()->getResult());
    }

    public function countNeedingReview(): int
    {
        return (int) $this->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->andWhere('o.status = :pending OR (o.status = :published AND o.proposed IS NOT NULL)')
            ->setParameter('pending', SportOffer::STATUS_PENDING)
            ->setParameter('published', SportOffer::STATUS_PUBLISHED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The times more than one provider lists in the same town for the same
     * sport: a town's hall plan and the club itself, an overview and its
     * source. Most are the same group twice, and only one should be shown.
     *
     * @return array<string, true> "weekday|start minute|town|sport"
     */
    public function sharedSlots(): array
    {
        $rows = $this->createQueryBuilder('o')
            ->select('o.weekday AS weekday, o.startMinute AS start, o.city AS city, o.sport AS sport')
            ->andWhere('o.status IN (:listable)')
            ->setParameter('listable', [SportOffer::STATUS_PUBLISHED, SportOffer::STATUS_PENDING])
            ->groupBy('o.weekday, o.startMinute, o.city, o.sport')
            ->having('COUNT(DISTINCT o.provider) > 1')
            ->getQuery()
            ->getArrayResult();

        $shared = [];
        foreach ($rows as $row) {
            $shared[$row['weekday'].'|'.$row['start'].'|'.$row['city'].'|'.$row['sport']] = true;
        }

        return $shared;
    }

    /**
     * Counts per provider and status, for the admin overview.
     *
     * @return array<int, array<string, int>> provider id => status => count
     */
    public function statusCounts(): array
    {
        $rows = $this->createQueryBuilder('o')
            ->select('IDENTITY(o.provider) AS pid, o.status AS status, COUNT(o.id) AS n')
            ->groupBy('o.provider, o.status')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['pid']][(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    private function listed(Region $region, \DateTimeImmutable $now, bool $withPending = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('o')
            ->innerJoin('o.provider', 'p')
            ->andWhere('p.region = :region')
            ->andWhere('p.enabled = true')
            ->setParameter('region', $region)
            ->setParameter('published', SportOffer::STATUS_PUBLISHED)
            ->setParameter('staleBefore', self::staleBefore($now));

        $shown = 'o.status = :published AND o.lastConfirmedAt >= :staleBefore';
        if ($withPending) {
            return $qb->andWhere('('.$shown.') OR o.status = :pending')->setParameter('pending', SportOffer::STATUS_PENDING);
        }

        return $qb->andWhere($shown);
    }

    private function applyFilter(QueryBuilder $qb, SportFilter $filter, bool $withSport = true): void
    {
        if ($withSport && $filter->sport !== null) {
            $qb->andWhere('o.sport = :sport')->setParameter('sport', $filter->sport);
        } elseif ($withSport && $filter->group !== null) {
            $qb->andWhere('o.sport IN (:sports)')->setParameter('sports', SportCatalog::sportsIn($filter->group));
        }
        if ($filter->city !== null) {
            $qb->andWhere('o.city = :city')->setParameter('city', $filter->city);
        }
        if ($filter->weekday !== null) {
            $qb->andWhere('o.weekday = :weekday')->setParameter('weekday', $filter->weekday);
        }
        if ($filter->daypart !== null) {
            [, $from, $before] = SportFilter::DAYPARTS[$filter->daypart];
            $qb->andWhere('o.startMinute >= :from AND o.startMinute < :before')->setParameter('from', $from)->setParameter('before', $before);
        }
        if ($filter->audience !== null) {
            // The keys are whole words none of which contains another.
            $qb->andWhere('o.audiences LIKE :audience')->setParameter('audience', '%'.$filter->audience.'%');
        }
        if ($filter->gender !== null) {
            $qb->andWhere('o.gender = :gender')->setParameter('gender', $filter->gender);
        }
        if ($filter->provider !== null) {
            $qb->andWhere('p.slug = :provider')->setParameter('provider', $filter->provider);
        }
        if ($filter->goal !== null) {
            $ids = $this->idsServing($filter->goal);
            // An empty IN () is not valid SQL.
            $ids === [] ? $qb->andWhere('1 = 0') : $qb->andWhere('o.id IN (:goalIds)')->setParameter('goalIds', $ids);
        }
        if ($filter->q !== null) {
            $qb->andWhere('LOWER(o.title) LIKE :q OR LOWER(o.sportLabel) LIKE :q OR LOWER(o.location) LIKE :q OR LOWER(p.name) LIKE :q OR LOWER(o.note) LIKE :q')
                ->setParameter('q', '%'.addcslashes(mb_strtolower($filter->q), '%_\\').'%');
        }
    }

    /**
     * The offers that serve a goal. A goal is not a column: it is read from
     * sport, name and note each time, so the lists in {@see SportGoals} can
     * change without touching the data. Status, region and the rest are the
     * surrounding query's business.
     *
     * @return list<int>
     */
    private function idsServing(string $goal): array
    {
        $rows = $this->createQueryBuilder('g')
            ->select('g.id AS id, g.sport AS sport, g.title AS title, g.sportLabel AS label, g.note AS note')
            ->andWhere('g.status IN (:listable)')
            ->setParameter('listable', [SportOffer::STATUS_PUBLISHED, SportOffer::STATUS_PENDING])
            ->getQuery()
            ->getArrayResult();

        $ids = [];
        foreach ($rows as $row) {
            if (SportGoals::serves($goal, (string) $row['sport'], self::goalText($row))) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $row */
    private static function goalText(array $row): string
    {
        return implode(' ', array_filter([$row['title'] ?? null, $row['label'] ?? null, $row['note'] ?? null], 'is_string'));
    }
}
