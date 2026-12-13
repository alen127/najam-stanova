<?php

declare(strict_types=1);

namespace App\Source;

use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Fetches pages of the list of one watched place. Every page is stored before it is parsed. */
final readonly class FetchList
{
    /** @var array<string, SourceAdapter> by the value of their Source */
    private array $adapters;

    /** @param iterable<SourceAdapter> $adapters */
    public function __construct(
        private Managers $managers,
        private ResponseArchive $archive,
        private ApplyResponse $apply,
        private FetchHistory $history,
        private ClockInterface $clock,
        #[AutowireIterator(SourceAdapter::class)]
        iterable $adapters,
    ) {
        $bySource = [];
        foreach ($adapters as $adapter) {
            $bySource[$adapter->source()->value] = $adapter;
        }
        $this->adapters = $bySource;
    }

    /**
     * From page 1 down to the watermark, $pages at most. The watermark moves only when the run reached it or the
     * last page. The first run of a place has none to reach and sets it.
     */
    public function newest(SourcePlace $place, int $pages): FetchRun
    {
        return $this->run($place, FetchMode::Newest, 1, $pages, $this->history->watermark($place));
    }

    private function run(SourcePlace $place, FetchMode $mode, int $from, int $pages, ?\DateTimeImmutable $watermark): FetchRun
    {
        $placeId = $place->id ?? throw new \LogicException('The place is not saved.');
        $startedAt = $this->clock->now();
        $runId = $this->managers->write(static function (EntityManagerInterface $em) use ($placeId, $mode, $from, $startedAt): int {
            $em->persist($run = new FetchRun($em->find(SourcePlace::class, $placeId) ?? throw new \LogicException("No place $placeId."), $mode, $from, $startedAt));
            $em->flush();

            return $run->id ?? throw new \LogicException();
        });

        $adapter = $this->adapters[$place->source->value] ?? throw new \LogicException("No adapter for {$place->source->value}.");
        // With no watermark there is nothing to reach: the first run of a place sets it.
        $outcome = FetchMode::Newest === $mode && null === $watermark ? RunOutcome::Baseline : RunOutcome::Capped;
        $newest = $to = $error = null;
        try {
            for ($page = $from; $page < $from + $pages; ++$page) {
                $responseId = $this->archive->store($runId, $adapter->fetchPage($place, $page), $this->clock->now());
                $to = $page;
                $parsed = ($this->apply)($responseId, $this->clock->now());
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
                if (null !== $watermark && [] !== $bumped && min($bumped) < $watermark) {
                    $outcome = RunOutcome::CaughtUp;
                    break;
                }
            }
        } catch (SourceBlocked $e) {
            [$outcome, $error] = [RunOutcome::Blocked, $e->getMessage()];
        } catch (\Throwable $e) {
            // Whatever failed, Managers::write() has left an open manager, so the run can say what it was.
            [$outcome, $error] = [RunOutcome::Failed, $e::class.': '.$e->getMessage()];
        }

        $finishedAt = $this->clock->now();

        return $this->managers->write(static function (EntityManagerInterface $em) use ($runId, $outcome, $finishedAt, $to, $newest, $error): FetchRun {
            $run = $em->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId.");
            $run->finish($outcome, $finishedAt, $to, $newest, $error);

            return $run;
        });
    }
}
