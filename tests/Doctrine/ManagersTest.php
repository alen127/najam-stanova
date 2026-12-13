<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\Managers;
use App\Entity\Location;
use App\Entity\LocationKind;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ManagersTest extends KernelTestCase
{
    public function testAWriteThatFindsTheDatabaseBusyIsTriedAgainInATransactionOfItsOwn(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        TestSchema::recreate($em);
        $connection = $em->getConnection();
        $path = $connection->getParams()['path'] ?? null;
        self::assertIsString($path, 'The test database is a file.');
        // Another process is in the middle of a write, and the app's BEGIN fails at once instead of waiting.
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $other->beginTransaction();
        $other->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'other', 'manual:other')");
        $connection->executeStatement('PRAGMA busy_timeout = 0');
        $registry = new ResettingRegistry(self::getContainer()->get('doctrine'), static function () use ($other): void {
            $other->isTransactionActive() && $other->commit();
        });

        new Managers($registry)->write(static fn (EntityManagerInterface $em) => $em->persist(new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224')));

        self::assertSame(1, $registry->resets, 'The first BEGIN failed, the second went through.');
        self::assertFalse($connection->isTransactionActive(), 'The write committed: no transaction is left open.');
        $other->close();
        $reader = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        self::assertSame(['other', 'Grad Zagreb'], $reader->fetchFirstColumn('SELECT name FROM location ORDER BY id'), 'Both writes are in the database for a new connection.');
    }
}
