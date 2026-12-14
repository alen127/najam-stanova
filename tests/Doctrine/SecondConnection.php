<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Assert;

final class SecondConnection
{
    public static function open(Connection $connection): Connection
    {
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::path($connection)]);
        $other->executeStatement('PRAGMA busy_timeout = 0');

        return $other;
    }

    public static function holdingTheWriteLockWhileThisOneStopsWaiting(Connection $connection): Connection
    {
        $other = self::open($connection);
        $other->beginTransaction();
        $other->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'other', 'manual:other')");
        $connection->executeStatement('PRAGMA busy_timeout = 0');

        return $other;
    }

    /**
     * Another process takes the write lock and commits after $milliseconds. It returns once the lock is taken.
     *
     * @return resource the process, for proc_close()
     */
    public static function lockedByAnotherProcess(Connection $connection, int $milliseconds): mixed
    {
        $code = \sprintf('$db = new PDO(%s); $db->exec("BEGIN IMMEDIATE"); echo "locked\n"; usleep(%d); $db->exec("COMMIT");', var_export('sqlite:'.self::path($connection), true), $milliseconds * 1000);
        $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        Assert::assertIsResource($process);
        Assert::assertSame("locked\n", fgets($pipes[1]));

        return $process;
    }

    private static function path(Connection $connection): string
    {
        $path = $connection->getParams()['path'] ?? null;
        Assert::assertIsString($path, 'The test database is a file.');

        return $path;
    }
}
