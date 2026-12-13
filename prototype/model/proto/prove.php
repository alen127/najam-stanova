<?php

declare(strict_types=1);

// Proves MODEL.md against the installed Doctrine and the saved responses. Prints counts only, never listing text.
// Run: php prove.php

use App\Doctrine\Managers;
use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\Listing;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\FetchMode;
use App\Source\IndexAdapter;
use App\Source\Labels;
use App\Source\ListingData;
use App\Source\MapPlacesByName;
use App\Source\NjuskaloAdapter;
use App\Source\OglasnikAdapter;
use App\Source\RawResponse;
use App\Source\ResponseArchive;
use App\Source\RunOutcome;
use App\Source\Source;
use App\Source\SourceBlocked;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Filesystem\Filesystem;

require __DIR__.'/bootstrap.php';
require __DIR__.'/Site.php';
require __DIR__.'/Seed.php';
require __DIR__.'/Pipeline.php';

const OUT = '/home/alen/najam-stanova/prototype/out/';

function check(string $what, bool $ok): void
{
    echo $ok ? '  ok    ' : '  FAIL  ', $what, "\n";
    $ok || $GLOBALS['failed'] = true;
}

$db = __DIR__.'/var/prove.db';
$bodies = __DIR__.'/var/responses';
$files = new Filesystem();
$files->remove([$db, $db.'-wal', $db.'-shm', $bodies]);
$managers = managers($db);
$em = $managers->current();
$connection = $em->getConnection();
$tool = new SchemaTool($em);
$metadata = $em->getMetadataFactory()->getAllMetadata();

echo '== schema, as Doctrine ', Composer\InstalledVersions::getPrettyVersion('doctrine/orm'), ' / DBAL ', Composer\InstalledVersions::getPrettyVersion('doctrine/dbal'), ' writes it for SQLite ', $connection->fetchOne('SELECT sqlite_version()'), "\n";
$ddl = $tool->getCreateSchemaSql($metadata);
file_put_contents(__DIR__.'/var/schema.sql', implode(";\n", $ddl).";\n");
echo implode(";\n", $ddl), ";\n\n";
$tool->createSchema($metadata);
check('the diff right after creating the schema is empty, with the schema editor API on and every foreign key named', [] === $tool->getUpdateSchemaSql($metadata) && $em->getConfiguration()->getUseSchemaEditorApi());
$pragma = static fn (string $name): string => (string) $connection->fetchOne("PRAGMA $name");
check('the connection has foreign keys on, WAL, synchronous NORMAL and a busy timeout of 5 s', ['1', 'wal', '1', '5000'] === array_map($pragma, ['foreign_keys', 'journal_mode', 'synchronous', 'busy_timeout']));

// Our tree, from the OpenStreetMap extracts: the county, the city and its districts.
$zagreb = seedCity($em, 'Grad Zagreb', 'Zagreb', 'osm-zagreb.json');
$osijek = seedCity($em, 'Osječko-baranjska županija', 'Osijek', 'osm-osijek.json');
$zagrebCounty = $zagreb->parent ?? throw new LogicException();
$osijekCounty = $osijek->parent ?? throw new LogicException();

// The sites' places that the fetch starts from. Zagreb is at the county level of every site, Osijek one below.
$osijekOnIndex = current(array_filter(json_decode((string) file_get_contents(OUT.'cities/osijek/index-locations.json'), true)['locations'], static fn (array $l): bool => 2 === $l['level'] && 'Osijek' === $l['name']));
$seed = [
    'oglasnik' => [Source::Oglasnik, '7442', '3920', '4122'],
    'index' => [Source::Index, '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb', $osijekOnIndex['countyId'], $osijekOnIndex['id']],
    'njuskalo' => [Source::Njuskalo, '1153', '1160', '1451'],
];
$at = $osijekAt = [];
foreach ($seed as $name => [$source, $zagrebId, $countyId, $cityId]) {
    $em->persist($at[$name] = new SourcePlace($source, $zagrebId, 'Grad Zagreb', null, $zagreb, watched: true));
    $em->persist($county = new SourcePlace($source, $countyId, 'Osječko-baranjska', null, $osijekCounty));
    $em->persist($osijekAt[$name] = new SourcePlace($source, $cityId, 'Osijek', $county, $osijek, watched: true));
}
$em->flush();

$sites = ['oglasnik' => new Site(new OglasnikAdapter()), 'index' => new Site(new IndexAdapter()), 'njuskalo' => new Site(new NjuskaloAdapter())];
$read = static fn (string $file): string => (string) file_get_contents(OUT.$file);
$sites['oglasnik']->pages = ['Grad Zagreb' => [$read('oglasnik-zagreb.html')], 'Osijek' => [$read('cities/osijek/oglasnik-list.html')]];
$sites['index']->pages = ['Grad Zagreb' => [$read('raw/s2.data'), $read('raw/s3.data')], 'Osijek' => [$read('cities/osijek/index-list.data')]];
$sites['njuskalo']->pages = ['Grad Zagreb' => [$read('njuskalo-app/02-browse.body')], 'Osijek' => [$read('cities/osijek/njuskalo-list.json')]];

echo "\n== what each list gives for Zagreb: listings with a value, of all listings (the responses as the sites sent them)\n";
$fields = ['priceEur', 'previousPriceEur', 'areaM2', 'rooms', 'floor', 'photoUrl', 'publishedAt'];
printf("%-10s %5s %7s  1 place  2 places  %s  private promoted  parse ms\n", '', 'all', 'skipped', implode('  ', $fields));
foreach ($sites as $name => $site) {
    $items = $skipped = [];
    $t = hrtime(true);
    foreach ($site->pages['Grad Zagreb'] as $i => $body) {
        $page = $site->parse($site->fetchPage($at[$name], $i + 1), $at[$name]);
        array_push($items, ...$page->items);
        array_push($skipped, ...$page->skipped);
    }
    $ms = (hrtime(true) - $t) / 1e6 / count($site->pages['Grad Zagreb']);
    $depth = array_count_values(array_map(static fn (ListingData $d): int => count($d->places), $items));
    $row = sprintf('%-10s %5d %7d  %7d  %8d', $name, count($items), count($skipped), $depth[1] ?? 0, $depth[2] ?? 0);
    foreach ($fields as $field) {
        $row .= sprintf('  %'.strlen($field).'d', count(array_filter($items, static fn (ListingData $d): bool => null !== $d->$field)));
    }
    $count = static fn (string $flag): int => count(array_filter($items, static fn (ListingData $d): bool => $d->$flag));
    echo $row, sprintf('  %7d %8d  %8.1f', $count('privateSeller'), $count('promoted'), $ms), "\n";
}
check('floors: "6. - 10. kat" is 6 to 10, "Visoko prizemlje" is 0.5, "Potkrovlje" is 100 and "Penthouse" 101, above every number', [6.0, 10.0] === Labels::floor('6. - 10. kat') && [0.5, 0.5] === Labels::floor('Visoko prizemlje') && [100.0, 100.0] === Labels::floor('Potkrovlje') && [101.0, 101.0] === Labels::floor('Penthouse') && [2.0, 2.0] === Labels::floor('Stan u stambenoj zgradi, 2. kat') && null === Labels::floor('130.00 m²'));
check('rooms are a lower bound: "Soba: 3-3.5" is 3, "Soba: 4+" is 4, "2-sobni" is 2, "5-sobni i više" is 5, "garsonijera" is 0', [3.0, 4.0, 2.0, 5.0, 0.0, 2.5, null] === array_map(Labels::rooms(...), ['Soba: 3-3.5', 'Soba: 4+', '2-sobni', '5-sobni i više', 'Garsonijera', '2,5-sobni', 'jednoetažni']));
check('priceEur is a rent for a month: Index\'s 80 a day is no monthly price, and neither is the placeholder 1', [700, null, null] === [IndexAdapter::monthly(700.0, 1), IndexAdapter::monthly(80.0, 2), IndexAdapter::monthly(1.0, 1)]);
check('Index is asked by county for Zagreb and by city for Osijek, from the depth of the place alone', 'includeCountyIds' === IndexAdapter::filter($at['index']) && 'includeCityIds' === IndexAdapter::filter($osijekAt['index']));

$pipeline = new Pipeline($managers, $files, $bodies, $sites);
$archive = $pipeline->archive;
$apply = $pipeline->apply(...);
$fetch = $pipeline->list->newest(...);
$one = static fn (string $sql): int => (int) $connection->fetchOne($sql);
$time = new DateTimeImmutable('2026-12-14 08:00:00 UTC');
$clock = static function () use (&$time): DateTimeImmutable {
    return $time = $time->modify('+1 second'); // every call is a later second, as in a real run
};
$hour = static function (float $hours) use (&$time): DateTimeImmutable {
    return $time = new DateTimeImmutable('2026-12-14 08:00:00 UTC')->modify(sprintf('+%d minutes', $hours * 60));
};
/** A table as one string, to see whether anything in it changed. */
$dump = static fn (string $columns = '*', string $table = 'listing'): string => json_encode($connection->fetchAllAssociative("SELECT $columns FROM $table ORDER BY id"), JSON_THROW_ON_ERROR);
$stored = static fn (): int => iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bodies, FilesystemIterator::SKIP_DOTS)));
/** @return list<FetchResponse> in the order they were fetched */
$responses = static fn (string $where = '1 = 1'): array => $em->createQuery('SELECT r FROM '.FetchResponse::class." r WHERE $where ORDER BY r.id")->getResult();
$replay = static function (array $list) use ($apply, $clock): void {
    foreach ($list as $response) {
        $apply($response, $clock());
    }
};
/** The listings in a location or below it: the ids of the subtree, then one IN. */
$listingsIn = static function (Location $location, string $and = '') use ($em, $connection): int {
    $ids = $connection->fetchFirstColumn('WITH RECURSIVE sub(id) AS (SELECT ? UNION ALL SELECT l.id FROM location l JOIN sub ON l.parent_id = sub.id) SELECT id FROM sub', [$location->id]);

    return (int) $em->createQuery('SELECT COUNT(l) FROM '.Listing::class." l JOIN l.place p WHERE p.location IN (:ids) $and")->setParameter('ids', $ids)->getSingleScalarResult();
};
/** A location of ours by its name, as the rule compares names, below a city or county when the name is not unique. */
$location = static function (string $name, ?string $in = null) use ($em): Location {
    foreach ($em->getRepository(Location::class)->findAll() as $candidate) {
        if (MapPlacesByName::key($candidate->name) === MapPlacesByName::key($name) && (null === $in || $candidate->parent?->name === $in)) {
            return $candidate;
        }
    }
    throw new LogicException("no location $name");
};
$mapByName = new MapPlacesByName($em);
/** @return list<SourcePlace> parents before their children */
$unmapped = static fn (): array => $em->createQuery('SELECT p FROM '.SourcePlace::class.' p WHERE p.mapped = false ORDER BY p.id')->getResult();

echo "\n== 08:00, the first run of each site for Zagreb\n";
$hour(0);
foreach ($at as $name => $place) {
    $run = $fetch($place, count($sites[$name]->pages['Grad Zagreb']), $clock);
    check(sprintf('%s: %d page(s) archived and parsed, outcome %s', $name, count($responses('r.run = '.$run->id)), $run->outcome?->value), RunOutcome::Baseline === $run->outcome && null !== $run->newestBumpedAt);
}
$listings = $one('SELECT COUNT(*) FROM listing');
check("$listings listings, 4 responses, 4 body files", 178 === $listings && 4 === $one('SELECT COUNT(*) FROM fetch_response WHERE parsed_at IS NOT NULL AND parse_error IS NULL') && 4 === $stored());
check('the archived headers have no Set-Cookie', 4 === $one("SELECT COUNT(*) FROM fetch_response WHERE headers LIKE '%content-type%'") && 0 === $one("SELECT COUNT(*) FROM fetch_response WHERE headers LIKE '%cookie%' COLLATE NOCASE OR headers LIKE '%secret%'"));
check('first_seen_at and last_seen_at are the time of the response, not of the parsing', 0 === $one('SELECT COUNT(*) FROM listing l WHERE NOT EXISTS (SELECT 1 FROM fetch_response r WHERE r.fetched_at = l.first_seen_at AND r.fetched_at = l.last_seen_at AND r.parsed_at > r.fetched_at)'));
check('Index previousPrice seeds previous_price_eur, without a time of change', $one('SELECT COUNT(*) FROM listing WHERE previous_price_eur > price_eur') > 0 && 0 === $one('SELECT COUNT(*) FROM listing WHERE price_changed_at IS NOT NULL'));

echo "\n== locations: nothing is mapped yet\n";
$places = $one('SELECT COUNT(*) FROM source_place WHERE mapped = 0');
check(sprintf('the pages named %d places; each is a row with mapped = false and the location of its parent', $places), $places > 100 && $places === count($unmapped()) && 0 === $one('SELECT COUNT(*) FROM source_place WHERE mapped = 0 AND location_id <> '.$zagreb->id));
$locations = $one('SELECT COUNT(*) FROM location');
check(sprintf('the fetch created no location: there are the %d of the seed (2 counties, 2 cities, %d districts of Zagreb, %d of Osijek), and every listing is in Zagreb', $locations, $one('SELECT COUNT(*) FROM location WHERE parent_id = '.$zagreb->id), $one('SELECT COUNT(*) FROM location WHERE parent_id = '.$osijek->id)), 36 === $locations && 178 === $listingsIn($zagreb) && 0 === $listingsIn($location('Trnje')) && ['osm:n1551865419'] === $connection->fetchFirstColumn("SELECT ref FROM location WHERE ref NOT LIKE 'osm:r%'") && 'Zagreb' === $connection->fetchOne("SELECT name FROM location WHERE ref = 'osm:n1551865419'"));
$busiest = $connection->fetchAssociative('SELECT p.source, COUNT(*) n FROM source_place p JOIN listing l ON l.place_id = p.id WHERE p.mapped = 0 GROUP BY p.id ORDER BY n DESC LIMIT 1');
printf("        the unmapped list is a query: %d places, by site %s; the busiest has %d listings\n", $places, json_encode(array_column($connection->fetchAllAssociative('SELECT source, COUNT(*) n FROM source_place WHERE mapped = 0 GROUP BY source'), 'n', 'source')), $busiest['n'] ?? 0);

echo "\n== the rule maps every place that has the name of exactly one location below its own, as the rule compares names\n";
check('names are compared without case, diacritics, punctuation and the words in front of OpenStreetMap\'s names; a near spelling is not the same', 'tresnjevka jug' === MapPlacesByName::key('Trešnjevka - Jug') && 'tresnjevka jug' === MapPlacesByName::key('Gradska četvrt Trešnjevka – jug') && 'cvjetno' === MapPlacesByName::key('Mjesni odbor Cvjetno') && MapPlacesByName::key('Gornji grad / Centar') !== MapPlacesByName::key('Gornji grad') && MapPlacesByName::key('Kostabella') !== MapPlacesByName::key('Costabella'));
$before = [$dump(), $dump('id, parsed_at', 'fetch_response')];
$exact = $one('SELECT COUNT(*) FROM source_place p JOIN source_place searched ON searched.id = p.parent_id AND searched.watched = 1 JOIN location l ON l.parent_id = p.location_id AND l.name = p.name WHERE p.mapped = 0');
$byRule = $mapByName();
$em->flush();
$em->clear();
$districts = array_map(static fn (Location $district): string => $district->name, $em->getRepository(Location::class)->findBy(['parent' => $location('Zagreb')]));
$inDistricts = array_sum(array_map(static fn (string $name): int => $listingsIn($location($name, 'Zagreb')), $districts));
check(sprintf('%d places mapped, of which only %d have the very spelling of the location; %d of 178 listings are now in a district, and not one listing row or response was touched', $byRule, $exact, $inDistricts), $byRule > 30 && $exact < $byRule && $inDistricts > 170 && $before === [$dump(), $dump('id, parsed_at', 'fetch_response')]);
check('one location, three sites: Trešnjevka - Jug has listings of all three', 3 === (int) $em->createQuery('SELECT COUNT(DISTINCT l.source) FROM '.Listing::class.' l JOIN l.place p WHERE p.location = :location')->setParameter('location', $location('Trešnjevka - Jug'))->getSingleScalarResult());
$left = $one('SELECT COUNT(*) FROM source_place WHERE mapped = 0');
check(sprintf('%d places are left; those below a mapped district followed it without being mapped', $left), $left > 50 && 0 === $one('SELECT COUNT(*) FROM source_place p JOIN source_place parent ON parent.id = p.parent_id WHERE p.mapped = 0 AND parent.mapped = 1 AND p.location_id <> parent.location_id'));
$okolica = $em->getRepository(SourcePlace::class)->findOneBy(['name' => 'Zagreb - Okolica']);
check('"Zagreb - Okolica" is no location of ours: left on the list, its listing stays in Zagreb', null !== $okolica && !$okolica->mapped && $okolica->location->id === $zagreb->id);
$okolica?->mapTo($location('Zagreb'));
$em->flush();
check('mapped by hand to Zagreb itself, it is off the list', $left - 1 === $one('SELECT COUNT(*) FROM source_place WHERE mapped = 0') && 178 === $listingsIn($location('Zagreb')));
$at = array_map(static fn (SourcePlace $place): SourcePlace => $em->find(SourcePlace::class, $place->id) ?? throw new LogicException(), $at);
$placesDump = $dump('*', 'source_place');

echo "\n== 09:00, the sites send the same pages\n";
$hour(1);
$before = $dump('id, place_id, first_seen_at, price_eur, previous_price_eur, price_changed_at, bumped_at');
foreach ($at as $name => $place) {
    $run = $fetch($place, 5, $clock);
    $pages = count($responses('r.run = '.$run->id));
    check(sprintf('%s: caught up after %d page(s) of 5 allowed', $name, $pages), RunOutcome::CaughtUp === $run->outcome && $pages === count($sites[$name]->pages['Grad Zagreb']));
}
check('nothing new, nothing changed but last_seen_at', $listings === $one('SELECT COUNT(*) FROM listing') && $before === $dump('id, place_id, first_seen_at, price_eur, previous_price_eur, price_changed_at, bumped_at') && 1 === $one('SELECT COUNT(DISTINCT first_seen_at) FROM listing WHERE source = \'njuskalo\'') && 0 === $one('SELECT COUNT(*) FROM listing WHERE last_seen_at <= first_seen_at'));
check('the same names found the same places: no new row, no mapping lost', $placesDump === $dump('*', 'source_place'));
check('8 responses, still 4 body files: the same body on the same day is one file', 8 === $one('SELECT COUNT(*) FROM fetch_response') && 4 === $stored());

// Njuškalo's page with one change: a new listing on top, or a lower price on a known one.
$page = json_decode($sites['njuskalo']->pages['Grad Zagreb'][0], true, flags: JSON_THROW_ON_ERROR);
$withNew = static function (array $page, string $id, string $createdAt): array {
    $ad = $page['data'][0];
    $ad['id'] = $id;
    $ad['attributes']['createdAt'] = $ad['attributes']['firstCreatedAt'] = $createdAt;
    array_unshift($page['data'], $ad);

    return $page;
};
$withPrice = static function (array $page, string $id, int $drop, string $createdAt): array {
    foreach ($page['data'] as $i => $ad) {
        if ($ad['id'] === $id) {
            $ad['attributes']['price'] -= $drop;
            $ad['attributes']['createdAt'] = $createdAt;
            unset($page['data'][$i]);
            array_unshift($page['data'], $ad);
        }
    }

    return $page;
};
$serve = static function (array $page) use ($sites): void {
    $sites['njuskalo']->pages['Grad Zagreb'] = [json_encode($page, JSON_THROW_ON_ERROR)];
};
$listing = static function (string $id) use ($em): Listing {
    $em->clear();

    return $em->getRepository(Listing::class)->findOneBy(['source' => Source::Njuskalo, 'externalId' => $id]) ?? throw new LogicException("no listing $id");
};
$njuskalo = static fn (): SourcePlace => $em->getRepository(SourcePlace::class)->findOneBy(['source' => Source::Njuskalo, 'externalId' => '1153']) ?? throw new LogicException();
[$y1, $y2] = [$page['data'][7]['id'], $page['data'][9]['id']];
$y1Price = (int) $page['data'][7]['attributes']['price'];

echo "\n== 10:00, Njuškalo changes its format: the parser throws\n";
$hour(2);
$serve($page = $withPrice($withNew($page, 'X1', '2026-12-14T09:50:00+00:00'), $y1, 50, '2026-12-14T09:55:00+00:00'));
$sites['njuskalo']->broken = new UnexpectedValueException('Undefined array key "attributes"');
$before = $dump();
$run = $fetch($njuskalo(), 1, $clock);
$failedResponse = $responses('r.run = '.$run->id)[0];
check('the response is archived and readable, the error is on it', 5 === $stored() && $archive->read($failedResponse)->body === $sites['njuskalo']->pages['Grad Zagreb'][0] && str_contains((string) $failedResponse->parseError, 'Undefined array key'));
check('the listings are untouched, and the run is no reference for the next one', $before === $dump() && RunOutcome::Capped === $run->outcome && null === $run->newestBumpedAt);

echo "\n== 10:30, the parser is fixed and the failed response is parsed again, before the next fetch\n";
$hour(2.5);
$sites['njuskalo']->broken = null;
$replay($responses('r.parseError IS NOT NULL'));
$x1 = $listing('X1');
check('the new listing was first seen at 10:00, when the response came, not at 10:30', '10:00' === $x1->firstSeenAt->format('H:i') && '10:00' === $x1->lastSeenAt->format('H:i'));
check('and it is in a district, through a place that was mapped before the listing existed', LocationKind::District === $x1->place->location->kind);
$l = $listing($y1);
check('the price change is dated 10:00 too', $l->previousPriceEur === $y1Price && $l->priceEur === $y1Price - 50 && '10:00' === $l->priceChangedAt?->format('H:i') && $l->priceDropped());
check('no response is left with an error', [] === $responses('r.parseError IS NOT NULL'));

echo "\n== 11:00, the parser breaks again. 12:00, it is fixed and a fetch runs before anyone parses the 11:00 response\n";
$hour(3);
$serve($page = $withNew($page, 'X2', '2026-12-14T10:50:00+00:00'));
$sites['njuskalo']->broken = new UnexpectedValueException('broken again');
$fetch($njuskalo(), 1, $clock);
$hour(4);
$serve($page = $withPrice($page, $y2, 30, '2026-12-14T11:55:00+00:00'));
$sites['njuskalo']->broken = null;
$run = $fetch($njuskalo(), 1, $clock);
check('12:00 fetch: X2 is new at 12:00, the price change is dated 12:00', '12:00' === $listing('X2')->firstSeenAt->format('H:i') && '12:00' === $listing($y2)->priceChangedAt?->format('H:i') && RunOutcome::CaughtUp === $run->outcome);
$before = $dump('id, place_id, last_seen_at, title, price_eur, previous_price_eur, price_changed_at, bumped_at, floor');
$replay($responses('r.parseError IS NOT NULL'));
$x2 = $listing('X2');
check('the 11:00 response, parsed late, moves first_seen_at of X2 back to 11:00', '11:00' === $x2->firstSeenAt->format('H:i') && '12:00' === $x2->lastSeenAt->format('H:i'));
check('and touches nothing else: no state, no last_seen_at, no price change', $before === $dump('id, place_id, last_seen_at, title, price_eur, previous_price_eur, price_changed_at, bumped_at, floor'));

echo "\n== parsing every archived response again, in the order they were fetched\n";
$before = [$dump(), $dump('*', 'source_place')];
$t = hrtime(true);
$replay($all = $responses());
$ms = (hrtime(true) - $t) / 1e6;
check(sprintf('%d responses, no listing and no place changes (%.0f ms a response)', count($all), $ms / count($all)), $before === [$dump(), $dump('*', 'source_place')]);
$replay(array_reverse($responses()));
check('in the reverse order: nothing changes', $before === [$dump(), $dump('*', 'source_place')]);

echo "\n== a new column: floor and title are emptied, as if they had just been added\n";
$connection->executeStatement("UPDATE listing SET floor = NULL, floor_to = NULL, title = ''");
$em->clear();
$replay($responses());
check('parsing the archive again fills them for every listing and changes nothing else', $before[0] === $dump());

echo "\n== a crash between storing a response and parsing it\n";
$hour(5);
$run = $pipeline->run($njuskalo(), $clock());
$serve($page = $withNew($page, 'X3', '2026-12-14T12:50:00+00:00'));
$pipeline->store($run, $sites['njuskalo']->fetchPage($njuskalo(), 1), $clock());
$em->clear();
$pending = $responses('r.parsedAt IS NULL');
check('the response is there with parsed_at NULL, and its run has no outcome', 1 === count($pending) && null === $pending[0]->run->outcome);
$hour(6);
$run = $fetch($njuskalo(), 2, $clock);
check('the next run does not take the dead run as its reference', RunOutcome::CaughtUp === $run->outcome && '14:00' === $listing('X3')->firstSeenAt->format('H:i'));
$replay($responses('r.parsedAt IS NULL'));
check('parsing the pending response moves X3 back to 13:00', '13:00' === $listing('X3')->firstSeenAt->format('H:i') && [] === $responses('r.parsedAt IS NULL'));

echo "\n== a block\n";
$hour(7);
$sites['index']->broken = new SourceBlocked('captcha');
$since = $one('SELECT COUNT(*) FROM fetch_run WHERE newest_bumped_at IS NOT NULL');
$run = $fetch($em->getRepository(SourcePlace::class)->findOneBy(['source' => Source::Index, 'name' => 'Grad Zagreb']) ?? throw new LogicException(), 5, $clock);
check('the run stops at the first page with outcome blocked, and the response is kept', RunOutcome::Blocked === $run->outcome && 'captcha' === $run->error && 1 === count($responses('r.run = '.$run->id)) && $since === $one('SELECT COUNT(*) FROM fetch_run WHERE newest_bumped_at IS NOT NULL'));
$sites['index']->broken = null;

echo "\n== 16:00, Osijek: a city one level below the county on every site\n";
$hour(8);
$em->clear();
$osijekPlaces = $em->getRepository(SourcePlace::class)->findBy(['name' => 'Osijek', 'watched' => true]);
foreach ($osijekPlaces as $place) {
    $fetch($place, 1, $clock);
}
$osijek = $location('Osijek');
$inOsijek = $listingsIn($osijek);
$osijekByRule = $mapByName();
$em->flush();
$atCity = $one('SELECT COUNT(*) FROM listing l JOIN source_place p ON p.id = l.place_id WHERE p.watched = 1 AND p.name = \'Osijek\'');
check(sprintf('%d listings are in Osijek, none in Zagreb by mistake; %d of them name no district and sit on the searched place', $inOsijek, $atCity), 108 === $inOsijek && $atCity > 0 && $listings + 3 === $listingsIn($location('Zagreb')));
check('every place of an Osijek listing is one level below the searched place', 0 === $one('SELECT COUNT(*) FROM listing l JOIN source_place p ON p.id = l.place_id JOIN source_place parent ON parent.id = p.parent_id WHERE parent.name = \'Osijek\' AND parent.watched = 0') && $one('SELECT COUNT(*) FROM source_place p JOIN source_place parent ON parent.id = p.parent_id WHERE parent.name = \'Osijek\'') > 20);
$gornjiGrad = $location('Gornji grad', 'Osijek');
$theirs = $em->createQuery('SELECT p FROM '.SourcePlace::class." p WHERE p.parent IN (:osijek) AND p.name LIKE 'Gornji grad%' ORDER BY p.source")->setParameter('osijek', $osijekPlaces)->getResult();
$names = array_map(static fn (SourcePlace $p): string => $p->source->value.' "'.$p->name.'" '.($p->mapped ? 'mapped' : 'left'), $theirs);
check(sprintf('the rule maps %d of the %d places of Osijek; of the three names for one district it maps the one that is the same (%s)', $osijekByRule, $one('SELECT COUNT(*) FROM source_place p JOIN source_place searched ON searched.id = p.parent_id WHERE searched.name = \'Osijek\' AND searched.watched = 1'), implode(', ', $names)), $osijekByRule > 10 && 3 === count($theirs) && ['index' => false, 'njuskalo' => false, 'oglasnik' => true] === array_column(array_map(static fn (SourcePlace $p): array => [$p->source->value, $p->mapped && $p->location === $gornjiGrad], $theirs), 1, 0));
$before = $dump();
foreach ($theirs as $place) {
    $place->mapped || $place->mapTo($gornjiGrad);
}
$em->flush();
$sources = (int) $em->createQuery('SELECT COUNT(DISTINCT l.source) FROM '.Listing::class.' l JOIN l.place p WHERE p.location = :location')->setParameter('location', $gornjiGrad)->getSingleScalarResult();
check(sprintf('the other two mapped by hand, one location has the %d listings of all three', $listingsIn($gornjiGrad)), 3 === $sources && $before === $dump());
echo '        fetch_run by outcome: ', implode(', ', array_map(static fn (array $r): string => ($r['outcome'] ?? 'none').' '.$r['n'], $connection->fetchAllAssociative('SELECT outcome, COUNT(*) n FROM fetch_run GROUP BY outcome ORDER BY outcome'))), "\n";

// ---- What an independent review found, each as the scenario of its probe, on a database of its own. ----

/**
 * A database of its own with Zagreb and one watched place of Njuškalo. In memory, unless the scenario needs a
 * second connection or a manager that is opened again: then it is a file.
 *
 * @return array{Doctrine\ORM\EntityManagerInterface, SourcePlace, Site, Pipeline}
 */
$scenario = static function (?Managers $managers = null) use ($files, $bodies): array {
    $memory = entityManager();
    $managers ??= new Managers(static fn (): Doctrine\ORM\EntityManagerInterface => $memory);
    $em = $managers->current();
    (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    $em->persist($place = new SourcePlace(Source::Njuskalo, '1153', 'Grad Zagreb', null, seedCity($em, 'Grad Zagreb', 'Zagreb', 'osm-zagreb.json'), watched: true));
    $em->flush();
    $site = new Site(new NjuskaloAdapter());

    return [$em, $place, $site, new Pipeline($managers, $files, $bodies.'/scenario', ['njuskalo' => $site])];
};
$utc = static fn (string $time): DateTimeImmutable => new DateTimeImmutable("2026-12-13 $time UTC");
$zagrebPage = static fn (int $n): string => (string) file_get_contents(OUT.'cities/zagreb/njuskalo-list'.(2 === $n ? '-p2' : '').'.json');
/** A page with one listing, at a price. */
$onePrice = static function (?int $price) use ($zagrebPage): RawResponse {
    $page = json_decode($zagrebPage(1), true, flags: JSON_THROW_ON_ERROR);
    $page['data'] = array_slice($page['data'], 0, 1);
    $page['data'][0]['attributes']['price'] = $price ?? 1; // 1 is the placeholder of a hidden price

    return new RawResponse('https://example.invalid/', 200, [], json_encode($page, JSON_THROW_ON_ERROR));
};

echo "\n== review 1: a run that ends at the page limit does not move the watermark\n";
[$em2, $place, $site, $p] = $scenario();
$earlier = $p->run($place, $utc('19:30'));
$earlier->finish(RunOutcome::CaughtUp, $utc('19:31'), 1, $utc('19:30'));
$em2->flush();
$site->pages = ['Grad Zagreb' => [$zagrebPage(1), $zagrebPage(2)]];
$watermark = static fn (): ?string => $em2->getConnection()->fetchOne('SELECT MAX(newest_bumped_at) FROM fetch_run');
$run = $p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('21:00'));
check('limit of 1 page, the watermark of 19:30 is on page 2: the run is capped and the watermark stays at 19:30', RunOutcome::Capped === $run->outcome && null === $run->newestBumpedAt && '2026-12-13 19:30:00' === $watermark());
$cappedBefore = [$p->history->cappedInARow($place), $p->history->pagesFor($place, 1, 10)];
$run = $p->list->newest($place, $cappedBefore[1], static fn (): DateTimeImmutable => $utc('21:01'));
$missing = 0;
foreach ($site->parse(new RawResponse('https://example.invalid/', 200, [], $zagrebPage(2)), $place)->items as $item) {
    $missing += (int) ($item->bumpedAt > $utc('19:30') && false === $em2->getConnection()->fetchOne('SELECT 1 FROM listing WHERE external_id = ?', [$item->externalId]));
}
check('the capped run is on record: 1 in a row, so the next run is due 2 pages instead of 1', [1, 2] === $cappedBefore && 0 === $p->history->cappedInARow($place));
check('the next run with 2 pages reaches it: caught up, the watermark moves, and no listing newer than 19:30 is missing', RunOutcome::CaughtUp === $run->outcome && $watermark() > '2026-12-13 19:30:00' && 0 === $missing && 60 === (int) $em2->getConnection()->fetchOne('SELECT COUNT(*) FROM listing'));
[$em2, $place, $site, $p] = $scenario();
$site->pages = ['Grad Zagreb' => [$zagrebPage(1), $zagrebPage(2)]];
$run = $p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('21:00'));
check('the first run of a place has no watermark to reach: its outcome is baseline, and its newest listing is the watermark', RunOutcome::Baseline === $run->outcome && null !== $run->newestBumpedAt && $run->newestBumpedAt == $p->history->watermark($place));

echo "\n== review 2: the price pair is read off the ordered price points, whatever order the responses are parsed in\n";
$expected = ['price_eur' => 850, 'previous_price_eur' => 800, 'price_changed_at' => '2026-12-13 15:00:02'];
foreach ([[0, 1, 2], [0, 2, 1], [2, 1, 0]] as $order) {
    [$em2, $place, , $p] = $scenario();
    $run = $p->run($place, $utc('14:59'));
    $stored = array_map(static fn (int $i, int $price): FetchResponse => $p->store($run, $onePrice($price), $utc('15:00:0'.$i)), [0, 1, 2], [900, 800, 850]);
    foreach ($order as $i) {
        $p->apply($stored[$i], $utc('16:00'));
    }
    $state = static fn (): array => [$em2->getConnection()->fetchAssociative('SELECT price_eur, previous_price_eur, price_changed_at FROM listing'), $em2->getConnection()->fetchFirstColumn('SELECT price_eur FROM price_point ORDER BY seen_at')];
    $once = $state();
    array_map(static fn (FetchResponse $response): mixed => $p->apply($response, $utc('16:05')), $stored);
    check(sprintf('900, 800, 850 parsed in the order %s: now 850, before 800, a rise; parsing all three again changes nothing', implode(', ', array_map(static fn (int $i): int => $i + 1, $order))), [$expected, [900, 800, 850]] === $once && $once === $state() && !$em2->getRepository(Listing::class)->findOneBy([])?->priceDropped());
}
[$em2, $place, , $p] = $scenario();
$run = $p->run($place, $utc('14:59'));
foreach ([900, 800, null, 850] as $i => $price) {
    $p->apply($p->store($run, $onePrice($price), $utc('15:00:0'.$i)), $utc('16:00'));
}
$listing2 = $em2->getRepository(Listing::class)->findOneBy([]) ?? throw new LogicException();
check('900, 800, hidden, 850: the price before 850 is 800, not the 900 from before the gap, so no "dropped" mark', 850 === $listing2->priceEur && 800 === $listing2->previousPriceEur && !$listing2->priceDropped() && 3 === (int) $em2->getConnection()->fetchOne('SELECT COUNT(*) FROM price_point'));

echo "\n== review 7: two responses of one second are still one before the other, and the day of a body is a day in UTC\n";
[$em2, $place, , $p] = $scenario();
$run = $p->run($place, $utc('14:59'));
$first = $p->store($run, $onePrice(900), new DateTimeImmutable('2026-12-13 15:00:00.1 UTC'));
$second = $p->store($run, $onePrice(800), new DateTimeImmutable('2026-12-13 15:00:00.2 UTC'));
foreach ([$first, $second, $first] as $response) {
    $p->apply($response, $utc('16:00'));
}
$listing2 = $em2->getRepository(Listing::class)->findOneBy([]) ?? throw new LogicException();
check('900 then 800 within one second, and the first parsed again: the price stays 800, dropped from 900', $first->fetchedAt == $second->fetchedAt && $first->isBefore($second) && 800 === $listing2->priceEur && 900 === $listing2->previousPriceEur && $listing2->lastResponse === $second);
$night = $p->store($run, $onePrice(999), new DateTimeImmutable('2026-12-15 00:25:00 Europe/Zagreb'));
$nightId = $night->id;
$em2->clear();
$night = $em2->find(FetchResponse::class, $nightId) ?? throw new LogicException();
check('a response fetched at 00:25 in Zagreb is stored under the UTC day before, and is found there after a reload', 'UTC' === $night->fetchedAt->getTimezone()->getName() && is_file($bodies.'/scenario/njuskalo/2026-12-14/'.$night->bodySha256.'.gz') && null !== $p->apply($night, $utc('18:36')) && null === $night->parseError);

echo "\n== review 6: the archive is private and has a retention\n";
$mode = static fn (string $path): string => substr(sprintf('%o', fileperms($path)), -4);
check('a body is 0600 and its folders are 0700', '0600' === $mode($bodies.'/scenario/njuskalo/2026-12-14/'.$night->bodySha256.'.gz') && ['0700', '0700', '0700'] === array_map($mode, [$bodies.'/scenario', $bodies.'/scenario/njuskalo', $bodies.'/scenario/njuskalo/2026-12-14']));
try {
    new ResponseArchive($p->managers, $files, '/app/public/responses');
    check('the archive refuses a folder under public/', false);
} catch (InvalidArgumentException) {
    check('the archive refuses a folder under public/', true);
}
$kept = $p->store($em2->getRepository(FetchRun::class)->findOneBy([]) ?? throw new LogicException(), $onePrice(700), new DateTimeImmutable('2026-12-15 00:10 UTC'));
$purged = $p->archive->purge(new DateTimeImmutable('2027-01-14 12:00 UTC'));
try {
    $p->archive->read($em2->find(FetchResponse::class, $nightId) ?? throw new LogicException());
    $refused = false;
} catch (App\Source\ArchiveUnreadable) {
    $refused = true;
}
check(sprintf('retention of 30 days, run on 14 January: the %d bodies of 13 and 14 December are gone, their rows stay and say so, and a body of 15 December stays', $purged), 3 === $purged && [] === array_filter($em2->getConnection()->fetchAllAssociative('SELECT fetched_at, body_sha256 FROM fetch_response WHERE purged_at IS NOT NULL'), static fn (array $row): bool => is_file($bodies.'/scenario/njuskalo/'.substr($row['fetched_at'], 0, 10).'/'.$row['body_sha256'].'.gz')) && $refused && 3 === (int) $em2->getConnection()->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE purged_at IS NOT NULL') && 1 === (int) $em2->getConnection()->fetchOne('SELECT COUNT(*) FROM listing') && null === $kept->purgedAt && '' !== $p->archive->read($kept)->body);

echo "\n== review 8: a place below an unmapped place is not mapped by name\n";
[$em2, $place, $site, $p] = $scenario();
$page = json_decode($zagrebPage(1), true, flags: JSON_THROW_ON_ERROR);
$page['data'] = array_slice($page['data'], 0, 1);
$page['data'][0]['attributes']['location'] = 'Maksimir - a district we do not know';
$site->pages = ['Grad Zagreb' => [json_encode($page, JSON_THROW_ON_ERROR)]];
$p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('20:05'));
$byName = (new MapPlacesByName($em2))();
$em2->flush();
$child = $em2->getRepository(SourcePlace::class)->findOneBy(['name' => 'Maksimir']) ?? throw new LogicException();
$trnje = $em2->getRepository(Location::class)->findOneBy(['name' => 'Trnje']) ?? throw new LogicException();
check('"Maksimir" below an unknown district is left alone, although Zagreb has a district of that name', 0 === $byName && !$child->mapped && 'Zagreb' === $child->location->name);
$child->parent?->mapTo($trnje);
check('when a person maps the unknown district to Trnje, the place below it follows', $child->location === $trnje && !$child->mapped);
check('a location can come from an OpenStreetMap way', 'osm:w1070593462' === new Location(LocationKind::Neighbourhood, 'x', 'osm:w1070593462', $trnje)->ref);

echo "\n== review 3: an old listing is read again only by a reconcile run\n";
[$em2, $place, $site, $p] = $scenario();
$site->pages = ['Grad Zagreb' => [$zagrebPage(1), $zagrebPage(2)]];
$p->list->newest($place, 2, static fn (): DateTimeImmutable => $utc('21:00'));
$page = json_decode($zagrebPage(2), true, flags: JSON_THROW_ON_ERROR);
$old = $page['data'][0]['id'];
$oldPrice = (int) $page['data'][0]['attributes']['price'];
$page['data'][0]['attributes']['price'] = $oldPrice - 100; // the price changes, the ad is not renewed
$page['links']['next'] = null;
$site->pages = ['Grad Zagreb' => [$zagrebPage(1), $zagrebPage(1), json_encode($page, JSON_THROW_ON_ERROR)]]; // and it is on page 3 by now
$shown = static fn (): int => (int) $em2->getConnection()->fetchOne('SELECT price_eur FROM listing WHERE external_id = ?', [$old]);
$watermark = $p->history->watermark($place);
$run = $p->list->newest($place, 100, static fn (): DateTimeImmutable => $utc('22:00'));
check('a newest run with a limit of 100 pages stops at page 1, caught up, and still shows the old price', RunOutcome::CaughtUp === $run->outcome && 1 === $run->toPage && $oldPrice === $shown());
$run = $p->list->reconcile($place, 2, static fn (): DateTimeImmutable => $utc('22:10'));
check('a reconcile run of 2 pages reads pages 1 and 2 whatever is known, and ends at its limit', FetchMode::Reconcile === $run->mode && [1, 2] === [$run->fromPage, $run->toPage] && RunOutcome::Capped === $run->outcome && $oldPrice === $shown());
$run = $p->list->reconcile($place, 2, static fn (): DateTimeImmutable => $utc('22:20'));
check('the next one goes on from page 2, reaches the last page and finds the new price, dated at that response', [2, 3] === [$run->fromPage, $run->toPage] && RunOutcome::Exhausted === $run->outcome && $oldPrice - 100 === $shown() && '2026-12-13 22:20:00' === $em2->getConnection()->fetchOne('SELECT price_changed_at FROM listing WHERE external_id = ?', [$old]));
check('reconcile runs never move the watermark, and the one after the last page starts at page 1 again', $watermark == $p->history->watermark($place) && 1 === $p->history->reconcileFrom($place) && 0 === (int) $em2->getConnection()->fetchOne("SELECT COUNT(*) FROM fetch_run WHERE mode = 'reconcile' AND newest_bumped_at IS NOT NULL"));

echo "\n== review 4: one record that cannot be read does not cost the page, and no run says that a listing is gone\n";
[$em2, $place, $site, $p] = $scenario();
$page = json_decode($zagrebPage(1), true, flags: JSON_THROW_ON_ERROR);
$page['data'][0]['id'] = []; // not an id at all
$page['data'][1]['attributes']['title'] = '';
$page['links']['next'] = null;
$site->pages = ['Grad Zagreb' => [json_encode($page, JSON_THROW_ON_ERROR)]];
$run = $p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('18:00'));
$error = (string) $em2->getConnection()->fetchOne('SELECT parse_error FROM fetch_response');
check('2 of 30 records are bad, one with an id that is an array: 28 listings are saved and the response names both', 28 === (int) $em2->getConnection()->fetchOne('SELECT COUNT(*) FROM listing') && str_contains($error, 'ad array: $.data.0.id is array, not an id.') && 2 === count(explode("\n", $error)));
check('the run reached the last page, and that is all it says: the schema has no column for a listing that is gone', RunOutcome::Exhausted === $run->outcome && !str_contains((string) file_get_contents(__DIR__.'/var/schema.sql'), 'gone'));

echo "\n== review 8: a record that is not in the searched place is refused\n";
$osijekAsZagreb = (new OglasnikAdapter())->parse(new RawResponse('https://example.invalid/?page=1', 200, [], (string) file_get_contents(OUT.'cities/osijek/oglasnik-list.html')), new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, $place->location, watched: true));
check('Oglasnik\'s page of Osijek, parsed as if Zagreb had been searched: 0 listings, 54 records refused', [] === $osijekAsZagreb->items && 54 === count($osijekAsZagreb->skipped) && str_contains($osijekAsZagreb->skipped[0], 'not in the place that was searched'));

echo "\n== review 9: a damaged body file does not stay, and a body that cannot be read is no fault of the parser\n";
[$em2, $place, $site, $p] = $scenario();
$body = $onePrice(1234)->body;
$file = $bodies.'/scenario/njuskalo/2026-12-13/'.hash('sha256', $body).'.gz';
$files->dumpFile($file, (string) gzencode('not that body'));
$site->pages = ['Grad Zagreb' => [$body]];
$run = $p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('21:00'));
check('a file with the right name and the wrong content is written again when the body comes, and the page is parsed', RunOutcome::Baseline === $run->outcome && 1 === (int) $em2->getConnection()->fetchOne('SELECT COUNT(*) FROM listing') && null === $em2->getConnection()->fetchOne('SELECT parse_error FROM fetch_response') && $body === gzdecode((string) file_get_contents($file)));
$response = $p->store($p->run($place, $utc('21:30')), $onePrice(1300), $utc('21:30'));
$files->dumpFile($bodies.'/scenario/njuskalo/2026-12-13/'.$response->bodySha256.'.gz', 'damaged');
try {
    $p->apply($response, $utc('21:31'));
    $thrown = null;
} catch (Throwable $e) {
    $thrown = $e::class;
}
check('a body that is damaged afterwards stops the apply with ArchiveUnreadable; the response stays unparsed and carries no parse error', App\Source\ArchiveUnreadable::class === $thrown && [null, null] === [$response->parsedAt, $response->parseError] && 1234 === (int) $em2->getConnection()->fetchOne('SELECT price_eur FROM listing'));

echo "\n== review, also: a point outside Croatia is a placeholder\n";
try {
    new ListingData('1', 'https://example.invalid/', 't', [], 500, null, 50.0, 2.0, 1.0, 1.0, 1.0, 1.0, App\Entity\LocationPrecision::Approximate, true, null, null, $utc('12:00'), false);
    check('ListingData refuses the point (1, 1)', false);
} catch (InvalidArgumentException) {
    check('ListingData refuses the point (1, 1), and the Index listings of Zagreb and Osijek have their points', $one('SELECT COUNT(*) FROM listing WHERE source = \'index\' AND lat BETWEEN 45 AND 46.5 AND location_precision IS NOT NULL') > 60 && 0 === $one('SELECT COUNT(*) FROM listing WHERE (lat IS NULL) <> (lon IS NULL) OR (lat IS NULL) <> (location_precision IS NULL)'));
}

echo "\n== review 5: a transaction takes the write lock when it begins\n";
$shared = __DIR__.'/var/shared.db';
[$em2] = $scenario(managers($shared));
$other = entityManager($shared)->getConnection();
$other->executeStatement('PRAGMA busy_timeout = 0');
$em2->getConnection()->beginTransaction();
try {
    $other->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')");
    $waited = false;
} catch (Doctrine\DBAL\Exception\LockWaitTimeoutException) {
    $waited = true;
}
$em2->getConnection()->commit();
check('a second writer is held off from the moment the first begins, with an error that says "try again"; after the commit it writes', $waited && 1 === $other->executeStatement("INSERT INTO location (kind, name, ref) VALUES ('county', 'x', 'manual:x')"));
$other->close();
$em2->getConnection()->close();
$files->remove([$shared, $shared.'-wal', $shared.'-shm']);

$busy = __DIR__.'/var/busy.db';
$blocker = null;
$opened = 0;
[$em2, $place, $site, $p] = $scenario(new Managers(static function () use ($busy, &$opened, &$blocker): Doctrine\ORM\EntityManagerInterface {
    // The second manager is opened because the first could not write. By then the other writer is done.
    2 === ++$opened && $blocker?->commit();

    return entityManager($busy);
}));
$site->pages = ['Grad Zagreb' => [$onePrice(900)->body]];
$em2->getConnection()->executeStatement('PRAGMA busy_timeout = 0');
$blocker = entityManager($busy)->getConnection();
$blocker->beginTransaction(); // another process is in the middle of a write
$run = $p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('18:00'));
check('the database is held by another writer when a run starts: the write is tried again with a new manager, and the run goes through', 2 === $opened && RunOutcome::Baseline === $run->outcome && 1 === (int) $p->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM listing'));
$p->em()->getConnection()->executeStatement("CREATE TRIGGER fail_insert BEFORE INSERT ON listing BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
$site->pages = ['Grad Zagreb' => [$zagrebPage(1)]];
$run = $p->list->newest($place, 1, static fn (): DateTimeImmutable => $utc('19:00'));
check('a write that fails for another reason is not tried again: the run is failed with the first error, said by a manager that is open, and the response waits unparsed', RunOutcome::Failed === $run->outcome && str_contains((string) $run->error, 'simulated write failure') && $p->em()->isOpen() && 3 === $opened && 1 === (int) $p->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM fetch_response WHERE parsed_at IS NULL AND parse_error IS NULL') && 1 === (int) $p->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM listing'));
$blocker->close();
$p->em()->getConnection()->close();
$files->remove([$busy, $busy.'-wal', $busy.'-shm']);

echo "\n== constraints\n";
$fails = static function (string $sql) use ($connection): bool {
    try {
        $connection->executeStatement($sql);

        return false;
    } catch (Doctrine\DBAL\Exception) {
        return true;
    }
};
$copy = 'INSERT INTO listing (source, external_id, place_id, url, title, private_seller, bumped_at, first_seen_at, last_seen_at, last_response_id) SELECT %s, %s, %s, url, title, private_seller, bumped_at, first_seen_at, last_seen_at, last_response_id FROM listing WHERE id = 1';
check('UNIQUE (source, external_id) rejects a second listing', $fails(sprintf($copy, 'source', 'external_id', 'place_id')));
check('UNIQUE (source, external_id) rejects a second place with the id of a site', $fails("INSERT INTO source_place (source, external_id, name, location_id, mapped, watched) VALUES ('oglasnik', '7442', 'x', 1, 1, 0)"));
check('the foreign key rejects a listing of an unknown place', $fails(sprintf($copy, 'source', "'x1'", '99999')));
check('nothing in the database rejects an unknown source', !$fails(sprintf($copy, "'facebook'", "'x2'", 'place_id')));
try {
    $em->getRepository(Listing::class)->findOneBy(['externalId' => 'x2']);
    check('Doctrine refuses to load the unknown source', false);
} catch (Throwable $e) {
    check('Doctrine refuses to load the unknown source: '.$e::class, true);
}
try {
    new Location(LocationKind::City, 'x', 'manual:x', $location('Trnje'));
    check('a city cannot be put under a district', false);
} catch (InvalidArgumentException) {
    check('a city cannot be put under a district', true);
}
try {
    new Location(LocationKind::County, 'x', 'x-1');
    check('a location must say where it comes from', false);
} catch (InvalidArgumentException) {
    check('a location must say where it comes from: osm:r, osm:w, osm:n or manual:', 'manual:zagreb-okolica' === new Location(LocationKind::County, 'x', 'manual:zagreb-okolica')->ref);
}

$connection->close();
$files->remove([$db, $db.'-wal', $db.'-shm', $bodies]); // they hold real listings

exit(isset($failed) ? 1 : 0);
