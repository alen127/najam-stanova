<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\Managers;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Repository\LocationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ManagersTest extends KernelTestCase
{
    public function testAWriteThatFindsTheDatabaseBusyIsTriedAgainInATransactionOfItsOwn(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        TestSchema::recreate($em);
        $connection = $em->getConnection();
        $other = SecondConnection::holdingTheWriteLock($connection);
        $registry = new ResettingRegistry(self::getContainer()->get('doctrine'), static function () use ($other): void {
            $other->isTransactionActive() && $other->commit();
        });

        new Managers($registry)->write(static fn (EntityManagerInterface $em) => $em->persist(new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224')));

        self::assertSame(1, $registry->resets, 'The first BEGIN failed, the second went through.');
        self::assertFalse($connection->isTransactionActive(), 'The write committed: no transaction is left open.');
        $other->close();
        self::assertSame(['other', 'Grad Zagreb'], SecondConnection::open($connection)->fetchFirstColumn('SELECT name FROM location ORDER BY id'), 'Both writes are in the database for a new connection.');
    }

    public function testARepositoryReadsWithTheManagerOfTheWriteAfterTheWriteWasTriedAgain(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        TestSchema::recreate($em);
        $locations = self::getContainer()->get(LocationRepository::class);
        self::assertSame([], $locations->findAll(), 'The repository has its manager before the reset.');
        $other = SecondConnection::holdingTheWriteLock($em->getConnection());
        $registry = new ResettingRegistry(self::getContainer()->get('doctrine'), static function () use ($other): void {
            $other->isTransactionActive() && $other->commit();
        });

        $foundTheWrittenEntity = new Managers($registry)->write(static function (EntityManagerInterface $em) use ($locations): bool {
            $em->persist($zagreb = new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224'));
            $em->flush();

            return $zagreb === $locations->findOneBy(['ref' => 'osm:r226224']);
        });

        self::assertSame(1, $registry->resets, 'The write was tried again with a new manager.');
        self::assertTrue($foundTheWrittenEntity, 'Inside the write, the repository reads with the manager that write() gives.');
        self::assertSame(['other', 'Grad Zagreb'], array_map(static fn (Location $location): string => $location->name, $locations->findBy([], ['id' => 'ASC'])), 'After the write, the repository reads the database.');
    }
}
