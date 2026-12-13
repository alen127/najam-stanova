<?php

declare(strict_types=1);

// Do the later features reshape anything? Creates today's schema with rows in it, then asks Doctrine for the
// migration to today's schema plus every later feature of MODEL.md. Run: php later.php

use App\Entity\Location;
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
$c->executeStatement("INSERT INTO fetch_run (place_id, mode, from_page, started_at) VALUES (1, 'newest', 1, 'x')");
$c->executeStatement("INSERT INTO fetch_response (run_id, url, status, headers, body_sha256, fetched_at) VALUES (1, 'u', 200, '{}', 'x', 'x')");
// A Njuškalo listing as the list gives it: the rooms are a guess from the title, there is no point, the price is the list's.
$c->executeStatement("INSERT INTO listing (source, external_id, place_id, url, title, price_eur, rooms, floor, floor_to, published_at, private_seller, bumped_at, first_seen_at, last_seen_at, last_response_id) VALUES ('njuskalo', '1', 1, 'u', 'Dvosoban stan', 700, 2, 3, 3, '2026-12-01 10:00:00', 1, 'x', 'x', 'x', 1)");
$c->executeStatement("INSERT INTO listing (source, external_id, place_id, url, title, price_eur, rooms, private_seller, bumped_at, first_seen_at, last_seen_at, last_response_id) VALUES ('njuskalo', '2', 1, 'u', 't', 500, NULL, 0, 'x', 'x', 'x', 1)");
$rows = static fn (): string => json_encode(array_map(static fn (string $t): array => $c->fetchAllAssociative("SELECT * FROM $t"), ['location', 'source_place', 'listing', 'price_point', 'fetch_run', 'fetch_response']), JSON_THROW_ON_ERROR);
$before = $rows();
$tables = $c->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'");
$c->close();

// Later: the new entities of later/Entity, and the plain columns of the map on the one table that needs them.
$later = entityManager($db, [__DIR__.'/later/Entity']);
$float = ['type' => 'float', 'nullable' => true];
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
$check(sprintf('%d statements: %d new tables, %d indexes on them, %d plain columns, and nothing else', count($sql), $kinds['new table'], $kinds['index on a new table'], $kinds['plain column on an existing table']), 0 === $kinds['anything else'] && 8 === $kinds['new table'] && 2 === $kinds['plain column on an existing table']);
$check('no table is dropped, copied or rebuilt', [] === preg_grep('/DROP TABLE|__temp__|CREATE TABLE (location|source_place|listing|fetch_run|fetch_response) /', $sql));

$c = $later->getConnection();
$c->beginTransaction(); // as Doctrine Migrations runs it, with foreign keys on and no pragma to defer them
foreach ($sql as $statement) {
    $c->executeStatement($statement);
}
$c->commit();
$check('it runs with foreign keys on, and every row of today is as it was', 1 === (int) $c->fetchOne('PRAGMA foreign_keys') && $before === json_encode(array_map(static fn (string $t): array => array_map(static fn (array $row): array => 'location' === $t ? array_diff_key($row, ['lat' => 1, 'lon' => 1]) : $row, $c->fetchAllAssociative("SELECT * FROM $t")), ['location', 'source_place', 'listing', 'price_point', 'fetch_run', 'fetch_response']), JSON_THROW_ON_ERROR));
$check('the diff after it is empty', [] === $tool->getUpdateSchemaSql($metadata));

echo "\n== the golden layer: listing_effective, one view that says which value a reader gets\n";
$c->executeStatement((string) file_get_contents(__DIR__.'/later/listing_effective.sql'));
$effective = static fn (int $id): array => $c->fetchAssociative('SELECT rooms, floor, floor_to, lat, location_precision, price_eur, private_seller, published_at, has_detail FROM listing_effective WHERE listing_id = ?', [$id]) ?: [];
$listOnly = $effective(1);
$check('without a detail the view gives what the list says', [2.0, 3.0, 3.0, null, null, 700, 1, '2026-12-01 10:00:00', 0] === array_values($listOnly));
// The detail says three rooms on the fifth floor, a point, and an earlier first publication. A detail has no price.
$c->executeStatement("INSERT INTO listing_detail (listing_id, response_id, rooms, floor, floor_to, lat, lon, location_precision, published_at) VALUES (1, 1, 3, 5, 5, 45.8, 15.97, 'approximate', '2026-11-20 09:00:00')");
$c->executeStatement('INSERT INTO listing_detail (listing_id, response_id, rooms, published_at) VALUES (2, 1, 1.5, NULL)');
$check('with a detail: its rooms, floor and point win, the earliest first publication is kept, and price and seller type stay the list\'s', [3.0, 5.0, 5.0, 45.8, 'approximate', 700, 1, '2026-11-20 09:00:00', 1] === array_values($effective(1)));
$c->executeStatement("UPDATE listing SET price_eur = 650, published_at = '2026-11-01 08:00:00' WHERE id = 1");
$check('the list changes the price and learns an earlier date: the view follows, the detail is not touched', [650, '2026-11-01 08:00:00', 3.0] === [$effective(1)['price_eur'], $effective(1)['published_at'], $effective(1)['rooms']]);
$check('a listing whose title names no rooms gets them from its detail, and keeps the list\'s null where the detail has nothing', [1.5, null, null] === [$effective(2)['rooms'], $effective(2)['floor'], $effective(2)['published_at']]);
$check('Doctrine leaves the view alone: the diff is still empty', [] === $tool->getUpdateSchemaSql($metadata));

$c->close();
array_map(unlink(...), glob($db.'*') ?: []);
exit($failed ? 1 : 0);
