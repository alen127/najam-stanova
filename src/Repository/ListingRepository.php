<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Listing;
use App\Entity\LocationKind;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ListingRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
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
        $locations = $this->subtree($city);
        [$value, $missing] = $sort->dql();
        /** @var list<Listing> $listings */
        $listings = $this->em->createQuery(<<<DQL
            SELECT l, p, CASE WHEN $missing THEN 1 ELSE 0 END AS HIDDEN valueMissing, $value AS HIDDEN sortValue
            FROM App\Entity\Listing l JOIN l.place p
            WHERE p.location IN (:locations)
            ORDER BY valueMissing, sortValue {$direction->value}, l.firstSeenAt DESC, l.bumpedAt DESC, l.id DESC
            DQL)
            ->setParameter('locations', $locations)
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getResult();
        $total = $this->em->createQuery('SELECT COUNT(l.id) FROM App\Entity\Listing l JOIN l.place p WHERE p.location IN (:locations)')
            ->setParameter('locations', $locations)
            ->getSingleScalarResult();

        return [$listings, (int) $total];
    }

    /** @return list<int> the ids of the city's location and of every location below it */
    private function subtree(string $city): array
    {
        /** @var list<int> $ids */
        $ids = $this->em->getConnection()->fetchFirstColumn(<<<'SQL'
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
