<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\FetchCommand;
use App\Entity\FetchRun;
use App\Fetch\RunOutcome;
use App\Scraper\Source;
use App\Tests\Doctrine\SecondConnection;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Story\ZagrebStory;
use Doctrine\DBAL\Connection;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class FetchCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    /** The newest listing of the saved Zagreb page 1 that is not promoted. */
    private const string NEWEST_ON_PAGE_1 = '2026-12-13 12:19:26';
    /** The newest listing of page 2. The saved pages share two listings, and this one is the oldest of page 1. */
    private const string NEWEST_ON_PAGE_2 = '2026-12-12 02:08:42';

    private Connection $connection;
    /** @var list<string> */
    private array $requested = [];
    /** @var list<float> */
    private array $requestedAt = [];
    /** @var list<\Closure(): ResponseInterface> what the site answers next, one per request */
    private array $answers = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        new Filesystem()->remove($container->getParameter('app.archive.dir'));
        $this->connection = $container->get(Connection::class);
        $container->set('http_client', new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->requested[] = $url;
            $this->requestedAt[] = microtime(true); // @phpstan-ignore app.clock (the rate limiter waits by the system time, not by Symfony Clock)

            return (array_shift($this->answers) ?? throw new \LogicException("No answer for $url."))();
        }));
        ZagrebStory::load();
    }

    public function testTheFirstRunIsABaselineAndSetsTheWatermark(): void
    {
        $this->answers = [$this->page('zagreb.html')];

        $display = $this->fetch();

        self::assertStringContainsString('baseline, pages 1 to 1', $display);
        self::assertSame(['https://oglasnik.hr/stanovi-najam?f%5B4%5D%5B7442%5D=true&sort=newest'], $this->requested);
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_1]], $this->runs());
        self::assertSame(100, $this->rows('listing'));
        self::assertSame(1, $this->rows('fetch_response'));
    }

    public function testTheRunAndItsResponseHaveTheTimeOfTheClock(): void
    {
        self::mockTime('2026-12-13 15:00 UTC');
        $this->answers = [$this->page('zagreb.html')];

        $this->fetch();

        self::assertSame([['2026-12-13 15:00:00', '2026-12-13 15:00:00']], $this->connection->fetchAllNumeric('SELECT started_at, finished_at FROM fetch_run'));
        self::assertSame([['2026-12-13 15:00:00', '2026-12-13 15:00:00']], $this->connection->fetchAllNumeric('SELECT fetched_at, parsed_at FROM fetch_response'));
        self::assertSame(100, $this->connection->fetchOne("SELECT COUNT(*) FROM listing WHERE first_seen_at = '2026-12-13 15:00:00'"));
    }

    public function testASecondRunStopsAtTheWatermarkAndAddsNoListingTwice(): void
    {
        $this->answers = [$this->page('zagreb.html'), $this->page('zagreb.html')];
        $this->fetch();

        $display = $this->fetch(['--pages' => 3]);

        self::assertStringContainsString('caught_up, pages 1 to 1', $display);
        self::assertCount(2, $this->requested, 'The second run read page 1 only: its oldest listing is older than the watermark.');
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_1], ['caught_up', self::NEWEST_ON_PAGE_1]], $this->runs());
        self::assertSame(100, $this->rows('listing'));
    }

    public function testARunThatEndsAtThePageLimitLeavesTheWatermark(): void
    {
        $olderPage1 = $this->page('zagreb-page-2.html');
        $this->answers = [$olderPage1];
        $this->fetch();
        $this->answers = [$this->page('zagreb.html')];

        $display = $this->fetch(['--pages' => 1]);

        self::assertStringContainsString('capped, pages 1 to 1', $display);
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_2], ['capped', null]], $this->runs());

        $this->answers = [$this->page('zagreb.html'), $this->page('zagreb-page-2.html')];
        $display = $this->fetch(['--pages' => 2]);

        self::assertStringContainsString('caught_up, pages 1 to 2', $display);
        self::assertSame('https://oglasnik.hr/stanovi-najam?f%5B4%5D%5B7442%5D=true&sort=newest&page=2', $this->requested[3]);
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_2], ['capped', null], ['caught_up', self::NEWEST_ON_PAGE_1]], $this->runs());
    }

    public function testARunAfterACappedRunFetchesMorePagesToReachTheWatermark(): void
    {
        $this->answers = [$this->page('zagreb-page-2.html')];
        $this->fetch();
        $this->answers = [$this->page('zagreb.html')];
        $this->fetch(['--pages' => 1]);

        $this->answers = [$this->page('zagreb.html'), $this->page('zagreb-page-2.html')];
        $display = $this->fetch(['--pages' => 1]);

        self::assertStringContainsString('caught_up, pages 1 to 2', $display);
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_2], ['capped', null], ['caught_up', self::NEWEST_ON_PAGE_1]], $this->runs());
    }

    /**
     * Njuškalo Zagreb in production from 14 Dec 2026: more listings were newer than the watermark than the most pages
     * hold, and that number only grows, so every run ended capped at the most pages.
     */
    public function testARunCappedAtTheMostPagesMovesTheWatermarkSoThatTheNextRunReadsOnlyTheNewListings(): void
    {
        $this->finished(RunOutcome::Baseline, '2026-11-01 00:00');
        $this->finished(RunOutcome::Capped);
        $this->finished(RunOutcome::Capped);
        $this->answers = [$this->page('zagreb.html'), $this->page('zagreb-page-2.html'), $this->page('zagreb.html'), $this->page('zagreb-page-2.html')];

        $this->fetch(['--pages' => 1]);
        $this->fetch(['--pages' => 1]);

        self::assertSame([['gave_up', self::NEWEST_ON_PAGE_1], ['caught_up', self::NEWEST_ON_PAGE_1]], \array_slice($this->runs(), 3));
        self::assertCount(3, $this->requested, 'The run that gave up read the 2 pages that --pages 1 allows after capped runs, and the next run read page 1 only.');
    }

    public function testARunCappedAtTheMostPagesWithAPageThatTheParserFailedOnLeavesTheWatermark(): void
    {
        $this->finished(RunOutcome::Baseline, '2026-11-01 00:00');
        $this->finished(RunOutcome::Capped);
        $this->answers = [static fn (): MockResponse => new MockResponse('<html>A new layout</html>'), $this->page('zagreb-page-2.html')];

        $display = $this->fetch(['--pages' => 1]);

        self::assertStringContainsString('capped, pages 1 to 2', $display);
        self::assertSame(['capped', null], $this->runs()[2]);
    }

    public function testAPageThatTheParserFailsOnIsArchivedAndTheRunGoesOn(): void
    {
        $this->answers = [static fn (): MockResponse => new MockResponse('<html>A new layout</html>'), $this->page('zagreb-page-2.html')];

        $display = $this->fetch(['--pages' => 2]);

        self::assertStringContainsString('baseline, pages 1 to 2', $display);
        self::assertCount(2, $this->requested);
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_2]], $this->runs());
        self::assertSame([['UnexpectedValueException: No "ad" object in the page.'], [null]], $this->connection->fetchAllNumeric('SELECT parse_error FROM fetch_response ORDER BY id'));
        self::assertSame(100, $this->rows('listing'));
    }

    public function testThePagesOfOneSiteAreAPauseApart(): void
    {
        self::getContainer()->set('limiter.source_page', new RateLimiterFactory(['id' => 'source_page', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '1 second']], new InMemoryStorage()));
        $this->answers = [$this->page('zagreb.html'), $this->page('zagreb-page-2.html')];

        $this->fetch(['--pages' => 2]);

        self::assertCount(2, $this->requestedAt);
        self::assertGreaterThanOrEqual(0.95, $this->requestedAt[1] - $this->requestedAt[0]);
    }

    public function testABlockEndsTheRunAsBlocked(): void
    {
        $this->answers = [static fn (): MockResponse => new MockResponse('<html>Access denied</html>', ['http_code' => 403])];

        $result = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb']);

        $this->assertCommandFailed($result);
        self::assertStringContainsString('blocked', $result->getDisplay());
        self::assertSame([['blocked', null]], $this->runs());
        self::assertSame([[403, 'App\Scraper\Exception\SourceBlockedException: HTTP 403']], $this->connection->fetchAllNumeric('SELECT status, parse_error FROM fetch_response'), 'The block page is archived.');
        self::assertSame(0, $this->rows('listing'));
    }

    public function testABlockOfAnyPlaceOfTheSitePausesTheListRunsForAnHour(): void
    {
        $clock = self::mockTime('2026-12-13 15:00 UTC');
        \assert($clock instanceof MockClock);
        FetchRunFactory::new(['place' => SourcePlaceFactory::new(['source' => Source::Oglasnik])])
            ->afterInstantiate(static fn (FetchRun $run) => $run->finish(RunOutcome::Blocked, $clock->now(), 1))
            ->create();
        $clock->sleep(3599);

        self::assertStringContainsString('the site is paused', $this->fetch());
        self::assertSame([], $this->requested);
        self::assertSame([['blocked', null]], $this->runs(), 'No run row: a row would be a block of its own to the next run.');

        $clock->sleep(2);
        $this->answers = [$this->page('zagreb.html')];
        $this->fetch();

        self::assertCount(1, $this->requested);
    }

    /** @return iterable<string, array{string}> */
    public static function retryAfters(): iterable
    {
        yield 'seconds' => ['7200'];
        yield 'an HTTP date' => ['Sun, 13 Dec 2026 17:00:00 GMT'];
    }

    #[DataProvider('retryAfters')]
    public function testARetryAfterOfTheBlockLongerThanAnHourLengthensThePause(string $retryAfter): void
    {
        $clock = self::mockTime('2026-12-13 15:00 UTC');
        \assert($clock instanceof MockClock);
        $this->answers = [static fn (): MockResponse => new MockResponse('Too many requests', ['http_code' => 429, 'response_headers' => ['Retry-After' => $retryAfter]])];
        self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb']);
        self::assertSame([['blocked', null]], $this->runs());

        $clock->sleep(7199);
        $this->fetch();

        self::assertCount(1, $this->requested);

        $clock->sleep(2);
        $this->answers = [$this->page('zagreb.html')];
        $this->fetch();

        self::assertCount(2, $this->requested);
    }

    public function testAFailedRunIsLoggedWithItsException(): void
    {
        $this->answers = [static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])];

        $result = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb']);

        $this->assertCommandFailed($result);
        self::assertSame([['failed', null]], $this->runs());
        $log = self::getContainer()->get('monolog.handler.records');
        self::assertTrue($log->hasErrorThatPasses(static fn (LogRecord $record): bool => 'Run 1 of oglasnik Grad Zagreb failed.' === $record->message
            && $record->context['exception'] instanceof TransportExceptionInterface));
    }

    public function testAPageThatCannotBeSavedEndsTheRunAsFailedAndSavesNothingOfThePage(): void
    {
        $this->connection->executeStatement("CREATE TRIGGER fail_insert BEFORE INSERT ON listing BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
        $places = $this->rows('source_place');
        $this->answers = [$this->page('zagreb.html')];

        $result = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb']);

        $this->assertCommandFailed($result);
        self::assertSame([['failed', null]], $this->runs());
        $error = $this->connection->fetchOne('SELECT error FROM fetch_run');
        self::assertIsString($error);
        self::assertStringContainsString('simulated write failure', $error);
        self::assertSame([[null, null]], $this->connection->fetchAllNumeric('SELECT parsed_at, parse_error FROM fetch_response'), 'The page is archived and waits, unparsed.');
        self::assertSame(0, $this->rows('listing'));
        self::assertSame($places, $this->rows('source_place'), 'The places that the page named are not saved either.');
    }

    public function testAPageThatFindsTheDatabaseBusyEndsTheRunAsFailed(): void
    {
        $other = null;
        $this->answers = [function () use (&$other): MockResponse {
            $other = SecondConnection::lockedByAnotherProcess($this->connection, 500);
            $this->connection->executeStatement('PRAGMA busy_timeout = 0');

            return $this->page('zagreb.html')();
        }];

        $result = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb']);

        $this->assertCommandFailed($result);
        self::assertIsResource($other);
        self::assertSame(0, proc_close($other));
        self::assertSame([['failed', null]], $this->runs(), 'The run is recorded after the other process commits.');
        $error = $this->connection->fetchOne('SELECT error FROM fetch_run');
        self::assertIsString($error);
        self::assertStringContainsString('database is locked', $error);
        self::assertSame(0, $this->rows('fetch_response'));
    }

    public function testASecondRunOfThePlaceIsRefusedWhileTheFirstIsGoing(): void
    {
        $second = null;
        $this->answers = [function () use (&$second): MockResponse {
            $second = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb']);

            return $this->page('zagreb.html')();
        }];

        $this->fetch();

        self::assertNotNull($second);
        $this->assertCommandFailed($second);
        self::assertStringContainsString('Another run', $second->getDisplay());
        self::assertCount(1, $this->requested);
        self::assertSame([['baseline', self::NEWEST_ON_PAGE_1]], $this->runs());
    }

    public function testTheRunOfAnotherCheckoutDoesNotHoldThisOne(): void
    {
        $other = new LockFactory(new FlockStore(sys_get_temp_dir()))->createLock(FetchCommand::lockName(ZagrebStory::oglasnik()));
        self::assertTrue($other->acquire());
        $this->answers = [$this->page('zagreb.html')];

        try {
            $display = $this->fetch();
        } finally {
            $other->release();
        }

        self::assertStringContainsString('baseline, pages 1 to 1', $display);
    }

    public function testAnIndexRunFollowsTheRedirectArchivesBothResponsesAndReadsPastThePromotedPage(): void
    {
        self::mockTime('2026-12-14 02:00 UTC');
        $index = static fn (string $fixture, int $status = 200): \Closure => static fn (): MockResponse => new MockResponse((string) file_get_contents(__DIR__.'/../fixtures/index/'.$fixture), ['http_code' => $status]);
        $this->answers = [$index('zagreb-redirect.data', 202), $index('zagreb.data'), $index('zagreb-page-2.data')];

        $result = self::runCommand('app:fetch', ['source' => 'index', 'city' => 'zagreb', '--pages' => 2]);

        $this->assertCommandIsSuccessful($result);
        self::assertStringContainsString('baseline, pages 1 to 2', $result->getDisplay());
        self::assertSame(['/pretraga.data', '/grad-zagreb/pretraga.data', '/grad-zagreb/pretraga.data'], array_map(static fn (string $url): string => substr((string) parse_url($url, \PHP_URL_PATH), 32), $this->requested));
        self::assertSame(
            [[202, '2026-12-14 02:00:00', null], [200, '2026-12-14 02:00:00', null], [200, '2026-12-14 02:00:00', null]],
            $this->connection->fetchAllNumeric('SELECT status, parsed_at, parse_error FROM fetch_response ORDER BY id'),
            'The redirect is archived and parsed as a page without listings.',
        );
        self::assertSame([['baseline', '2026-12-13 20:49:50']], $this->runs(), 'The watermark is the newest listing that is not promoted, all on page 2.');
        self::assertSame(48, $this->rows('listing'));
        self::assertSame(48, $this->connection->fetchOne("SELECT COUNT(*) FROM listing l JOIN source_place s ON s.id = l.place_id JOIN source_place district ON district.id = s.parent_id WHERE l.source = 'index' AND district.parent_id IS NOT NULL"), 'Every listing is in a settlement below a district of Zagreb.');
    }

    public function testAnIndexRunWhoseFollowedRequestRedirectsAgainFails(): void
    {
        $redirect = static fn (): MockResponse => new MockResponse((string) file_get_contents(__DIR__.'/../fixtures/index/zagreb-redirect.data'), ['http_code' => 202]);
        $this->answers = array_fill(0, 10, $redirect);

        $result = self::runCommand('app:fetch', ['source' => 'index', 'city' => 'zagreb', '--pages' => 5]);

        $this->assertCommandFailed($result);
        self::assertCount(2, $this->requested);
        self::assertSame([['failed', 'UnexpectedValueException: Index redirected the followed request to /nekretnine/najam-stanova/grad-zagreb/pretraga.']], $this->connection->fetchAllNumeric('SELECT outcome, error FROM fetch_run'));
    }

    public function testAnUnknownCityIsRefused(): void
    {
        $result = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'Split']);

        $this->assertCommandFailed($result);
        self::assertSame([], $this->requested);
    }

    /** @return \Closure(): MockResponse */
    private function page(string $fixture): \Closure
    {
        return static fn (): MockResponse => new MockResponse((string) file_get_contents(__DIR__.'/../fixtures/oglasnik/'.$fixture));
    }

    /** @param array<string, mixed> $options */
    private function fetch(array $options = []): string
    {
        $result = self::runCommand('app:fetch', ['source' => 'oglasnik', 'city' => 'zagreb'] + $options);
        $this->assertCommandIsSuccessful($result);

        return $result->getDisplay();
    }

    private function finished(RunOutcome $outcome, ?string $newest = null): void
    {
        FetchRunFactory::new(['place' => ZagrebStory::oglasnik()])
            ->afterInstantiate(static fn (FetchRun $run) => $run->finish($outcome, new \DateTimeImmutable('2026-12-13 00:00 UTC'), 2, null === $newest ? null : new \DateTimeImmutable($newest, new \DateTimeZone('UTC'))))
            ->create();
    }

    /** @return list<list<mixed>> the outcome and the watermark of each run */
    private function runs(): array
    {
        return $this->connection->fetchAllNumeric('SELECT outcome, newest_bumped_at FROM fetch_run ORDER BY id');
    }

    private function rows(string $table): mixed
    {
        return $this->connection->fetchOne("SELECT COUNT(*) FROM $table");
    }
}
