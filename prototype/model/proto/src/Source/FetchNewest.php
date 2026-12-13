<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use Doctrine\ORM\EntityManagerInterface;

/** One run: fetches the pages of one watched place until it reaches what an earlier run has seen. */
final readonly class FetchNewest
{
    /** @param array<string, SourceAdapter> $adapters by the value of their Source */
    public function __construct(
        private EntityManagerInterface $em,
        private ResponseArchive $archive,
        private ApplyResponse $apply,
        private array $adapters,
    ) {
    }

    /** @param callable(): \DateTimeImmutable $clock */
    public function __invoke(SourcePlace $place, int $maxPages, callable $clock): FetchRun
    {
        // The newest listing of the last run whose paging came to its end. A run that died or was blocked
        // has none, so the next run pages past the point where that run stopped.
        $since = $this->em->createQuery('SELECT MAX(r.newestBumpedAt) FROM '.FetchRun::class.' r WHERE r.place = :place')
            ->setParameter('place', $place)
            ->getSingleScalarResult();
        $since = null === $since ? null : new \DateTimeImmutable((string) $since, new \DateTimeZone('UTC'));

        $run = new FetchRun($place, $clock());
        $this->em->persist($run);
        $this->em->flush();

        $adapter = $this->adapters[$place->source->value];
        $outcome = RunOutcome::Capped;
        $newest = null;
        try {
            for ($page = 1; $page <= $maxPages; ++$page) {
                $response = $this->archive->store($run, $adapter->fetchPage($place, $page), $clock());
                $parsed = ($this->apply)($response, $clock());
                if (null === $parsed) {
                    continue; // The parser is broken, so the place in the list is unknown. Keep archiving up to the limit.
                }
                $bumped = array_map(
                    static fn (ListingData $item): \DateTimeImmutable => $item->bumpedAt,
                    array_filter($parsed->items, static fn (ListingData $item): bool => !$item->promoted),
                );
                if ([] !== $bumped && (null === $newest || max($bumped) > $newest)) {
                    $newest = max($bumped);
                }
                if ($parsed->last) {
                    $outcome = RunOutcome::Exhausted;
                    break;
                }
                if (null !== $since && [] !== $bumped && min($bumped) < $since) {
                    $outcome = RunOutcome::CaughtUp;
                    break;
                }
            }
            $run->finish($outcome, $clock(), $newest);
        } catch (SourceBlocked $e) {
            $run->finish(RunOutcome::Blocked, $clock(), error: $e->getMessage());
        } catch (\Throwable $e) {
            $run->finish(RunOutcome::Failed, $clock(), error: $e::class.': '.$e->getMessage());
        }
        $this->em->flush();

        return $run;
    }
}
