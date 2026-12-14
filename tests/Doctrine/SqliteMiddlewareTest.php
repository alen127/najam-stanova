<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SqliteMiddlewareTest extends KernelTestCase
{
    public function testTheConnectionRunsWithForeignKeysWalNormalSyncAndABusyTimeout(): void
    {
        $connection = self::getContainer()->get(Connection::class);

        self::assertSame(1, $connection->fetchOne('PRAGMA foreign_keys'));
        self::assertSame('wal', $connection->fetchOne('PRAGMA journal_mode'));
        self::assertSame(1, $connection->fetchOne('PRAGMA synchronous'), 'synchronous = NORMAL');
        self::assertSame(15000, $connection->fetchOne('PRAGMA busy_timeout'));
    }

    public function testATransactionTakesTheWriteLockWhenItBegins(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $path = $connection->getParams()['path'] ?? null;
        self::assertIsString($path, 'The app connection has a database file.');
        $other = new \PDO('sqlite:'.$path, options: [\PDO::ATTR_TIMEOUT => 0]);

        $connection->beginTransaction();
        try {
            $other->exec('BEGIN IMMEDIATE');
            self::fail('A second writer began while the first transaction was open.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('database is locked', $e->getMessage());
        } finally {
            $connection->rollBack();
        }

        self::assertNotFalse($other->exec('BEGIN IMMEDIATE'), 'After the rollback the second writer begins.');
        $other->exec('ROLLBACK');
    }
}
