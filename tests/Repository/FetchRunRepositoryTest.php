<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\FetchMode;
use App\Fetch\RunOutcome;
use App\Repository\FetchRunRepository;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FetchRunRepositoryTest extends KernelTestCase
{
    private FetchRunRepository $runs;
    private SourcePlace $place;

    protected function setUp(): void
    {
        $this->runs = self::getContainer()->get(FetchRunRepository::class);
        $this->place = SourcePlaceFactory::createOne();
    }

    public function testTheWatermarkIsTheNewestListingOfARunThatLeftNothingOut(): void
    {
        self::assertNull($this->runs->findWatermark($this->place));

        $this->finished(RunOutcome::Baseline, '19:30');
        $this->finished(RunOutcome::Capped, '21:00');

        self::assertEquals(new \DateTimeImmutable('2026-12-13 19:30 UTC'), $this->runs->findWatermark($this->place));
    }

    public function testTheWatermarkIsTheNewestOfTheRunsThatSetOne(): void
    {
        $this->finished(RunOutcome::Baseline, '19:30');
        $this->finished(RunOutcome::CaughtUp, '20:30');

        self::assertEquals(new \DateTimeImmutable('2026-12-13 20:30 UTC'), $this->runs->findWatermark($this->place));
    }

    public function testEveryCappedRunSinceTheWatermarkMovedAddsPagesToTheNext(): void
    {
        self::assertSame(2, $this->runs->pageLimitFor($this->place, 2, 10), 'No capped run: the base.');

        $this->finished(RunOutcome::Capped, '18:00');
        $this->finished(RunOutcome::CaughtUp, '19:00');
        $this->finished(RunOutcome::Capped, '20:00');
        $this->finished(RunOutcome::Blocked, '20:30');
        $this->finished(RunOutcome::Capped, '21:00');

        self::assertSame(6, $this->runs->pageLimitFor($this->place, 2, 10));
        self::assertSame(4, $this->runs->pageLimitFor($this->place, 2, 4), 'Never above the most.');
    }

    public function testADetailRunNeitherAddsPagesNorEndsAChainOfCappedListRuns(): void
    {
        $this->finished(RunOutcome::Capped, '18:00');
        $this->finished(RunOutcome::Capped, '19:00', FetchMode::Detail);
        $this->finished(RunOutcome::CaughtUp, '20:00', FetchMode::Detail);

        self::assertSame(4, $this->runs->pageLimitFor($this->place, 2, 10));
    }

    private function finished(RunOutcome $outcome, string $newest, FetchMode $mode = FetchMode::Newest): void
    {
        FetchRunFactory::new(['place' => $this->place, 'mode' => $mode])
            ->afterInstantiate(static fn (FetchRun $run) => $run->finish($outcome, new \DateTimeImmutable('2026-12-13 23:01 UTC'), 1, new \DateTimeImmutable("2026-12-13 $newest UTC")))
            ->create();
    }
}
