<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Location> */
final class LocationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Location::class);
    }

    /** @return list<Location> the cities that a site is asked about every hour, by name */
    public function findWatchedCities(): array
    {
        /** @var list<Location> $cities */
        $cities = $this->createQueryBuilder('c')
            ->where('c.kind = :city')
            ->andWhere(\sprintf('EXISTS (SELECT p.id FROM %s p WHERE p.location = c AND p.watched = true)', SourcePlace::class))
            ->orderBy('c.name')
            ->setParameter('city', LocationKind::City)
            ->getQuery()
            ->getResult();

        return $cities;
    }

    /** @return list<int> the ids of the city's location and of every location below it */
    public function findIdsOfCityAndBelow(string $city): array
    {
        /** @var list<int> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(<<<'SQL'
            WITH RECURSIVE subtree(id) AS (
                SELECT id FROM location WHERE kind = ? AND name = ?
                UNION ALL
                SELECT location.id FROM location JOIN subtree ON location.parent_id = subtree.id
            )
            SELECT id FROM subtree
            SQL, [LocationKind::City->value, $city]);

        return $ids;
    }
}
