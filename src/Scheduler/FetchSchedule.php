<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Entity\SourcePlace;
use App\Repository\SourcePlaceRepository;
use App\Scraper\DetailAdapterInterface;
use App\Scraper\SourceAdapterInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Production's worker is the only one that runs this schedule. In dev the class is no service, so the transport
 * "scheduler_default" does not exist and a worker started by mistake cannot double the requests to the sites.
 */
#[AsSchedule]
#[WhenNot(env: 'dev')]
final readonly class FetchSchedule implements ScheduleProviderInterface
{
    /** Enough pages for the newest run to reach the watermark after a few hours of downtime. */
    private const int PAGES_PER_RUN = 5;

    /** At 30 a place, Njuškalo's two places send at most 60 detail requests an hour: docs/plans/detail-design.md 3.3. */
    private const int DETAILS_PER_RUN = 30;

    public function __construct(
        private SourcePlaceRepository $places,
        /** @var ServiceProviderInterface<SourceAdapterInterface> by the value of their Source */
        #[AutowireLocator(SourceAdapterInterface::class)]
        private ServiceProviderInterface $adapters,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(
            // Every hour, from 10 minutes before to 10 minutes after the full hour: the jitter adds 0 to 20 minutes.
            RecurringMessage::every('1 hour', new CallbackMessageProvider($this->hourlyBatch(...), 'newest', 'app:fetch, then app:fetch:details, of every watched place'), from: '2026-01-01 00:50 UTC')->withJitter(1200),
            // Half past the hour, between two fetch batches.
            RecurringMessage::every('1 day', new RunCommandMessage('app:archive:purge'), from: '2026-01-01 03:30 UTC'),
        );
    }

    /**
     * The worker handles the runs one after another, so no list run waits for a detail run.
     *
     * The watched places are read at every run, so a place seeded later is fetched without restarting the worker.
     *
     * @return list<RunCommandMessage>
     */
    private function hourlyBatch(MessageContext $context): array
    {
        $next = $context->nextTriggerAt ?? throw new \LogicException('An hourly trigger always has a next run.');
        $this->logger->info('Fetch batch due at {triggeredAt}, started at {now}, the next one due at {nextTriggerAt}.', [
            'triggeredAt' => $context->triggeredAt->format(\DATE_ATOM),
            'now' => $this->clock->now()->format(\DATE_ATOM),
            'nextTriggerAt' => $next->format(\DATE_ATOM),
        ]);
        $places = $this->places->findBy(['watched' => true], ['id' => 'ASC']);
        $until = $next->modify('-1 minute')->format(\DATE_ATOM);

        $lists = array_map(static fn (SourcePlace $place): RunCommandMessage => self::runCommandMessage('app:fetch', $place, [
            '--pages' => self::PAGES_PER_RUN,
        ]), $places);
        $details = array_map(static fn (SourcePlace $place): RunCommandMessage => self::runCommandMessage('app:fetch:details', $place, [
            '--limit' => self::DETAILS_PER_RUN,
            '--until' => $until,
        ]), array_filter($places, fn (SourcePlace $place): bool => $this->adapters->get($place->source->value) instanceof DetailAdapterInterface));

        return [...$lists, ...$details];
    }

    /** @param array<string, int|string> $options */
    private static function runCommandMessage(string $name, SourcePlace $place, array $options): RunCommandMessage
    {
        return new RunCommandMessage($name.' '.new ArrayInput(['source' => $place->source->value, 'city' => $place->location->name, ...$options]));
    }
}
