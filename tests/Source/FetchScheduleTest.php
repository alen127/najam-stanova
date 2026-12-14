<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Entity\Location;
use App\Entity\SourcePlace;
use App\Source\Source;
use App\Tests\Doctrine\TestSchema;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Schedule;

/** The schedule that the worker runs, as the worker gets it from the container: stateful, with its config. */
final class FetchScheduleTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string FETCH_ZAGREB = 'app:fetch oglasnik Zagreb --pages=5';
    private const string FETCH_NJUSKALO_ZAGREB = 'app:fetch njuskalo Zagreb --pages=5';
    private const string FETCH_INDEX_ZAGREB = 'app:fetch index Zagreb --pages=5';

    private MockClock $clock;

    protected function setUp(): void
    {
        $clock = self::mockTime('2026-12-14 12:00 UTC');
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        $container = self::getContainer();
        $container->get('cache.scheduler')->clear();
        TestSchema::recreate($container->get(EntityManagerInterface::class));
        $seed = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:locations:seed'));
        $seed->execute([]);
        $seed->assertCommandIsSuccessful();
    }

    public function testEveryHourItFetchesEveryWatchedPlaceOnceAndPurgesTheArchiveOnceADay(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $zagreb = $em->getRepository(Location::class)->findOneBy(['name' => 'Zagreb']) ?? throw new \LogicException();
        $em->persist(new SourcePlace(Source::Njuskalo, null, 'Zagreb', null, $zagreb));
        $em->flush();

        $runs = $this->runFor(new MessageGenerator($this->schedule(), 'default', $this->clock), 24 * 60 + 10);

        $fetches = array_filter($runs, static fn (array $run): bool => 'app:archive:purge' !== $run[1]);
        self::assertCount(72, $fetches, 'Three watched places, 24 runs.');
        foreach (array_chunk($fetches, 3) as $hour => [[$at, $first], [$sameAt, $second], [$alsoAt, $third]]) {
            self::assertSame([self::FETCH_ZAGREB, self::FETCH_NJUSKALO_ZAGREB, self::FETCH_INDEX_ZAGREB], [$first, $second, $third]);
            self::assertEquals([$at, $at], [$sameAt, $alsoAt]);
            $fullHour = new \DateTimeImmutable('2026-12-14 13:00 UTC')->modify("+$hour hours");
            self::assertGreaterThanOrEqual($fullHour->modify('-10 minutes'), $at);
            self::assertLessThanOrEqual($fullHour->modify('+10 minutes'), $at);
        }
        self::assertEquals([[new \DateTimeImmutable('2026-12-15 03:30 UTC'), 'app:archive:purge']], array_values(array_diff_key($runs, $fetches)));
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
        self::assertSame([self::FETCH_ZAGREB, self::FETCH_NJUSKALO_ZAGREB, self::FETCH_INDEX_ZAGREB], array_column($this->runFor(new MessageGenerator($this->schedule(), 'default', $this->clock), 75), 1));

        // The worker stops at 13:15 and starts again at 18:20, with the state that the first one left. The kernel stays
        // up: its shutdown would clear the state, which the test kernel does between tests.
        $this->clock->modify('2026-12-14 18:20 UTC');
        $restarted = new MessageGenerator($this->schedule(), 'default', $this->clock);

        $missed = $this->runFor($restarted, 0);
        self::assertSame([self::FETCH_ZAGREB, self::FETCH_NJUSKALO_ZAGREB, self::FETCH_INDEX_ZAGREB], array_column($missed, 1), 'Five runs were missed, and the worker runs the last one.');
        self::assertGreaterThanOrEqual(new \DateTimeImmutable('2026-12-14 17:50 UTC'), $missed[0][0]);
        self::assertSame([self::FETCH_ZAGREB, self::FETCH_NJUSKALO_ZAGREB, self::FETCH_INDEX_ZAGREB], array_column($this->runFor($restarted, 60), 1), 'The next run is on time.');
    }

    private function schedule(): Schedule
    {
        return self::getContainer()->get('scheduler.provider.default');
    }

    /**
     * Asks for the due messages every minute, as the worker does more often.
     *
     * @return list<array{\DateTimeImmutable, string}> the time of each run and the command that its message runs
     */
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
