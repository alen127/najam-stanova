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
        $path = $connection->getParams()['path'] ?? null;
        Assert::assertIsString($path, 'The test database is a file.');
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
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
}
