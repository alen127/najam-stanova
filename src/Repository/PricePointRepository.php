<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Listing;
use App\Entity\PricePoint;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PricePoint> */
final class PricePointRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PricePoint::class);
    }

    /** @return list<PricePoint> oldest first: the site's own earlier price (seenAt null) before every price we saw */
    public function findForListing(Listing $listing): array
    {
        /** @var list<PricePoint> $prices */
        $prices = $this->createQueryBuilder('pp')
            ->leftJoin('pp.response', 'r')
            ->where('pp.listing = :listing')
            ->setParameter('listing', $listing)
            ->orderBy('pp.seenAt')
            ->addOrderBy('r.id')
            ->getQuery()
            ->getResult();

        return $prices;
    }
}
