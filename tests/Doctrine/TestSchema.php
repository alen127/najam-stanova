<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

final class TestSchema
{
    /** Drops every table of the test database and creates the tables of the mapping, empty. */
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
