<?php

declare(strict_types=1);

// What happens to a CHECK constraint on listing.source under the installed DBAL. Run: php check.php

use Doctrine\ORM\Tools\SchemaTool;

require __DIR__.'/bootstrap.php';

const CHECK = "CHECK (source IN ('oglasnik', 'index', 'njuskalo'))";

function start(?string $columnDefinition): array
{
    $em = entityManager();
    $tool = new SchemaTool($em);
    $target = $tool->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
    if (null !== $columnDefinition) {
        $target->getTable('listing')->getColumn('source')->setColumnDefinition($columnDefinition);
    }

    return [$em->getConnection(), $target];
}

function report(Doctrine\DBAL\Connection $c, Doctrine\DBAL\Schema\Schema $target, string $label): void
{
    $sm = $c->createSchemaManager();
    $diff = $sm->createComparator()->compareSchemas($sm->introspectSchema(), $target);
    $sql = $c->getDatabasePlatform()->getAlterSchemaSQL($diff);
    foreach ($sql as $statement) {
        $c->executeStatement($statement);
    }
    $has = str_contains((string) $c->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'listing'"), 'CHECK');
    try {
        $c->executeStatement("INSERT OR IGNORE INTO location (id, kind, name, ref) VALUES (1, 'county', 'x', 'manual:x')");
        $c->executeStatement("INSERT OR IGNORE INTO source_place (id, source, name, location_id, mapped, watched) VALUES (1, 'index', 'x', 1, 1, 1)");
        $c->executeStatement("INSERT OR IGNORE INTO fetch_run (id, place_id, mode, from_page, started_at) VALUES (1, 1, 'newest', 1, 'x')");
        $c->executeStatement("INSERT OR IGNORE INTO fetch_response (id, run_id, url, status, headers, body_sha256, fetched_at) VALUES (1, 1, 'u', 200, '{}', 'x', 'x')");
        $c->executeStatement("INSERT INTO listing (source, external_id, place_id, url, title, private_seller, bumped_at, first_seen_at, last_seen_at, last_response_id) VALUES ('facebook', '".uniqid()."', 1, 'u', 't', 0, 'x', 'x', 'x', 1)");
        $rejects = false;
    } catch (Doctrine\DBAL\Exception) {
        $rejects = true;
    }
    printf("  %-62s %d statements (%s), CHECK in table: %s, rejects 'facebook': %s\n", $label, count($sql), [] === $sql ? 'none' : (str_contains(implode(' ', $sql), 'DROP TABLE listing') ? 'rebuilds listing' : 'in place'), $has ? 'yes' : 'no', $rejects ? 'yes' : 'no');
}

foreach ([
    'A. CHECK written by hand in the migration' => null,
    'B. CHECK inside columnDefinition of the mapping' => 'VARCHAR(16) NOT NULL '.CHECK,
] as $title => $columnDefinition) {
    echo $title, "\n";
    [$c, $target] = start($columnDefinition);
    foreach ($target->toSql($c->getDatabasePlatform()) as $statement) {
        $c->executeStatement(null === $columnDefinition ? str_replace('source VARCHAR(16) NOT NULL', 'source VARCHAR(16) NOT NULL '.CHECK, $statement) : $statement);
    }
    report($c, $target, 'after the first migration, diff against the mapping');
    $target->getTable('listing')->addColumn('note', 'float', ['notnull' => false]);
    report($c, $target, 'next migration adds a nullable column');
    $target->getTable('listing')->addColumn('duplicate_of_id', 'integer', ['notnull' => false]);
    $target->getTable('listing')->addForeignKeyConstraint('listing', ['duplicate_of_id'], ['id']);
    report($c, $target, 'next migration adds a nullable column with a foreign key');
}
