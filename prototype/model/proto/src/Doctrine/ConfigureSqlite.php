<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * What every connection to the SQLite file needs. The fetch writes while requests read:
 * WAL lets them, NORMAL is the durability that WAL is meant to run with, and a writer waits for a lock for
 * five seconds before it fails. SQLite checks foreign keys only when a connection asks for it.
 */
final class ConfigureSqlite implements Middleware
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
                $connection->exec('PRAGMA busy_timeout = 5000');

                return $connection;
            }
        };
    }
}
