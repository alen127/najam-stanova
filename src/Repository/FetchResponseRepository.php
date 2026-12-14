<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\ReparseScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $responses;
    }

    /** @return list<array{id: int, purgedAt: ?\DateTimeImmutable}> in the order of fetching */
    public function findToReparse(ReparseScope $which): array
    {
        $query = $this->createQueryBuilder('r')
            ->select('r.id', 'r.purgedAt')
            ->orderBy('r.fetchedAt')
            ->addOrderBy('r.id');
        match ($which) {
            ReparseScope::Pending => $query->where('r.parsedAt IS NULL'),
            ReparseScope::Failed => $query->where('r.parseError IS NOT NULL'),
            ReparseScope::All => null,
        };
        /** @var list<array{id: int, purgedAt: ?\DateTimeImmutable}> $responses */
        $responses = $query->getQuery()->getArrayResult();

        return $responses;
    }

    /**
     * The largest response id of the first run of the place that set a watermark. Null before that run. The
     * listings first seen after this response are new to the detail queue.
     */
    public function detailBoundary(SourcePlace $place): ?int
    {
        $boundary = $this->createQueryBuilder('f')
            ->select('MAX(f.id)')
            ->where(\sprintf('f.run = (SELECT MIN(w.id) FROM %s w WHERE w.place = :place AND w.newestBumpedAt IS NOT NULL)', FetchRun::class))
            ->setParameter('place', $place)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $boundary ? null : (int) $boundary;
    }
}
