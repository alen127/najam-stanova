<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Repository\FetchRunRepository;
use App\Source\FetchMode;
use App\Source\RunOutcome;
use App\Tests\Doctrine\TestSchema;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FetchRunRepositoryTest extends KernelTestCase
{
    private FetchRunRepository $runs;
    private SourcePlace $place;

    protected function setUp(): void
    {
        $this->runs = self::getContainer()->get(FetchRunRepository::class);
        TestSchema::recreate(self::getContainer()->get(EntityManagerInterface::class));
        $this->place = SourcePlaceFactory::createOne();
    }

    public function testTheWatermarkIsTheNewestListingOfARunThatLeftNothingOut(): void
    {
        self::assertNull($this->runs->watermark($this->place));

        $this->finished(FetchMode::Newest, RunOutcome::Baseline, '19:30');
        $this->finished(FetchMode::Newest, RunOutcome::Capped, '21:00');
        $this->finished(FetchMode::Reconcile, RunOutcome::Exhausted, '22:00');

        self::assertEquals(new \DateTimeImmutable('2026-12-13 19:30 UTC'), $this->runs->watermark($this->place));
    }

    public function testTheWatermarkIsTheNewestOfTheRunsThatSetOne(): void
    {
        $this->finished(FetchMode::Newest, RunOutcome::Baseline, '19:30');
        $this->finished(FetchMode::Newest, RunOutcome::CaughtUp, '20:30');

        self::assertEquals(new \DateTimeImmutable('2026-12-13 20:30 UTC'), $this->runs->watermark($this->place));
    }

    public function testEveryCappedRunSinceTheWatermarkMovedAddsPagesToTheNext(): void
    {
        $this->finished(FetchMode::Newest, RunOutcome::Capped, '18:00');
        $this->finished(FetchMode::Newest, RunOutcome::CaughtUp, '19:00');
        $this->finished(FetchMode::Newest, RunOutcome::Capped, '20:00');
        $this->finished(FetchMode::Newest, RunOutcome::Blocked, '20:30');
        $this->finished(FetchMode::Newest, RunOutcome::Capped, '21:00');

        self::assertSame(2, $this->runs->cappedInARow($this->place));
        self::assertSame(3, $this->runs->pagesFor($this->place, 1, 10));
        self::assertSame(2, $this->runs->pagesFor($this->place, 1, 2), 'Never above the most.');
    }

    public function testAReconcileRunGoesOnFromTheLastPageOfTheOneBefore(): void
    {
        self::assertSame(1, $this->runs->reconcileFrom($this->place));

        $this->finished(FetchMode::Reconcile, RunOutcome::Capped, '22:10', toPage: 2);
        self::assertSame(2, $this->runs->reconcileFrom($this->place));

        $this->finished(FetchMode::Reconcile, RunOutcome::Exhausted, '22:20', toPage: 3);
        self::assertSame(1, $this->runs->reconcileFrom($this->place), 'After the last page it starts again at page 1.');
    }

    private function finished(FetchMode $mode, RunOutcome $outcome, string $newest, int $toPage = 1): void
    {
        FetchRunFactory::new(['place' => $this->place, 'mode' => $mode])
            ->afterInstantiate(static fn (FetchRun $run) => $run->finish($outcome, new \DateTimeImmutable('2026-12-13 23:01 UTC'), $toPage, new \DateTimeImmutable("2026-12-13 $newest UTC")))
            ->create();
    }
}
