<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * The fetch writes while requests read: WAL lets them, and NORMAL is the durability that WAL is meant to run with.
 * SQLite checks foreign keys only when a connection asks for it. The transaction mode is an attribute of PHP's
 * SQLite driver, not a pragma.
 */
final class SqliteMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec('PRAGMA foreign_keys = ON');
                $connection->exec('PRAGMA journal_mode = WAL');
                $connection->exec('PRAGMA synchronous = NORMAL');
                $connection->exec('PRAGMA busy_timeout = 15000');
                // A transaction takes the write lock when it begins, not at its first write. A second writer then
                // waits for the busy timeout. Without this it reads first and fails at once when it comes to write.
                $native = $connection->getNativeConnection();
                \assert($native instanceof \PDO);
                $native->setAttribute(\Pdo\Sqlite::ATTR_TRANSACTION_MODE, \Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE);

                return $connection;
            }
        };
    }
}
