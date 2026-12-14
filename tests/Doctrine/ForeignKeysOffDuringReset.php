<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\KernelInterface;
use Zenstruck\Foundry\ORM\ResetDatabase\OrmResetter;

/**
 * Foundry's schema reset, before every test of a KernelTestCase (phpunit.dist.xml), drops the tables with the foreign
 * keys on. SQLite drops them in the order of their names, so a table that rows of another table still reference
 * cannot be dropped while foreign keys are on: https://github.com/doctrine/dbal/issues/7647. The tests themselves run
 * with the foreign keys on.
 */
final readonly class ForeignKeysOffDuringReset implements OrmResetter
{
    public function __construct(private OrmResetter $inner)
    {
    }

    /**
     * This reset empties the database file and drops no table. A connection opened before it would keep the pages
     * of the old file in its WAL index, and SQLite would then report a malformed database.
     */
    public function resetBeforeFirstTest(KernelInterface $kernel): void
    {
        $this->inner->resetBeforeFirstTest($kernel);
    }

    public function resetBeforeEachTest(KernelInterface $kernel): void
    {
        // The connection of the kernel that Foundry's reset commands run in.
        $connection = $kernel->getContainer()->get('doctrine')->getConnection();
        \assert($connection instanceof Connection);
        $connection->executeStatement('PRAGMA foreign_keys = OFF');
        try {
            $this->inner->resetBeforeEachTest($kernel);
        } finally {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
    }
}
