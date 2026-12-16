<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Archive\ResponseArchive;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Import\ParseFailure;
use App\Import\ResponseParser;
use App\Repository\DetailClaimRepository;
use App\Repository\FetchRunRepository;
use App\Repository\ListingRepository;
use App\Scraper\DetailAdapterInterface;
use App\Scraper\Exception\DeadlineReachedException;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\SourceAdapterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class DetailFetcher
{
    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $registry,
        private ResponseArchive $archive,
        private ResponseParser $parser,
        private FetchRunRepository $runs,
        private ListingRepository $listings,
        private DetailClaimRepository $claims,
        private ClockInterface $clock,
        /** @var ServiceProviderInterface<SourceAdapterInterface> by the value of their Source */
        #[AutowireLocator(SourceAdapterInterface::class)]
        private ServiceProviderInterface $adapters,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The longest one detail can take: two requests, each with up to 30 s of limiter wait and its 30 s timeout.
     * Njuškalo's cold token and the detail, or Index's 202 and the followed request.
     */
    private const int SECONDS_PER_DETAIL = 120;

    /**
     * Asks for the detail of the new listings of a watched place that have no claim, the newest first, $limit
     * requests at most, each ending before $until.
     *
     * @param int<1, max> $limit
     *
     * @return ?FetchRun null when no request can be due: the adapter of the site does not implement
     *                   DetailAdapterInterface, the site is paused after a blocked run, or no run of the
     *                   place has set a watermark yet. No run row is written then.
     */
    public function fetchForNewListings(SourcePlace $place, int $limit, \DateTimeImmutable $until): ?FetchRun
    {
        $adapter = $this->adapters->get($place->source->value);
        if (!$adapter instanceof DetailAdapterInterface) {
            return null;
        }
        $pausedUntil = $this->runs->pausedUntil($place->source);
        if (null !== $pausedUntil && $pausedUntil > $this->clock->now()) {
            $this->logger->info('No detail request for {source} {place}: the site is paused until {until} after a block.', ['source' => $place->source->value, 'place' => $place->name, 'until' => $pausedUntil->format(\DATE_ATOM)]);

            return null;
        }
        if (null === $this->runs->findWatermark($place)) {
            return null;
        }
        $this->em->persist($run = new FetchRun($place, FetchMode::Detail, 0, $this->clock->now()));
        $this->em->flush();

        $queue = $this->listings->findDetailQueue($place, $limit + 1);
        $outcome = \count($queue) > $limit ? RunOutcome::Capped : RunOutcome::CaughtUp;
        $error = null;
        try {
            foreach (\array_slice($queue, 0, $limit) as ['externalId' => $externalId, 'url' => $url]) {
                if ($this->clock->now()->modify(\sprintf('+%d seconds', self::SECONDS_PER_DETAIL)) > $until) {
                    $outcome = RunOutcome::Capped;
                    break;
                }
                if (!$this->claims->claim($run, $place->source, $externalId)) {
                    continue;
                }
                $raw = $adapter->fetchDetail($externalId, $url, $until);
                foreach (array_filter([$raw->redirectedFrom, $raw]) as $answer) {
                    $response = $this->archive->store($run, $answer, $this->clock->now(), $externalId);
                    $parsed = $this->parser->parse($response, $this->clock->now());
                    if ($parsed instanceof ParseFailure) {
                        [$outcome, $error] = [RunOutcome::Failed, \sprintf('response %d: %s', $response->id, $parsed->error)];
                        break 2;
                    }
                }
            }
        } catch (DeadlineReachedException $e) {
            [$outcome, $error] = [RunOutcome::Capped, $e->getMessage()];
        } catch (SourceBlockedException $e) {
            [$outcome, $error] = [RunOutcome::Blocked, $e->getMessage()];
        } catch (\Throwable $e) {
            [$outcome, $error] = [RunOutcome::Failed, $e::class.': '.$e->getMessage()];
            $this->logger->error('Run {run} of {source} {place} failed.', ['run' => $run->id, 'source' => $place->source->value, 'place' => $place->name, 'exception' => $e]);
            // As in ListFetcher: a failed flush closes the manager, and resetManager() resets it in place.
            $this->registry->resetManager();
            $run = $this->em->find(FetchRun::class, $run->id) ?? throw new \LogicException('The run is not saved.');
        }

        $run->finish($outcome, $this->clock->now(), null, error: $error);
        $this->em->flush();

        return $run;
    }
}
