<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\FetchMode;
use App\Fetch\RunOutcome;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The state of the fetch. All of it is read from fetch_run: no row is ever updated to hold state.
 *
 * @extends ServiceEntityRepository<FetchRun>
 */
final class FetchRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FetchRun::class);
    }

    /** The watermark of a place: where a run in the Newest mode may stop. Null before the first run that set one. */
    public function watermark(SourcePlace $place): ?\DateTimeImmutable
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
     * How many runs in the Newest mode have ended at the page limit since the watermark last moved. Each of them
     * left the listings between the limit and the watermark unread. More than one in a row means that the limit
     * is too low for what the site publishes between two runs.
     */
    public function cappedInARow(SourcePlace $place): int
    {
        /** @var list<string> $outcomes */
        $outcomes = $this->createQueryBuilder('r')
            ->select('r.outcome')
            ->where('r.place = :place')
            ->andWhere('r.mode = :mode')
            ->andWhere('r.outcome IS NOT NULL')
            ->orderBy('r.id', 'DESC')
            ->setParameter('place', $place)
            ->setParameter('mode', FetchMode::Newest)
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

    /** The page limit for the next run in the Newest mode: one more $base for every capped run, so that it gets there. */
    public function pagesFor(SourcePlace $place, int $base, int $most): int
    {
        return min($most, $base * (1 + $this->cappedInARow($place)));
    }

    /**
     * The page where the next reconcile run starts: the last page of the run before it, read once more, because
     * listings move down a page when new ones arrive and up when one is removed. Page 1 after the last page.
     */
    // @phpstan-ignore shipmonk.deadMethod (reconcile runs come next)
    public function reconcileFrom(SourcePlace $place): int
    {
        $last = $this->createQueryBuilder('r')
            ->where('r.place = :place')
            ->andWhere('r.mode = :mode')
            ->andWhere('r.toPage IS NOT NULL')
            ->orderBy('r.id', 'DESC')
            ->setParameter('place', $place)
            ->setParameter('mode', FetchMode::Reconcile)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $last instanceof FetchRun && RunOutcome::Exhausted !== $last->outcome ? $last->toPage ?? 1 : 1;
    }
}
