<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Archive\ResponseArchive;
use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Repository\FetchRunRepository;
use App\Source\ListingData;
use App\Source\ParserFailed;
use App\Source\Source;
use App\Source\SourceAdapter;
use App\Source\SourceBlocked;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/** Fetches pages of the list of one watched place. Every page is stored before it is parsed. */
final readonly class FetchList
{
    public function __construct(
        private Managers $managers,
        private ResponseArchive $archive,
        private ApplyResponse $apply,
        private FetchRunRepository $runs,
        private ClockInterface $clock,
        /** @var ServiceProviderInterface<SourceAdapter> by the value of their Source */
        #[AutowireLocator(SourceAdapter::class)]
        private ServiceProviderInterface $adapters,
        private RateLimiterFactoryInterface $sourcePageLimiter,
        private LoggerInterface $logger,
    ) {
    }

    /** After capped runs, a run may read this many times its page limit to reach the watermark. */
    private const int MOST_PAGES_PER_LIMIT = 2;

    /**
     * From page 1 down to the watermark, $pages at most, or more after capped runs. The watermark moves only when the run reached it or the
     * last page. The first run of a place has none to reach and sets it.
     */
    public function newest(SourcePlace $place, int $pages): FetchRun
    {
        $limit = $this->runs->pagesFor($place, $pages, self::MOST_PAGES_PER_LIMIT * $pages);

        return $this->run($place, FetchMode::Newest, 1, $limit, $this->runs->watermark($place));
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

        $adapter = $this->adapters->get($place->source->value);
        $limiter = $this->sourcePageLimiter->create($place->source->value);
        $outcome = FetchMode::Newest === $mode && null === $watermark ? RunOutcome::Baseline : RunOutcome::Capped;
        $newest = $to = $error = null;
        try {
            for ($page = $from; $page < $from + $pages; ++$page) {
                $limiter->reserve()->wait();
                $raw = $adapter->fetchPage($place, $page);
                if (null !== $raw->redirectedFrom) {
                    ($this->apply)($this->archive->store($runId, $raw->redirectedFrom, $this->clock->now()), $this->clock->now());
                }
                $responseId = $this->archive->store($runId, $raw, $this->clock->now());
                $to = $page;
                $parsed = ($this->apply)($responseId, $this->clock->now());
                if ($parsed instanceof ParserFailed) {
                    continue;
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
            [$outcome, $error] = [RunOutcome::Failed, $e::class.': '.$e->getMessage()];
            // The run keeps only the message. The trace of a network or database failure cannot be reproduced later.
            $this->logger->error('Run {run} of {source} {place} failed.', ['run' => $runId, 'source' => $place->source->value, 'place' => $place->name, 'exception' => $e]);
        }

        $finishedAt = $this->clock->now();

        return $this->managers->write(static function (EntityManagerInterface $em) use ($runId, $outcome, $finishedAt, $to, $newest, $error): FetchRun {
            $run = $em->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId.");
            $run->finish($outcome, $finishedAt, $to, $newest, $error);

            return $run;
        });
    }
}
