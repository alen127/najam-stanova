<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Foundry's #[ResetDatabase] (2.17) does not replace this class. Its schema mode drops the tables with the foreign
 * keys on, which fails as the comment below says. Its migrate mode empties the database file while the test's
 * connection has it open in WAL mode, and SQLite then reports a malformed database. With the foreign keys turned
 * off, its schema mode works, but a reset takes 15 ms instead of the 9 ms of this class.
 */
final class TestSchema
{
    public static function recreate(EntityManagerInterface $em): void
    {
        $connection = $em->getConnection();
        $tool = new SchemaTool($em);
        // SQLite drops the tables in the order of their names, so a table that rows of another table still reference
        // cannot be dropped while foreign keys are on: https://github.com/doctrine/dbal/issues/7647
        $connection->executeStatement('PRAGMA foreign_keys = OFF');
        try {
            $tool->dropDatabase();
        } finally {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    }
}
