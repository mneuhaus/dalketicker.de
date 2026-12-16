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

    /** @return list<SportProvider> */
    public function findForAdmin(?Region $region = null): array
    {
        return $this->findBy($region !== null ? ['region' => $region] : [], ['name' => 'ASC']);
    }
}
