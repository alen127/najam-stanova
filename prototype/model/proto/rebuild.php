<?php

declare(strict_types=1);

// Does a table rebuild, as DBAL writes it for SQLite, keep the rows that point to the rebuilt table?
// Here: fetch_run is rebuilt, fetch_response points to it. Run: php rebuild.php

use Doctrine\ORM\Tools\SchemaTool;

require __DIR__.'/bootstrap.php';

foreach (['OFF', 'ON', 'ON, deferred in the migration'] as $foreignKeys) {
    foreach (['CASCADE', 'none'] as $onDelete) {
        $em = entityManager();
        $c = $em->getConnection();
        $target = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        // The mapping in src/ has no ON DELETE. This puts one in, to show what it would do.
        if ('CASCADE' === $onDelete) {
            $raw = $target->getTable('fetch_response');
            array_map(static fn ($key) => $raw->dropForeignKey($key->getName()), $raw->getForeignKeys());
            $raw->addForeignKeyConstraint('fetch_run', ['run_id'], ['id'], ['onDelete' => 'CASCADE']);
        }
        foreach ($target->toSql($c->getDatabasePlatform()) as $statement) {
            $c->executeStatement($statement);
        }
        $c->executeStatement('PRAGMA foreign_keys = '.strtok($foreignKeys, ','));
        $c->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')");
        $c->executeStatement("INSERT INTO source_place (source, name, location_id, mapped, watched) VALUES ('index', 'x', 1, 1, 1)");
        $c->executeStatement("INSERT INTO fetch_run (place_id, mode, from_page, started_at) VALUES (1, 'newest', 1, 'x')");
        $c->executeStatement("INSERT INTO fetch_response (run_id, url, status, headers, body_sha256, fetched_at) VALUES (1, 'u', 200, '{}', 'x', 'x')");

        $target->getTable('fetch_run')->addColumn('retry_of_id', 'integer', ['notnull' => false]);
        $target->getTable('fetch_run')->addForeignKeyConstraint('fetch_run', ['retry_of_id'], ['id']);
        $sm = $c->createSchemaManager();
        $sql = $c->getDatabasePlatform()->getAlterSchemaSQL($sm->createComparator()->compareSchemas($sm->introspectSchema(), $target));
        $result = 'migrated';
        $c->beginTransaction(); // Doctrine Migrations wraps a migration in a transaction
        try {
            if (str_contains($foreignKeys, 'deferred')) {
                $c->executeStatement('PRAGMA defer_foreign_keys = ON'); // https://github.com/doctrine/dbal/issues/7647
            }
            foreach ($sql as $statement) {
                $c->executeStatement($statement);
            }
            $c->commit();
        } catch (Doctrine\DBAL\Exception $e) {
            $c->rollBack();
            $result = 'migration fails: '.substr($e->getMessage(), 0, 70);
        }
        printf("foreign_keys %-30s fetch_response.run_id ON DELETE %-7s: %s, fetch_run rows %d, fetch_response rows %d\n", $foreignKeys, $onDelete, $result, $c->fetchOne('SELECT COUNT(*) FROM fetch_run'), $c->fetchOne('SELECT COUNT(*) FROM fetch_response'));
    }
}
