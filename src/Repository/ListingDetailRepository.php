<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Listing;
use App\Entity\ListingDetail;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ListingDetail> */
final class ListingDetailRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ListingDetail::class);
    }

    /**
     * @param list<Listing> $listings
     *
     * @return array<string, ListingDetail> the details of these listings, by the external id of their listing
     */
    public function findByListings(array $listings): array
    {
        /** @var list<ListingDetail> $details */
        $details = $this->createQueryBuilder('d')
            ->where('d.listing IN (:listings)')
            ->setParameter('listings', $listings)
            ->getQuery()
            ->getResult();

        $byListing = [];
        foreach ($details as $detail) {
            $byListing[$detail->listing->externalId] = $detail;
        }

        return $byListing;
    }
}
