<?php

declare(strict_types=1);

namespace App\Tests\Listing;

use App\Doctrine\Managers;
use App\Entity\FetchRun;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ApplyResponse;
use App\Source\FetchMode;
use App\Source\ListingStore;
use App\Source\RawResponse;
use App\Source\ResponseArchive;
use App\Source\Source;
use App\Tests\Doctrine\ResettingRegistry;
use App\Tests\Doctrine\TestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

/** SQLite has one writer at a time. Another process that writes, such as a second fetch, holds the database. */
final class ConcurrentWriteTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ResponseArchive $archive;
    private Connection $other;
    private int $runId;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->archive = $container->get(ResponseArchive::class);
        new Filesystem()->remove($container->getParameter('app.archive.dir'));

        TestSchema::recreate($this->em);
        $zagreb = new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224');
        $place = new SourcePlace(Source::Njuskalo, '1153', 'Grad Zagreb', null, $zagreb, watched: true);
        $run = new FetchRun($place, FetchMode::Newest, 1, new \DateTimeImmutable('2026-12-13 17:59 UTC'));
        array_map($this->em->persist(...), [$zagreb, $place, $run]);
        $this->em->flush();
        $this->runId = $run->id ?? throw new \LogicException();

        // The other process: a connection of its own to the same file, which fails at once instead of waiting.
        $path = $this->em->getConnection()->getParams()['path'] ?? null;
        self::assertIsString($path, 'The test database is a file.');
        $this->other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $this->other->executeStatement('PRAGMA busy_timeout = 0');
    }

    protected function tearDown(): void
    {
        $this->other->close();
        parent::tearDown();
    }

    public function testASecondWriterIsHeldOffFromTheMomentAWriteBegins(): void
    {
        $managers = self::getContainer()->get(Managers::class);
        $write = fn (): int|string => $this->other->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')");

        $heldOff = $managers->write(static function () use ($write): bool {
            try {
                $write();

                return false;
            } catch (RetryableException) {
                return true;
            }
        });

        self::assertTrue($heldOff, 'The other writer gets an error that says "try again" before the first has written anything.');
        self::assertSame(1, $write(), 'After the commit the other writer writes.');
    }

    public function testAWriteThatFindsTheDatabaseBusyIsTriedAgainWithANewManager(): void
    {
        $response = $this->respond();
        $this->em->getConnection()->executeStatement('PRAGMA busy_timeout = 0');
        // The other process is in the middle of a write. It is done by the time the app opens a new manager.
        $this->other->beginTransaction();
        $this->other->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')");
        $registry = new ResettingRegistry(self::getContainer()->get('doctrine'), function (): void {
            $this->other->isTransactionActive() && $this->other->commit();
        });

        $this->apply($registry, $response);

        self::assertSame(1, $registry->resets);
        self::assertFalse($this->em->getConnection()->isTransactionActive(), 'No transaction is left open.');
        self::assertSame([1, 1], $this->em->getConnection()->fetchNumeric('SELECT (SELECT COUNT(*) FROM listing), (SELECT COUNT(parsed_at) FROM fetch_response)'));
    }

    public function testAWriteThatFailsForAnotherReasonIsNotTriedAgain(): void
    {
        $response = $this->respond();
        $this->em->getConnection()->executeStatement("CREATE TRIGGER fail_insert BEFORE INSERT ON listing BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
        $registry = new ResettingRegistry(self::getContainer()->get('doctrine'), static function (): void {});

        try {
            $this->apply($registry, $response);
            self::fail('The failure is thrown.');
        } catch (\Throwable $e) {
            self::assertStringContainsString('simulated write failure', $e->getMessage());
        }

        self::assertSame(1, $registry->resets, 'The manager is replaced once, and the write is not tried again.');
        self::assertTrue(new Managers($registry)->current()->isOpen(), 'The caller can still record what went wrong.');
        self::assertSame([0, null, null], $this->em->getConnection()->fetchNumeric('SELECT (SELECT COUNT(*) FROM listing), parsed_at, parse_error FROM fetch_response'), 'The response waits, unparsed.');
    }

    private function respond(): int
    {
        return $this->archive->store($this->runId, new RawResponse('https://example.invalid/', 200, [], JsonAdapter::body([['id' => 'A', 'price' => 900]])), new \DateTimeImmutable('2026-12-13 18:00 UTC'));
    }

    private function apply(ManagerRegistry $registry, int $response): void
    {
        new ApplyResponse(new Managers($registry), $this->archive, new ListingStore(), new ServiceLocator([Source::Njuskalo->value => static fn (): JsonAdapter => new JsonAdapter()]))($response, new \DateTimeImmutable('2026-12-13 18:00:01 UTC'));
    }
}
