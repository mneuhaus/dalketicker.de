<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Region;
use App\Entity\SportProvider;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SportProvider>
 */
class SportProviderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SportProvider::class);
    }

    public function findBySlug(string $slug, ?Region $region = null): ?SportProvider
    {
        return $this->findOneBy($region !== null ? ['slug' => $slug, 'region' => $region] : ['slug' => $slug]);
    }

    /** @return list<SportProvider> */
    public function findEnabled(?Region $region = null): array
    {
        return $this->findBy($region !== null ? ['enabled' => true, 'region' => $region] : ['enabled' => true], ['name' => 'ASC']);
    }

    /**
     * The providers that name sports of theirs, with or without times: those
     * an admin has let show, or all of them for a preview.
     *
     * @return list<SportProvider>
     */
    public function findWithListedSports(Region $region, bool $withHidden = false): array
    {
        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.region = :region')
            ->andWhere('p.enabled = true')
            ->andWhere('p.listedSports IS NOT NULL')
            ->setParameter('region', $region)
            ->orderBy('p.name', 'ASC');
        if (!$withHidden) {
            $qb->andWhere('p.listedSportsShown = true');
        }

        return array_values($qb->getQuery()->getResult());
    }

    /** @return list<SportProvider> */
    public function findForAdmin(?Region $region = null): array
    {
        return $this->findBy($region !== null ? ['region' => $region] : [], ['name' => 'ASC']);
    }
}
