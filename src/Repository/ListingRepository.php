<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Listing;
use App\Listing\ListingSort;
use App\Listing\SortDirection;
use App\Source\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Listing> */
final class ListingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly LocationRepository $locations)
    {
        parent::__construct($registry, Listing::class);
    }

    /**
     * One page of the listings in a city and its districts, and how many listings the city has.
     * A listing without the value it is sorted by comes after the others, in both directions.
     *
     * @param int<1, max> $page
     * @param int<1, max> $perPage
     *
     * @return array{list<Listing>, int}
     */
    public function findInCity(string $city, ListingSort $sort, SortDirection $direction, int $page, int $perPage): array
    {
        $inCity = $this->createQueryBuilder('l')
            ->join('l.place', 'p')
            ->where('p.location IN (:locations)')
            ->setParameter('locations', $this->locations->cityAndBelow($city));
        [$value, $missing] = $sort->dql();
        /** @var list<Listing> $listings */
        $listings = (clone $inCity)
            ->addSelect('p', "CASE WHEN $missing THEN 1 ELSE 0 END AS HIDDEN valueMissing", "$value AS HIDDEN sortValue")
            ->orderBy('valueMissing')
            ->addOrderBy('sortValue', $direction->value)
            ->addOrderBy('l.firstSeenAt', 'DESC')
            ->addOrderBy('l.bumpedAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
        $total = $inCity->select('COUNT(l.id)')->getQuery()->getSingleScalarResult();

        return [$listings, (int) $total];
    }

    /**
     * @param list<string> $externalIds
     *
     * @return array<string, Listing> the listings of the site that have these ids, by their id
     */
    public function findByExternalIds(Source $source, array $externalIds): array
    {
        /** @var array<string, Listing> $listings */
        $listings = $this->createQueryBuilder('l', 'l.externalId')
            ->where('l.source = :source')
            ->andWhere('l.externalId IN (:ids)')
            ->setParameter('source', $source)
            ->setParameter('ids', $externalIds)
            ->getQuery()
            ->getResult();

        return $listings;
    }
}
