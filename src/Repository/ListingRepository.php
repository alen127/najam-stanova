<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DetailClaim;
use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Listing\Effective;
use App\Listing\ListingSort;
use App\Listing\ListingView;
use App\Listing\SortDirection;
use App\Source\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Listing> */
final class ListingRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly LocationRepository $locations,
        private readonly ListingDetailRepository $details,
        private readonly PricePointRepository $prices,
    ) {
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
     * The listings last seen in a list run of $watched, first seen in a response after $boundary, that have no
     * claim. A listing is written only by list pages, and a list page belongs to a run of the place that was
     * searched, so the run's place finds the listings without walking the place tree.
     *
     * @param int<1, max> $limit
     *
     * @return list<array{externalId: string, url: string}> the newest first
     */
    public function findDetailQueue(SourcePlace $watched, int $boundary, int $limit): array
    {
        /** @var list<array{externalId: string, url: string}> $queue */
        $queue = $this->createQueryBuilder('l')
            ->select('l.externalId', 'l.url')
            ->join('l.lastResponse', 'lr')
            ->join('lr.run', 'lrun')
            ->where('lrun.place = :watched')
            ->andWhere('l.firstResponseId > :boundary')
            ->andWhere(\sprintf('NOT EXISTS (SELECT c.id FROM %s c WHERE c.source = l.source AND c.externalId = l.externalId)', DetailClaim::class))
            ->orderBy('l.firstResponseId', 'DESC')
            ->setParameter('watched', $watched)
            ->setParameter('boundary', $boundary)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return $queue;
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

    public function findView(Source $source, string $externalId): ?ListingView
    {
        /** @var ?array{0: Listing, rooms: ?float, floor: ?float, floorTo: ?float, lat: ?float, lon: ?float, locationPrecision: ?string, publishedAt: ?string} $row */
        $row = $this->createQueryBuilder('l')
            ->join('l.place', 'p')
            ->leftJoin(ListingDetail::class, 'd', 'WITH', 'd.listing = l')
            ->addSelect(
                'p',
                Effective::ROOMS.' AS rooms',
                Effective::FLOOR.' AS floor',
                Effective::FLOOR_TO.' AS floorTo',
                Effective::LAT.' AS lat',
                Effective::LON.' AS lon',
                Effective::LOCATION_PRECISION.' AS locationPrecision',
                Effective::PUBLISHED_AT.' AS publishedAt',
            )
            ->where('l.source = :source')
            ->andWhere('l.externalId = :externalId')
            ->setParameter('source', $source)
            ->setParameter('externalId', $externalId)
            ->getQuery()
            ->getOneOrNullResult();
        if (null === $row) {
            return null;
        }
        $listing = $row[0];

        return new ListingView(
            $listing,
            $this->details->findOneBy(['listing' => $listing]),
            $row['rooms'],
            $row['floor'],
            $row['floorTo'],
            $row['lat'],
            $row['lon'],
            null === $row['locationPrecision'] ? null : LocationPrecision::from($row['locationPrecision']),
            null === $row['publishedAt'] ? null : new \DateTimeImmutable($row['publishedAt'], new \DateTimeZone('UTC')),
            $this->prices->findForListing($listing),
        );
    }
}
