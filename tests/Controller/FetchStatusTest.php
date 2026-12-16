<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\FetchMode;
use App\Fetch\RunOutcome;
use App\Scraper\Source;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Story\ZagrebStory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class FetchStatusTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime('2026-12-15 13:00 Europe/Zagreb');
        ZagrebStory::load();
        $this->runAt(Source::Njuskalo, '11:48', RunOutcome::Capped);
        $this->runAt(Source::Index, '11:50', RunOutcome::CaughtUp);
        $this->runAt(Source::Oglasnik, '11:45', RunOutcome::Exhausted);
    }

    public function testTheTimesAreForTheLastSuccessfulListsAcrossPlaces(): void
    {
        $this->runAt(Source::Index, '11:59', RunOutcome::CaughtUp, FetchMode::Detail);
        $this->runAt(Source::Njuskalo, '11:36', RunOutcome::Failed);
        $this->client->request('GET', '/');

        self::assertSelectorTextContains('.freshness', 'Njuškalo prije 12 min');
        self::assertSelectorTextContains('.freshness', 'Index oglasi prije 10 min');
        self::assertSelectorTextContains('.freshness', 'Oglasnik prije 15 min');
        self::assertSelectorNotExists('.fetch-warning');
    }

    public function testABlockDoesNotReplaceTheLastSuccess(): void
    {
        $this->runAt(Source::Index, '11:52', RunOutcome::Blocked);
        $this->client->request('GET', '/');

        self::assertSelectorTextContains('.freshness', 'Index oglasi prije 10 min');
        self::assertSelectorTextContains('.fetch-warning', 'Index oglasi');
        self::assertSelectorTextContains('.fetch-warning', 'Izvor je blokirao dohvat oglasa.');
        self::assertSelectorTextContains('.fetch-warning', 'Dohvat detalja pauziran je još 52 min.');
    }

    public function testOnlyOneListIsStaleEvenWithAFreshDetail(): void
    {
        self::mockTime('2026-12-15 14:47 Europe/Zagreb');
        $this->runAt(Source::Oglasnik, '12:46', RunOutcome::CaughtUp, FetchMode::Detail);
        $this->client->request('GET', '/');

        self::assertSelectorCount(1, '.fetch-warning');
        self::assertSelectorTextContains('.fetch-warning', 'Oglasnik');
        self::assertSelectorTextContains('.fetch-warning', 'Oglasi nisu ažurirani više od 2 sata.');
    }

    public function testAnUnfinishedRunAndADetailBlockAreIndependentOfTheLatestList(): void
    {
        $this->runAt(Source::Index, '09:59', null, FetchMode::Detail);
        $this->runAt(Source::Index, '11:40', RunOutcome::Blocked, FetchMode::Detail);
        $this->runAt(Source::Oglasnik, '11:56', RunOutcome::Failed);
        $this->client->request('GET', '/');

        self::assertSelectorCount(2, '.fetch-warning');
        self::assertSelectorTextContains('.fetch-warning.index', 'Dohvat nije završen već više od 2 sata.');
        self::assertSelectorTextContains('.fetch-warning.index', 'Dohvat detalja pauziran je još 40 min.');
        self::assertSelectorTextNotContains('.fetch-warning.index', 'blokirao');
        self::assertSelectorTextContains('.fetch-warning.oglasnik', 'Zadnji dohvat oglasa nije uspio.');
    }

    public function testARunThatNeverFinishedIsNoProblemAfterALaterRunOfItsPlace(): void
    {
        $place = SourcePlaceFactory::createOne(['source' => Source::Index]);
        $this->runAt($place, '09:30', null);
        $this->runAt($place, '10:30', RunOutcome::CaughtUp);
        $this->client->request('GET', '/');

        self::assertSelectorNotExists('.fetch-warning');
    }

    public function testOglasnikHasNoDetailPauseAndAnOldIndexBlockExpires(): void
    {
        $this->runAt(Source::Oglasnik, '11:56', RunOutcome::Blocked);
        $this->runAt(Source::Index, '10:59', RunOutcome::Blocked, FetchMode::Detail);
        $this->runAt(Source::Njuskalo, '11:55', RunOutcome::Baseline);
        $this->client->request('GET', '/');

        self::assertSelectorCount(1, '.fetch-warning');
        self::assertSelectorTextContains('.fetch-warning.oglasnik', 'Izvor je blokirao dohvat oglasa.');
        self::assertSelectorTextNotContains('.fetch-warning.oglasnik', 'pauziran');
        self::assertSelectorTextContains('.freshness', 'Njuškalo prije 5 min');
    }

    public function testARunThatGaveUpOnOlderListingsIsASuccessfulList(): void
    {
        $this->runAt(Source::Njuskalo, '11:58', RunOutcome::GaveUp);
        $this->client->request('GET', '/');

        self::assertSelectorTextContains('.freshness', 'Njuškalo prije 2 min');
    }

    private function runAt(Source|SourcePlace $place, string $time, ?RunOutcome $outcome, FetchMode $mode = FetchMode::Newest): void
    {
        $at = new \DateTimeImmutable("2026-12-15 $time UTC");
        $factory = FetchRunFactory::new([
            'place' => $place instanceof Source ? SourcePlaceFactory::new(['source' => $place]) : $place,
            'mode' => $mode,
            'startedAt' => $at,
        ]);
        if (null !== $outcome) {
            $factory = $factory->afterInstantiate(static fn (FetchRun $run) => $run->finish($outcome, $at, 1));
        }
        $factory->create();
    }
}
