<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\FetchMode;
use App\Fetch\RunOutcome;
use App\Source\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FetchRun> */
final class FetchRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FetchRun::class);
    }

    public function findWatermark(SourcePlace $place): ?\DateTimeImmutable
    {
        $newest = $this->createQueryBuilder('r')
            ->select('MAX(r.newestBumpedAt)')
            ->where('r.place = :place')
            ->setParameter('place', $place)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $newest ? null : new \DateTimeImmutable((string) $newest, new \DateTimeZone('UTC'));
    }

    /**
     * Each capped run left the listings between the page limit and the watermark unread. More than one in a row
     * means that the limit is too low for what the site publishes between two runs.
     */
    private function countCappedInARow(SourcePlace $place): int
    {
        /** @var list<string> $outcomes */
        $outcomes = $this->createQueryBuilder('r')
            ->select('r.outcome')
            ->where('r.place = :place')
            ->andWhere('r.mode = :newest')
            ->andWhere('r.outcome IS NOT NULL')
            ->orderBy('r.id', 'DESC')
            ->setParameter('place', $place)
            ->setParameter('newest', FetchMode::Newest)
            ->setMaxResults(100)
            ->getQuery()
            ->getSingleColumnResult();
        $capped = 0;
        // getSingleColumnResult() does not hydrate enums: each outcome is its text.
        foreach ($outcomes as $outcome) {
            $outcome = RunOutcome::from($outcome);
            if (RunOutcome::Capped === $outcome) {
                ++$capped;
            } elseif ($outcome->movesWatermark()) {
                break;
            }
        }

        return $capped;
    }

    public function pageLimitFor(SourcePlace $place, int $base, int $most): int
    {
        return min($most, $base * (1 + $this->countCappedInARow($place)));
    }

    public function hasBlockedRunSince(Source $source, \DateTimeImmutable $since): bool
    {
        return [] !== $this->createQueryBuilder('r')
            ->select('r.id')
            ->join('r.place', 'p')
            ->where('p.source = :source')
            ->andWhere('r.outcome = :blocked')
            ->andWhere('r.finishedAt >= :since')
            ->setParameter('source', $source)
            ->setParameter('blocked', RunOutcome::Blocked)
            ->setParameter('since', $since, Types::DATETIME_UTC_IMMUTABLE)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();
    }
}
