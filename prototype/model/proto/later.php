<?php

declare(strict_types=1);

// Do the later features reshape anything? Creates today's schema with rows in it, then asks Doctrine for the
// migration to today's schema plus every later feature of MODEL.md. Run: php later.php

use App\Entity\Listing;
use App\Entity\Location;
use App\Later\Entity\LocationPrecision;
use Doctrine\ORM\Tools\SchemaTool;

require __DIR__.'/bootstrap.php';

$db = __DIR__.'/var/later.db';
@unlink($db);
$failed = false;
$check = static function (string $what, bool $ok) use (&$failed): void {
    echo $ok ? '  ok    ' : '  FAIL  ', $what, "\n";
    $failed = $failed || !$ok;
};

// Today.
$now = entityManager($db);
(new SchemaTool($now))->createSchema($now->getMetadataFactory()->getAllMetadata());
$c = $now->getConnection();
$c->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')");
$c->executeStatement("INSERT INTO source_place (source, name, location_id, mapped, watched) VALUES ('index', 'x', 1, 1, 1)");
$c->executeStatement("INSERT INTO listing (source, external_id, place_id, url, title, private_seller, bumped_at, first_seen_at, last_seen_at) VALUES ('index', '1', 1, 'u', 't', 0, 'x', 'x', 'x')");
$c->executeStatement("INSERT INTO fetch_run (place_id, started_at) VALUES (1, 'x')");
$c->executeStatement("INSERT INTO fetch_response (run_id, url, status, headers, body_sha256, fetched_at) VALUES (1, 'u', 200, '{}', 'x', 'x')");
$rows = static fn (): string => json_encode(array_map(static fn (string $t): array => $c->fetchAllAssociative("SELECT * FROM $t"), ['location', 'source_place', 'listing', 'fetch_run', 'fetch_response']), JSON_THROW_ON_ERROR);
$before = $rows();
$tables = $c->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'");
$c->close();

// Later: the new entities of later/Entity, and the plain columns of the map on the two tables that exist.
$later = entityManager($db, [__DIR__.'/later/Entity']);
$float = ['type' => 'float', 'nullable' => true];
$later->getClassMetadata(Listing::class)->mapField(['fieldName' => 'lat'] + $float);
$later->getClassMetadata(Listing::class)->mapField(['fieldName' => 'lon'] + $float);
$later->getClassMetadata(Listing::class)->mapField(['fieldName' => 'locationPrecision', 'type' => 'string', 'length' => 16, 'nullable' => true, 'enumType' => LocationPrecision::class]);
$later->getClassMetadata(Location::class)->mapField(['fieldName' => 'lat'] + $float);
$later->getClassMetadata(Location::class)->mapField(['fieldName' => 'lon'] + $float);
$metadata = $later->getMetadataFactory()->getAllMetadata();
$tool = new SchemaTool($later);
$sql = $tool->getUpdateSchemaSql($metadata);

echo "== the migration from today's schema to all later features\n";
$kinds = ['new table' => 0, 'index on a new table' => 0, 'plain column on an existing table' => 0, 'anything else' => 0];
foreach ($sql as $statement) {
    $kind = match (true) {
        1 === preg_match('/^CREATE TABLE (\w+) /', $statement, $m) && !in_array($m[1], $tables, true) => 'new table',
        1 === preg_match('/^CREATE (?:UNIQUE )?INDEX \w+ ON (\w+) /', $statement, $m) && !in_array($m[1], $tables, true) => 'index on a new table',
        1 === preg_match('/^ALTER TABLE (\w+) ADD (?:COLUMN )?\w+ [A-Z ()0-9]+ DEFAULT NULL$/', $statement, $m) && in_array($m[1], $tables, true) => 'plain column on an existing table',
        default => 'anything else',
    };
    ++$kinds[$kind];
    printf("  %-34s %s\n", $kind, strlen($statement) > 118 ? substr($statement, 0, 115).'...' : $statement);
}
echo "\n";
$check(sprintf('%d statements: %d new tables, %d indexes on them, %d plain columns, and nothing else', count($sql), $kinds['new table'], $kinds['index on a new table'], $kinds['plain column on an existing table']), 0 === $kinds['anything else'] && 8 === $kinds['new table'] && 5 === $kinds['plain column on an existing table']);
$check('no table is dropped, copied or rebuilt', [] === preg_grep('/DROP TABLE|__temp__|CREATE TABLE (location|source_place|listing|fetch_run|fetch_response) /', $sql));

$c = $later->getConnection();
$c->beginTransaction(); // as Doctrine Migrations runs it, with foreign keys on and no pragma to defer them
foreach ($sql as $statement) {
    $c->executeStatement($statement);
}
$c->commit();
$check('it runs with foreign keys on, and every row of today is as it was', 1 === (int) $c->fetchOne('PRAGMA foreign_keys') && $before === json_encode(array_map(static fn (string $t): array => array_map(static fn (array $row): array => array_diff_key($row, ['lat' => 1, 'lon' => 1, 'location_precision' => 1]), $c->fetchAllAssociative("SELECT * FROM $t")), ['location', 'source_place', 'listing', 'fetch_run', 'fetch_response']), JSON_THROW_ON_ERROR));
$check('the diff after it is empty', [] === $tool->getUpdateSchemaSql($metadata));

$c->close();
array_map(unlink(...), glob($db.'*') ?: []);
exit($failed ? 1 : 0);
