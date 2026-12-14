<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Entity\SourcePlace;
use App\Repository\SourcePlaceRepository;
use App\Source\DetailAdapter;
use App\Source\SourceAdapter;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Contracts\Service\ServiceProviderInterface;

#[AsSchedule]
final readonly class FetchSchedule implements ScheduleProviderInterface
{
    /** Enough pages for the newest run to reach the watermark after a few hours of downtime. */
    private const int PAGES = 5;

    /** At 30 a place, Njuškalo's two places send at most 60 detail requests an hour: docs/plans/detail-design.md 3.3. */
    private const int DETAILS = 30;

    public function __construct(
        private SourcePlaceRepository $places,
        /** @var ServiceProviderInterface<SourceAdapter> by the value of their Source */
        #[AutowireLocator(SourceAdapter::class)]
        private ServiceProviderInterface $adapters,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(
            // Every hour, from 10 minutes before to 10 minutes after the full hour: the jitter adds 0 to 20 minutes.
            RecurringMessage::every('1 hour', new CallbackMessageProvider($this->batch(...), 'newest', 'app:fetch, then app:fetch:details, of every watched place'), from: '2026-01-01 00:50 UTC')->withJitter(1200),
            // 03:30 UTC: half past, between two fetches.
            RecurringMessage::every('1 day', new RunCommandMessage('app:archive:purge'), from: '2026-01-01 03:30 UTC'),
        );
    }

    /**
     * The list runs of every watched place, then the detail runs. The worker handles them one after another, so no
     * list run waits for a detail run, and each detail run ends a minute before the next batch.
     *
     * The watched places are read at every run, so a place seeded later is fetched without restarting the worker.
     *
     * @return list<RunCommandMessage>
     */
    private function batch(MessageContext $context): array
    {
        $next = $context->nextTriggerAt ?? throw new \LogicException('An hourly trigger always has a next run.');
        $this->logger->info('Fetch batch due at {triggeredAt}, started at {now}, the next one due at {nextTriggerAt}.', [
            'triggeredAt' => $context->triggeredAt->format(\DATE_ATOM),
            'now' => $this->clock->now()->format(\DATE_ATOM),
            'nextTriggerAt' => $next->format(\DATE_ATOM),
        ]);
        $places = $this->places->findBy(['watched' => true], ['id' => 'ASC']);
        // The minute is for parsing the last response and writing the outcome of the run.
        $until = $next->modify('-1 minute')->format(\DATE_ATOM);

        $lists = array_map(static fn (SourcePlace $place): RunCommandMessage => self::command('app:fetch', $place, [
            '--pages' => self::PAGES,
        ]), $places);
        $details = array_map(static fn (SourcePlace $place): RunCommandMessage => self::command('app:fetch:details', $place, [
            '--limit' => self::DETAILS,
            '--until' => $until,
        ]), array_filter($places, fn (SourcePlace $place): bool => $this->adapters->get($place->source->value) instanceof DetailAdapter));

        return [...$lists, ...$details];
    }

    /** @param array<string, int|string> $options */
    private static function command(string $name, SourcePlace $place, array $options): RunCommandMessage
    {
        return new RunCommandMessage($name.' '.new ArrayInput(['source' => $place->source->value, 'city' => $place->location->name, ...$options]));
    }
}
