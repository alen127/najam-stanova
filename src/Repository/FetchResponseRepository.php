<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FetchResponse;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FetchResponse> */
final class FetchResponseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FetchResponse::class);
    }

    /** @return list<FetchResponse> the responses fetched before $before whose body is still in the archive */
    public function findWithBodyFetchedBefore(\DateTimeImmutable $before): array
    {
        /** @var list<FetchResponse> $responses */
        $responses = $this->createQueryBuilder('r')
            ->where('r.fetchedAt < :before')
            ->andWhere('r.purgedAt IS NULL')
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $responses;
    }
}
