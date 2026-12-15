<?php

declare(strict_types=1);

namespace App\Tests\Fetch;

use App\Source\Source;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Story\ZagrebStory;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Schedule;

final class FetchScheduleTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const array LISTS = ['app:fetch oglasnik Zagreb --pages=5', 'app:fetch njuskalo Zagreb --pages=5', 'app:fetch index Zagreb --pages=5'];

    private MockClock $clock;

    protected function setUp(): void
    {
        $clock = self::mockTime('2026-12-14 12:00 UTC');
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        self::getContainer()->get('cache.scheduler')->clear();
        ZagrebStory::load();
    }

    public function testEveryHourItFetchesTheListsOfEveryWatchedPlaceThenTheDetailsOfIndexAndNjuskalo(): void
    {
        SourcePlaceFactory::createOne(['source' => Source::Njuskalo, 'externalId' => null, 'name' => 'Zagreb', 'location' => ZagrebStory::city()]);

        $runs = $this->runFor(new MessageGenerator($this->schedule(), 'default', $this->clock), 25 * 60 + 10);

        $fetches = array_filter($runs, static fn (array $run): bool => 'app:archive:purge' !== $run[1]);
        self::assertCount(125, $fetches, 'Three watched places, two of them with details, 25 batches.');
        $batches = array_chunk(array_values($fetches), 5);
        foreach (\array_slice($batches, 0, 24) as $hour => $batch) {
            $at = $batch[0][0];
            self::assertEquals(array_fill(0, 5, $at), array_column($batch, 0));
            self::assertSame(self::batch($batches[$hour + 1][0][0]), array_column($batch, 1));
            $fullHour = new \DateTimeImmutable('2026-12-14 13:00 UTC')->modify("+$hour hours");
            self::assertGreaterThanOrEqual($fullHour->modify('-10 minutes'), $at);
            self::assertLessThanOrEqual($fullHour->modify('+10 minutes'), $at);
        }
        self::assertEquals([[new \DateTimeImmutable('2026-12-15 03:30 UTC'), 'app:archive:purge']], array_values(array_diff_key($runs, $fetches)));
    }

    public function testEachBatchLogsWhenItWasDueWhenItStartedAndWhenTheNextOneIsDue(): void
    {
        $generator = new MessageGenerator($this->schedule(), 'default', $this->clock);
        self::assertSame([], $this->runFor($generator, 30));
        $this->clock->modify('2026-12-14 13:30 UTC');
        $late = $this->runFor($generator, 0);
        $next = $this->runFor($generator, 60);
        $context = ['triggeredAt' => $late[0][0]->format(\DATE_ATOM), 'now' => '2026-12-14T13:30:00+00:00', 'nextTriggerAt' => $next[0][0]->format(\DATE_ATOM)];

        $log = self::getContainer()->get('monolog.handler.records'); // @phpstan-ignore symfonyContainer.serviceNotFound (only `when@test` in config/packages/monolog.yaml has this handler)
        \assert($log instanceof TestHandler);
        self::assertTrue($log->hasInfoThatPasses(static fn (LogRecord $record): bool => $context === $record->context));
    }

    public function testTheJitterSpreadsTheRunsOverTenMinutesBeforeAndAfterTheFullHour(): void
    {
        $fetch = $this->schedule()->getSchedule()->getRecurringMessages()[0];

        $runs = array_map(static fn (): \DateTimeImmutable => $fetch->getTrigger()->getNextRunDate(new \DateTimeImmutable('2026-12-14 12:00 UTC')) ?? throw new \LogicException(), range(1, 1000));

        self::assertGreaterThanOrEqual(new \DateTimeImmutable('2026-12-14 12:50 UTC'), min($runs));
        self::assertLessThan(new \DateTimeImmutable('2026-12-14 12:52 UTC'), min($runs));
        self::assertGreaterThan(new \DateTimeImmutable('2026-12-14 13:08 UTC'), max($runs));
        self::assertLessThanOrEqual(new \DateTimeImmutable('2026-12-14 13:10 UTC'), max($runs));
    }

    public function testAWorkerThatWasDownRunsTheLastMissedFetchOnceWhenItStartsAgain(): void
    {
        $generator = new MessageGenerator($this->schedule(), 'default', $this->clock);
        $first = $this->runFor($generator, 75);

        // The kernel stays up: its shutdown would clear the state, which the test kernel does between tests.
        $this->clock->modify('2026-12-14 18:20 UTC');
        $restarted = new MessageGenerator($this->schedule(), 'default', $this->clock);

        $missed = $this->runFor($restarted, 0);
        $next = $this->runFor($restarted, 60);
        self::assertSame(self::LISTS, \array_slice(array_column($first, 1), 0, 3));
        self::assertSame(self::batch($next[0][0]), array_column($missed, 1), 'Five batches were missed, and the worker runs the last one.');
        self::assertGreaterThanOrEqual(new \DateTimeImmutable('2026-12-14 17:50 UTC'), $missed[0][0]);
        self::assertGreaterThanOrEqual(new \DateTimeImmutable('2026-12-14 18:50 UTC'), $next[0][0], 'The next batch is on time.');
        self::assertCount(5, $next);
    }

    /** @return list<string> */
    private static function batch(\DateTimeImmutable $next): array
    {
        $until = $next->modify('-1 minute')->format(\DATE_ATOM);

        return [...self::LISTS, "app:fetch:details njuskalo Zagreb --limit=30 --until='$until'", "app:fetch:details index Zagreb --limit=30 --until='$until'"];
    }

    private function schedule(): Schedule
    {
        // @phpstan-ignore symfonyContainer.serviceNotFound, return.type (PHPStan reads the dev container, which has no schedule)
        return self::getContainer()->get('scheduler.provider.default');
    }

    /** @return list<array{\DateTimeImmutable, string}> the time of each run and the command that its message runs */
    private function runFor(MessageGenerator $generator, int $minutes): array
    {
        $runs = [];
        for ($minute = 0; $minute <= $minutes; ++$minute) {
            foreach ($generator->getMessages() as $context => $message) {
                self::assertInstanceOf(RunCommandMessage::class, $message);
                $runs[] = [$context->triggeredAt, $message->input];
            }
            if ($minute < $minutes) {
                $this->clock->sleep(60);
            }
        }

        return $runs;
    }
}
