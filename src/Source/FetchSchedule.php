<?php

declare(strict_types=1);

namespace App\Source;

use App\Doctrine\Managers;
use App\Entity\SourcePlace;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;

/**
 * What the worker runs: `messenger:consume scheduler_default`. config/packages/scheduler.yaml makes the schedule
 * stateful, so a worker that was down runs the last missed run when it starts again.
 */
#[AsSchedule]
final readonly class FetchSchedule implements ScheduleProviderInterface
{
    /** Enough pages for the newest run to reach the watermark after a few hours of downtime. */
    private const int PAGES = 5;

    public function __construct(private Managers $managers)
    {
    }

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(
            // Every hour, from 10 minutes before to 10 minutes after the full hour: the jitter adds 0 to 20 minutes.
            RecurringMessage::every('1 hour', new CallbackMessageProvider($this->newestOfEveryWatchedPlace(...), 'newest', 'app:fetch of every watched place'), from: '2026-01-01 00:50 UTC')->withJitter(1200),
            // 03:30 UTC: half past, between two fetches.
            RecurringMessage::every('1 day', new RunCommandMessage('app:archive:purge'), from: '2026-01-01 03:30 UTC'),
        );
    }

    /**
     * The watched places are read at every run, so a place seeded later is fetched without restarting the worker.
     *
     * @return list<RunCommandMessage>
     */
    private function newestOfEveryWatchedPlace(): array
    {
        $places = $this->managers->current()->getRepository(SourcePlace::class)->findBy(['watched' => true], ['id' => 'ASC']);

        return array_map(static fn (SourcePlace $place): RunCommandMessage => new RunCommandMessage('app:fetch '.new ArrayInput([
            'source' => $place->source->value,
            'city' => $place->location->name,
            '--pages' => self::PAGES,
        ])), $places);
    }
}
