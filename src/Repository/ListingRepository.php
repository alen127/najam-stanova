<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DetailClaim;
use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Listing\EffectiveListingDql;
use App\Listing\ListingSort;
use App\Listing\ListingView;
use App\Listing\SortDirection;
use App\Scraper\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;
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
     * One page of the listings in a city and its districts.
     * A listing without the value it is sorted by comes after the others, in both directions.
     * A listing without the value of a filter that is set is left out.
     *
     * @param int<1, max> $page
     * @param int<1, max> $perPage
     *
     * @return WindowPage<Listing>
     */
    public function findInCity(string $city, ListingSort $sort, SortDirection $direction, int $page, int $perPage, ?int $maxPrice, ?int $minRooms, bool $privateOnly): WindowPage
    {
        [$value, $missing] = $sort->dql();
        $query = $this->createQueryBuilder('l')
            ->join('l.place', 'p')
            ->where('p.location IN (:locations)')
            ->setParameter('locations', $this->locations->findIdsOfCityAndBelow($city))
            ->addSelect('p', "CASE WHEN $missing THEN 1 ELSE 0 END AS HIDDEN valueMissing", "$value AS HIDDEN sortValue")
            ->orderBy('valueMissing')
            ->addOrderBy('sortValue', $direction->native())
            ->addOrderBy('l.firstSeenAt', \SortDirection::Descending)
            ->addOrderBy('l.bumpedAt', \SortDirection::Descending)
            ->addOrderBy('l.id', \SortDirection::Descending);
        if (null !== $maxPrice) {
            $query->andWhere('l.priceEur <= :maxPrice')->setParameter('maxPrice', $maxPrice);
        }
        if (null !== $minRooms) {
            $query->andWhere('l.rooms >= :minRooms')->setParameter('minRooms', $minRooms);
        }
        if ($privateOnly) {
            $query->andWhere('l.privateSeller = true');
        }

        return new OffsetPaginator(fetchJoinCollection: false, useOutputWalkers: false)->paginate($query, Window::fromPageNumberAndSize($page, $perPage));
    }

    /**
     * The listings last seen in a run of $watched that have no claim and whose first response came after the
     * boundary of the place that the response's run searched: the last response of the first run of that place
     * that set a watermark.
     *
     * @param int<1, max> $limit
     *
     * @return list<array{externalId: string, url: string}> the newest first
     */
    public function findDetailQueue(SourcePlace $watched, int $limit): array
    {
        /** @var list<array{externalId: string, url: string}> $queue */
        $queue = $this->createQueryBuilder('l')
            ->select('l.externalId', 'l.url')
            ->join('l.lastResponse', 'lr')
            ->join('lr.run', 'lrun')
            ->join(FetchResponse::class, 'fr', Join::ON, 'fr.id = l.firstResponseId')
            ->join('fr.run', 'frun')
            ->where('lrun.place = :watched')
            ->andWhere(\sprintf('l.firstResponseId > (SELECT MAX(b.id) FROM %s b WHERE b.run = (SELECT MIN(w.id) FROM %s w WHERE w.place = frun.place AND w.newestBumpedAt IS NOT NULL))', FetchResponse::class, FetchRun::class))
            ->andWhere(\sprintf('NOT EXISTS (SELECT c.id FROM %s c WHERE c.source = l.source AND c.externalId = l.externalId)', DetailClaim::class))
            ->orderBy('l.firstResponseId', \SortDirection::Descending)
            ->setParameter('watched', $watched)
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
            ->leftJoin(ListingDetail::class, 'd', Join::ON, 'd.listing = l')
            ->addSelect(
                'p',
                EffectiveListingDql::ROOMS.' AS rooms',
                EffectiveListingDql::FLOOR.' AS floor',
                EffectiveListingDql::FLOOR_TO.' AS floorTo',
                EffectiveListingDql::LAT.' AS lat',
                EffectiveListingDql::LON.' AS lon',
                EffectiveListingDql::LOCATION_PRECISION.' AS locationPrecision',
                EffectiveListingDql::PUBLISHED_AT.' AS publishedAt',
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
