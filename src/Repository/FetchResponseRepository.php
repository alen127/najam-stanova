<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FetchResponse;
use App\Import\ReparseScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FetchResponse> */
final class FetchResponseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FetchResponse::class);
    }

    /** @return list<FetchResponse> */
    public function findWithBodyFetchedBefore(\DateTimeImmutable $before): array
    {
        /** @var list<FetchResponse> $responses */
        $responses = $this->createQueryBuilder('r')
            ->where('r.fetchedAt < :before')
            ->andWhere('r.purgedAt IS NULL')
            ->setParameter('before', $before, Types::DATETIME_UTC_IMMUTABLE)
            ->getQuery()
            ->getResult();

        return $responses;
    }

    /** @return list<array{id: int, purgedAt: ?\DateTimeImmutable}> in the order of fetching */
    public function findToReparse(ReparseScope $scope): array
    {
        $query = $this->createQueryBuilder('r')
            ->select('r.id', 'r.purgedAt')
            ->orderBy('r.fetchedAt')
            ->addOrderBy('r.id');
        match ($scope) {
            ReparseScope::Pending => $query->where('r.parsedAt IS NULL'),
            ReparseScope::Failed => $query->where('r.parseError IS NOT NULL'),
            ReparseScope::All => null,
        };
        /** @var list<array{id: int, purgedAt: ?\DateTimeImmutable}> $responses */
        $responses = $query->getQuery()->getArrayResult();

        return $responses;
    }
}
