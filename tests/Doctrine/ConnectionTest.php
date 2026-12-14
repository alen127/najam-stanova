<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** SQLite has one writer at a time. Another process that writes, such as a second fetch, holds the database. */
final class ConnectionTest extends KernelTestCase
{
    public function testAfterABeginThatFoundTheDatabaseBusyTheNextTransactionTakesTheWriteLock(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $other = SecondConnection::holdingTheWriteLockWhileThisOneStopsWaiting($connection);
        try {
            $connection->beginTransaction();
            self::fail('BEGIN went through while another connection held the database.');
        } catch (RetryableException) {
        }
        $other->commit();

        $connection->beginTransaction();
        try {
            self::assertSame(1, $connection->getTransactionNestingLevel(), 'A transaction, not a savepoint in the one that failed to begin.');
            self::assertSame(15000, $connection->fetchOne('PRAGMA busy_timeout'), 'The connection was opened again with its settings.');
            $this->expectException(RetryableException::class);
            $other->executeStatement('BEGIN IMMEDIATE');
        } finally {
            $connection->rollBack();
        }
    }

    public function testAWriterWaitsForTheDatabaseThatAnotherProcessHolds(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $other = SecondConnection::lockedByAnotherProcess($connection, 500);

        $connection->transactional(static fn (Connection $connection): int|string => $connection->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')"));

        self::assertSame(0, proc_close($other), 'The other process committed before this write.');
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM location'));
    }
}
