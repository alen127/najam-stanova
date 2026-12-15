<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Archive\ResponseArchive;
use App\Command\FetchCommand;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Fetch\FetchMode;
use App\Fetch\ResponseParser;
use App\Fetch\RunOutcome;
use App\Repository\DetailClaimRepository;
use App\Source\Index\IndexAdapter;
use App\Source\RawResponse;
use App\Source\Source;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Fetch\JsonAdapter;
use App\Tests\Story\ZagrebStory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** @phpstan-import-type JsonAd from JsonAdapter */
final class FetchDetailsCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;
    private MockClock $clock;
    private SourcePlace $place;
    /** @var list<string> the URLs that the site was asked for */
    private array $requested = [];
    /** @var list<\Closure(): ResponseInterface> what the site answers next, one per request */
    private array $answers = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        new Filesystem()->remove($container->getParameter('app.archive.dir'));
        $this->connection = $container->get(Connection::class);
        $clock = self::mockTime('2026-12-13 12:00 UTC');
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        $container->set(IndexAdapter::class, new JsonAdapter(new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->requested[] = $url;

            return (array_shift($this->answers) ?? throw new \LogicException("No answer for $url."))();
        })));
        ZagrebStory::load();
        $this->place = ZagrebStory::index();
    }

    public function testANewListingGetsOneRequestAndItsDetailAndIsNeverAskedAgain(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->answers = [$this->detail('new')];

        self::assertStringContainsString('Run 3 of index Grad Zagreb: caught_up.', $this->details(['--limit' => 5]));

        self::assertSame(['https://example.invalid/new'], $this->requested, 'The listings of the run that set the watermark are held, also in the same second.');
        self::assertSame([['index', 'new', 3]], $this->connection->fetchAllNumeric('SELECT source, external_id, run_id FROM detail_claim'));
        self::assertSame([[3, 'new', 200, null]], $this->connection->fetchAllNumeric('SELECT run_id, detail_of, status, parse_error FROM fetch_response WHERE detail_of IS NOT NULL'));
        self::assertSame([['new', 'Opis stana new']], $this->connection->fetchAllNumeric('SELECT l.external_id, d.description FROM listing_detail d JOIN listing l ON l.id = d.listing_id'));
        self::assertSame(['detail', 0, null, 'caught_up', null], $this->connection->fetchNumeric('SELECT mode, from_page, to_page, outcome, newest_bumped_at FROM fetch_run WHERE id = 3'));

        $parse = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:responses:parse'));
        $parse->execute(['--all' => true]);
        $parse->assertCommandIsSuccessful();
        $this->details(['--limit' => 5]);

        self::assertCount(1, $this->requested, 'A parse of every response does not put the listing back in the queue.');
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM listing_detail'));
    }

    public function testNoListingIsNewBeforeTheFirstRunThatSetsAWatermark(): void
    {
        $this->listRun(RunOutcome::Blocked, [['id' => 'blocked', 'price' => 700]]);
        $this->clock->sleep(7200);

        self::assertStringContainsString('No detail request due for index Grad Zagreb.', $this->details());
        $this->listRun(RunOutcome::Baseline, [['id' => 'baseline', 'price' => 700]]);
        $this->details(['--limit' => 5]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'after', 'price' => 800]]);
        $this->answers = [$this->detail('after')];
        $this->details(['--limit' => 5]);

        self::assertSame(['https://example.invalid/after'], $this->requested);
        self::assertSame([['newest', 'blocked'], ['newest', 'baseline'], ['detail', 'caught_up'], ['newest', 'caught_up'], ['detail', 'caught_up']], $this->connection->fetchAllNumeric('SELECT mode, outcome FROM fetch_run ORDER BY id'));
    }

    public function testAListingThatExistedBeforeTheColumnIsNeverAsked(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'old', 'price' => 800]]);
        $this->connection->executeStatement('UPDATE listing SET first_response_id = NULL');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $parse = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:responses:parse'));
        $parse->execute(['--all' => true]);

        $this->details(['--limit' => 5]);

        self::assertSame([], $this->requested);
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM listing WHERE first_response_id IS NOT NULL'));
    }

    /** @return iterable<string, array{string}> */
    public static function timezones(): iterable
    {
        yield 'UTC' => ['UTC'];
        yield 'Europe/Zagreb' => ['Europe/Zagreb'];
    }

    #[DataProvider('timezones')]
    public function testABlockOfAnyPlaceOfTheSitePausesTheDetailsForAnHour(string $timezone): void
    {
        $clock = self::mockTime($this->clock->now()->setTimezone(new \DateTimeZone($timezone)));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        FetchRunFactory::new(['place' => SourcePlaceFactory::new(['source' => Source::Index])])
            ->afterInstantiate(fn (FetchRun $run) => $run->finish(RunOutcome::Blocked, $this->clock->now(), 1))
            ->create();
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->clock->sleep(3599);

        self::assertStringContainsString('No detail request due', $this->details(['--limit' => 5]));
        self::assertSame(0, $this->connection->fetchOne("SELECT COUNT(*) FROM fetch_run WHERE mode = 'detail'"), 'A run row would be a block of its own to the next run.');

        $this->clock->sleep(2);
        $this->answers = [$this->detail('new')];
        $this->details(['--limit' => 5]);

        self::assertSame(['https://example.invalid/new'], $this->requested);
    }

    public function testAListingInTheBoundaryResponseOfAnotherPlaceIsNeverAsked(): void
    {
        $other = SourcePlaceFactory::createOne(['source' => Source::Index]);
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::Baseline, [['id' => 'held-elsewhere', 'price' => 750]], $other);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new-elsewhere', 'price' => 760]], $other);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'held-elsewhere', 'price' => 750], ['id' => 'new-elsewhere', 'price' => 760]]);
        $this->answers = [$this->detail('new-elsewhere')];

        $this->details(['--limit' => 5]);

        self::assertSame(['https://example.invalid/new-elsewhere'], $this->requested);
    }

    public function testABlockOfAnotherSiteDoesNotPauseTheDetails(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        FetchRunFactory::new(['place' => ZagrebStory::njuskalo()])
            ->afterInstantiate(fn (FetchRun $run) => $run->finish(RunOutcome::Blocked, $this->clock->now(), 1))
            ->create();
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->answers = [$this->detail('new')];

        $this->details(['--limit' => 5]);

        self::assertSame(['https://example.invalid/new'], $this->requested);
    }

    /** @return iterable<string, array{list<\Closure(): ResponseInterface>, string, string, list<list<mixed>>}> */
    public static function failures(): iterable
    {
        $answer = static fn (int $status, string $body = ''): \Closure => static fn (): MockResponse => new MockResponse($body, ['http_code' => $status]);

        yield 'an answer that the parser does not know' => [[$answer(500, '<html>Greška</html>')], 'failed', 'response 4: UnexpectedValueException: HTTP 500 is not a known answer.', [[500, 'UnexpectedValueException: HTTP 500 is not a known answer.']]];
        yield 'a block' => [[$answer(403)], 'blocked', 'HTTP 403', [[403, 'App\Source\SourceBlockedException: HTTP 403']]];
        yield 'no response' => [[static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])], 'failed', 'Symfony\Component\HttpClient\Exception\TransportException: Connection refused', []];
        yield 'a second redirect' => [[$answer(202), $answer(202)], 'failed', 'UnexpectedValueException: The followed request redirected again.', []];
    }

    /**
     * @param list<\Closure(): ResponseInterface> $answers
     * @param list<list<mixed>>                   $archived the status and parse error of each detail response
     */
    #[DataProvider('failures')]
    public function testAFailureStopsTheRunAndTheListingIsNotAskedAgain(array $answers, string $outcome, string $error, array $archived): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'a', 'price' => 800]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'b', 'price' => 900]]);
        $this->answers = $answers;

        $tester = $this->tester();
        $tester->execute(['source' => 'index', 'city' => 'zagreb', '--limit' => 5]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([$outcome, $error], $this->connection->fetchNumeric("SELECT outcome, error FROM fetch_run WHERE mode = 'detail'"));
        self::assertSame($archived, $this->connection->fetchAllNumeric('SELECT status, parse_error FROM fetch_response WHERE detail_of IS NOT NULL'));
        self::assertSame(['b'], $this->connection->fetchFirstColumn('SELECT external_id FROM detail_claim'), 'The next listing of the queue is not claimed in that run.');
        self::assertNotContains('https://example.invalid/a', $this->requested);

        $this->clock->sleep(7200);
        $sent = \count($this->requested);
        $this->answers = [$this->detail('a')];
        $this->details(['--limit' => 5]);

        self::assertSame(['https://example.invalid/a'], \array_slice($this->requested, $sent), 'Only the listing without a claim is asked.');
    }

    public function testAResponseThatCannotBeStoredStopsTheRunAndKeepsTheClaim(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->connection->executeStatement("CREATE TRIGGER fail_insert BEFORE INSERT ON fetch_response BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
        $this->answers = [$this->detail('new')];

        $tester = $this->tester();
        $tester->execute(['source' => 'index', 'city' => 'zagreb']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('failed', $this->connection->fetchOne("SELECT outcome FROM fetch_run WHERE mode = 'detail'"));
        self::assertSame(['new'], $this->connection->fetchFirstColumn('SELECT external_id FROM detail_claim'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE detail_of IS NOT NULL'));

        $this->details();

        self::assertCount(1, $this->requested);
    }

    public function testARedirectIsOneMoreRequestOfTheSameClaimAndBothAnswersAreArchived(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->answers = [static fn (): MockResponse => new MockResponse('', ['http_code' => 202]), $this->detail('new')];

        $this->details();

        self::assertSame(['https://example.invalid/new', 'https://example.invalid/new?followed'], $this->requested);
        self::assertSame([[202, 'new', null], [200, 'new', null]], $this->connection->fetchAllNumeric('SELECT status, detail_of, parse_error FROM fetch_response WHERE detail_of IS NOT NULL ORDER BY id'));
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM listing_detail'));
    }

    public function testAGoneAnswerIsADetail(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->answers = [static fn (): MockResponse => new MockResponse('', ['http_code' => 404])];

        $this->details();

        self::assertSame([[1]], $this->connection->fetchAllNumeric('SELECT gone FROM listing_detail'));
    }

    public function testAListingClaimedByAnotherRunOfTheSiteIsNotAsked(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'a', 'price' => 800]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'b', 'price' => 900]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'c', 'price' => 1000]]);
        $claims = self::getContainer()->get(DetailClaimRepository::class);
        $other = FetchRunFactory::createOne(['place' => SourcePlaceFactory::new(['source' => Source::Index]), 'mode' => FetchMode::Detail, 'fromPage' => 0]);
        $claims->claim($other, Source::Index, 'a');
        $this->answers = [function () use ($claims, $other): MockResponse {
            $claims->claim($other, Source::Index, 'b');

            return $this->detail('c')();
        }];

        self::assertStringContainsString('caught_up', $this->details(['--limit' => 5]));

        self::assertSame(['https://example.invalid/c'], $this->requested, 'a was claimed before the run, and b while the run asked for c.');
    }

    public function testTheLimitTakesTheNewestFirstAndTheRestWaitsForTheNextRun(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'a', 'price' => 800]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'b', 'price' => 900]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'c', 'price' => 1000]]);
        $this->answers = [$this->detail('c'), $this->detail('b'), $this->detail('a')];

        $outcomes = [];
        foreach ([2, 2, 2] as $limit) {
            $sent = \count($this->requested);
            $this->details(['--limit' => $limit]);
            $outcomes[] = [\count($this->requested) - $sent, $this->connection->fetchOne('SELECT outcome FROM fetch_run ORDER BY id DESC LIMIT 1')];
        }

        self::assertSame([[2, 'capped'], [1, 'caught_up'], [0, 'caught_up']], $outcomes);
        self::assertSame(['https://example.invalid/c', 'https://example.invalid/b', 'https://example.invalid/a'], $this->requested);
        self::assertSame(3, $this->connection->fetchOne('SELECT COUNT(*) FROM detail_claim'));
    }

    public function testUnderTwoMinutesBeforeTheDeadlineNoListingIsClaimed(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);

        self::assertStringContainsString('capped', $this->details(['--until' => '+119 seconds']));

        self::assertSame([], $this->requested);
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM detail_claim'));

        $this->answers = [$this->detail('new')];
        $this->details(['--until' => '2026-12-13 12:02:00 UTC']);

        self::assertSame(['https://example.invalid/new'], $this->requested, 'The listing stays in the queue.');
    }

    public function testAnUntilInAnotherTimezoneThanTheClockIsTheSameInstant(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        self::mockTime($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Zagreb')));
        $this->answers = [$this->detail('new')];

        $this->details(['--until' => '2026-12-13T12:02:00+00:00']);

        self::assertSame(['https://example.invalid/new'], $this->requested);
    }

    public function testADeadlineInsideTheAdapterEndsTheRunCappedAndTheClaimStaysUnanswered(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $this->answers = [function (): MockResponse {
            $this->clock->sleep(100);

            return new MockResponse('', ['http_code' => 202]);
        }];

        $display = $this->details(['--until' => '+125 seconds']);

        self::assertStringContainsString('capped', $display);
        self::assertSame(['capped', '25 s left, a request needs 30.'], $this->connection->fetchNumeric("SELECT outcome, error FROM fetch_run WHERE mode = 'detail'"));
        self::assertCount(1, $this->requested);
        self::assertSame(['new'], $this->connection->fetchFirstColumn('SELECT external_id FROM detail_claim'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE detail_of IS NOT NULL'));

        $this->details();

        self::assertCount(1, $this->requested, 'At most once wins over a retry.');
    }

    public function testAnUntilThatIsNoDateIsRefused(): void
    {
        $tester = $this->tester();
        $tester->execute(['source' => 'index', 'city' => 'zagreb', '--until' => 'soon']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_run'));
    }

    public function testASiteWithoutADetailRequestWritesNoRun(): void
    {
        $tester = $this->tester();
        $tester->execute(['source' => 'oglasnik', 'city' => 'zagreb']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('No detail request due for oglasnik Grad Zagreb.', $tester->getDisplay());
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_run'));
    }

    public function testARunOfThePlaceIsRefusedWhileAnotherHoldsItsLock(): void
    {
        $this->listRun(RunOutcome::Baseline, [['id' => 'held', 'price' => 700]]);
        $this->listRun(RunOutcome::CaughtUp, [['id' => 'new', 'price' => 800]]);
        $lock = self::getContainer()->get(LockFactory::class)->createLock(FetchCommand::lockName($this->place));
        self::assertTrue($lock->acquire());

        try {
            $tester = $this->tester();
            $tester->execute(['source' => 'index', 'city' => 'zagreb']);
        } finally {
            $lock->release();
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Another run', $tester->getDisplay());
        self::assertSame([], $this->requested);
    }

    /** @param list<JsonAd> $ads */
    private function listRun(RunOutcome $outcome, array $ads, ?SourcePlace $place = null): void
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $em->persist($run = new FetchRun($place ?? $this->place, FetchMode::Newest, 1, $this->clock->now()));
        $em->flush();
        $response = $container->get(ResponseArchive::class)->store($run, new RawResponse('https://example.invalid/list', 200, [], JsonAdapter::body($ads)), $this->clock->now());
        $container->get(ResponseParser::class)->parse($response, $this->clock->now());
        $run->finish($outcome, $this->clock->now(), 1, $this->clock->now());
        $em->flush();
    }

    /** @return \Closure(): MockResponse */
    private function detail(string $id): \Closure
    {
        return static fn (): MockResponse => new MockResponse(JsonAdapter::body([], [['id' => $id, 'description' => "Opis stana $id"]]));
    }

    /** @param array<string, mixed> $options */
    private function details(array $options = []): string
    {
        $tester = $this->tester();
        $tester->execute(['source' => 'index', 'city' => 'zagreb'] + $options);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:fetch:details'));
    }
}
