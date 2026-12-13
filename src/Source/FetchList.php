<?php

declare(strict_types=1);

namespace App\Source;

use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use Doctrine\ORM\EntityManagerInterface;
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
     *
     * @param callable(): \DateTimeImmutable $clock
     */
    public function newest(SourcePlace $place, int $pages, callable $clock): FetchRun
    {
        return $this->run($place, FetchMode::Newest, 1, $pages, $this->history->watermark($place), $clock);
    }

    /** @param callable(): \DateTimeImmutable $clock */
    private function run(SourcePlace $place, FetchMode $mode, int $from, int $pages, ?\DateTimeImmutable $watermark, callable $clock): FetchRun
    {
        $placeId = $place->id ?? throw new \LogicException('The place is not saved.');
        $runId = $this->managers->write(static function (EntityManagerInterface $em) use ($placeId, $mode, $from, $clock): int {
            $em->persist($run = new FetchRun($em->find(SourcePlace::class, $placeId) ?? throw new \LogicException("No place $placeId."), $mode, $from, $clock()));
            $em->flush();

            return $run->id ?? throw new \LogicException();
        });

        $adapter = $this->adapters[$place->source->value] ?? throw new \LogicException("No adapter for {$place->source->value}.");
        // With no watermark there is nothing to reach: the first run of a place sets it.
        $outcome = FetchMode::Newest === $mode && null === $watermark ? RunOutcome::Baseline : RunOutcome::Capped;
        $newest = $to = $error = null;
        try {
            for ($page = $from; $page < $from + $pages; ++$page) {
                $responseId = $this->archive->store($runId, $adapter->fetchPage($place, $page), $clock());
                $to = $page;
                $parsed = ($this->apply)($responseId, $clock());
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

        return $this->managers->write(static function (EntityManagerInterface $em) use ($runId, $outcome, $clock, $to, $newest, $error): FetchRun {
            $run = $em->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId.");
            $run->finish($outcome, $clock(), $to, $newest, $error);

            return $run;
        });
    }
}
