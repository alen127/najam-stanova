<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Archive\ResponseArchive;
use App\Entity\FetchRun;
use App\Fetch\ListingStore;
use App\Fetch\ResponseParser;
use App\Source\RawResponse;
use App\Source\Source;
use App\Tests\Factory\FetchRunFactory;
use App\Tests\Factory\SourcePlaceFactory;
use App\Tests\Fetch\JsonAdapter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

final class ParseResponsesCommandTest extends KernelTestCase
{
    private Connection $connection;
    private ResponseArchive $archive;
    private JsonAdapter $site;
    private FetchRun $run;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->archive = $container->get(ResponseArchive::class);
        new Filesystem()->remove($container->getParameter('app.archive.dir'));

        $this->run = FetchRunFactory::createOne(['place' => SourcePlaceFactory::new(['source' => Source::Njuskalo])]);
        $this->site = new JsonAdapter();
        $container->set(ResponseParser::class, new ResponseParser($container->get(EntityManagerInterface::class), $this->archive, $container->get(ListingStore::class), new ServiceLocator([Source::Njuskalo->value => fn (): JsonAdapter => $this->site])));
    }

    public function testAResponseThatTheParserFailedOnParsesAfterTheFix(): void
    {
        $this->respond('08:00', [['id' => 'A', 'price' => 900]]);
        $failing = $this->respond('09:00', [['id' => 'A', 'price' => 850], ['id' => 'B', 'price' => 500]]);
        $this->site->broken = new \UnexpectedValueException('Undefined array key "attributes"');

        $tester = $this->parse('--pending');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("$failing: UnexpectedValueException: Undefined array key \"attributes\"", $tester->getDisplay());
        self::assertStringContainsString('0 parsed, 2 failed, 0 skipped', $tester->getDisplay());

        $this->site->broken = null;
        $tester = $this->parse('--failed');

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 parsed, 0 failed, 0 skipped', $tester->getDisplay());
        self::assertSame([['A', 850, 900], ['B', 500, null]], $this->connection->fetchAllNumeric('SELECT external_id, price_eur, previous_price_eur FROM listing ORDER BY external_id'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE parsed_at IS NULL OR parse_error IS NOT NULL'));
    }

    public function testParsingEveryResponseTwiceChangesNoListingAndNoPrice(): void
    {
        $this->respond('08:00', [['id' => 'A', 'price' => 900], ['id' => 'B', 'price' => 500]]);
        $this->respond('09:00', [['id' => 'A', 'price' => 800, 'bumped' => '2026-12-13 08:55 UTC'], ['id' => 'B', 'price' => null]]);
        $this->respond('10:00', [['id' => 'A', 'price' => 850], ['id' => 'C', 'price' => 600, 'previous' => 650]]);
        $this->parse('--pending')->assertCommandIsSuccessful();
        $before = $this->dump();

        $this->parse('--all')->assertCommandIsSuccessful();
        $tester = $this->parse('--all');

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('3 parsed, 0 failed, 0 skipped', $tester->getDisplay());
        self::assertSame($before, $this->dump());
    }

    public function testAResponseWithoutItsBodyIsSkipped(): void
    {
        $this->respond('08:00', [['id' => 'A', 'price' => 900]], '2026-10-01');
        $this->respond('08:00', [['id' => 'B', 'price' => 500]]);
        $this->archive->purge(new \DateTimeImmutable('2026-12-13 18:00 UTC'));

        $tester = $this->parse('--all');

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 parsed, 0 failed, 1 skipped', $tester->getDisplay());
        self::assertSame(['B'], $this->connection->fetchFirstColumn('SELECT external_id FROM listing'));
    }

    public function testOneSelectionIsRequired(): void
    {
        self::assertSame(Command::INVALID, $this->parse()->getStatusCode());
        self::assertSame(Command::INVALID, $this->parse('--failed', '--all')->getStatusCode());
    }

    /** @param list<array{id: string, price: ?int, bumped?: string, previous?: int}> $ads */
    private function respond(string $time, array $ads, string $day = '2026-12-13'): int
    {
        return $this->archive->store($this->run, new RawResponse('https://example.invalid/', 200, [], JsonAdapter::body($ads)), new \DateTimeImmutable("$day $time UTC"))->id ?? throw new \LogicException();
    }

    private function parse(string ...$options): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException())->find('app:responses:parse'));
        $tester->execute(array_fill_keys($options, true));

        return $tester;
    }

    /** @return list<list<array<string, mixed>>> */
    private function dump(): array
    {
        return [
            $this->connection->fetchAllAssociative('SELECT * FROM listing ORDER BY id'),
            $this->connection->fetchAllAssociative('SELECT * FROM price_point ORDER BY id'),
        ];
    }
}
