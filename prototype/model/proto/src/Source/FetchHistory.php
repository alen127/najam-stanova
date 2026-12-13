<?php

declare(strict_types=1);

namespace App\Source;

use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;

/** The state of the fetch. All of it is read from fetch_run: no row is ever updated to hold state. */
final readonly class FetchHistory
{
    public function __construct(private Managers $managers)
    {
    }

    /** The watermark of a place: where a run in the Newest mode may stop. Null before the first run that set one. */
    public function watermark(SourcePlace $place): ?\DateTimeImmutable
    {
        $newest = $this->managers->current()
            ->createQuery('SELECT MAX(r.newestBumpedAt) FROM '.FetchRun::class.' r WHERE r.place = :place')
            ->setParameter('place', $place)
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
        $outcomes = $this->managers->current()
            ->createQuery('SELECT r.outcome FROM '.FetchRun::class.' r WHERE r.place = :place AND r.mode = :mode AND r.outcome IS NOT NULL ORDER BY r.id DESC')
            ->setParameter('place', $place)
            ->setParameter('mode', FetchMode::Newest)
            ->setMaxResults(100)
            ->getSingleColumnResult();
        $capped = 0;
        foreach ($outcomes as $outcome) {
            // Doctrine gives the column as the enum or as its text, by the kind of query.
            $outcome = $outcome instanceof RunOutcome ? $outcome : RunOutcome::from(\is_string($outcome) ? $outcome : '');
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
    public function reconcileFrom(SourcePlace $place): int
    {
        $last = $this->managers->current()
            ->createQuery('SELECT r FROM '.FetchRun::class.' r WHERE r.place = :place AND r.mode = :mode AND r.toPage IS NOT NULL ORDER BY r.id DESC')
            ->setParameter('place', $place)
            ->setParameter('mode', FetchMode::Reconcile)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return $last instanceof FetchRun && RunOutcome::Exhausted !== $last->outcome ? $last->toPage ?? 1 : 1;
    }
}
