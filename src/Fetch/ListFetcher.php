<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Archive\ResponseArchive;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Import\ParseFailure;
use App\Import\ResponseParser;
use App\Repository\FetchRunRepository;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\ListingData;
use App\Scraper\Source;
use App\Scraper\SourceAdapterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class ListFetcher
{
    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $registry,
        private ResponseArchive $archive,
        private ResponseParser $parser,
        private FetchRunRepository $runs,
        private ClockInterface $clock,
        /** @var ServiceProviderInterface<SourceAdapterInterface> by the value of their Source */
        #[AutowireLocator(SourceAdapterInterface::class)]
        private ServiceProviderInterface $adapters,
        #[Target('source_page')]
        private RateLimiterFactoryInterface $sourcePageLimiter,
        private LoggerInterface $logger,
    ) {
    }

    /** After capped runs, a run may read this many times its page limit to reach the watermark. */
    private const int MOST_PAGES_PER_LIMIT = 2;

    /**
     * @return ?FetchRun null when the site is paused after a blocked run of any of its places. No run row is written
     *                   then, because a row of a blocked run would extend the pause.
     */
    public function fetchNewest(SourcePlace $place, int $pages): ?FetchRun
    {
        $pausedUntil = $this->runs->pausedUntil($place->source);
        if (null !== $pausedUntil && $pausedUntil > $this->clock->now()) {
            $this->logger->info('No list request for {source} {place}: the site is paused until {until} after a block.', ['source' => $place->source->value, 'place' => $place->name, 'until' => $pausedUntil->format(\DATE_ATOM)]);

            return null;
        }
        $mostPages = self::MOST_PAGES_PER_LIMIT * $pages;
        $pageLimit = $this->runs->pageLimitFor($place, $pages, $mostPages);
        $watermark = $this->runs->findWatermark($place);
        $this->em->persist($run = new FetchRun($place, FetchMode::Newest, 1, $this->clock->now()));
        $this->em->flush();

        $adapter = $this->adapters->get($place->source->value);
        $limiter = $this->sourcePageLimiter->create($place->source->value);
        $outcome = null === $watermark ? RunOutcome::Baseline : RunOutcome::Capped;
        $newestBumpedAt = $lastPage = $error = null;
        $failedPage = false;
        try {
            for ($page = 1; $page <= $pageLimit; ++$page) {
                $limiter->reserve()->wait();
                $raw = $adapter->fetchPage($place, $page);
                if (null !== $raw->redirectedFrom) {
                    $this->parser->parse($this->archive->store($run, $raw->redirectedFrom, $this->clock->now()), $this->clock->now());
                }
                $response = $this->archive->store($run, $raw, $this->clock->now());
                $lastPage = $page;
                $parsed = $this->parser->parse($response, $this->clock->now());
                if ($parsed instanceof ParseFailure) {
                    $failedPage = true;
                    continue;
                }
                $bumped = array_map(
                    static fn (ListingData $listing): \DateTimeImmutable => $listing->bumpedAt,
                    array_filter($parsed->listings, static fn (ListingData $listing): bool => !$listing->promoted),
                );
                if ([] !== $bumped && (null === $newestBumpedAt || max($bumped) > $newestBumpedAt)) {
                    $newestBumpedAt = max($bumped);
                }
                if ($parsed->isLastPage) {
                    $outcome = RunOutcome::Exhausted;
                    break;
                }
                if (null !== $watermark && [] !== $bumped && min($bumped) < $watermark) {
                    $outcome = RunOutcome::CaughtUp;
                    break;
                }
            }
        } catch (SourceBlockedException $e) {
            [$outcome, $error] = [RunOutcome::Blocked, $e->getMessage()];
        } catch (\Throwable $e) {
            [$outcome, $error] = [RunOutcome::Failed, $e::class.': '.$e->getMessage()];
            // The run keeps only the message. The trace of a network or database failure cannot be reproduced later.
            $this->logger->error('Run {run} of {source} {place} failed.', ['run' => $run->id, 'source' => $place->source->value, 'place' => $place->name, 'exception' => $e]);
            // A failed flush closes the manager, or leaves in it the changes that it could not write when BEGIN failed.
            // resetManager() resets the lazy manager in place, so $this->em and the repositories get the new one.
            $this->registry->resetManager();
            $run = $this->em->find(FetchRun::class, $run->id) ?? throw new \LogicException('The run is not saved.');
        }
        // A page that the parser failed on may hold the watermark, so the run does not know that it is out of reach.
        if (RunOutcome::Capped === $outcome && $pageLimit === $mostPages && !$failedPage) {
            $outcome = RunOutcome::GaveUp;
        }

        $run->finish($outcome, $this->clock->now(), $lastPage, $newestBumpedAt, $error);
        $this->em->flush();

        return $run;
    }
}
