<?php

declare(strict_types=1);

// Proves MODEL.md against the installed Doctrine and the saved responses. Prints counts only, never listing text.
// Run: php prove.php

use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\Listing;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ApplyResponse;
use App\Source\FetchNewest;
use App\Source\IndexAdapter;
use App\Source\Labels;
use App\Source\ListingData;
use App\Source\ListingStore;
use App\Source\MapPlacesByName;
use App\Source\NjuskaloAdapter;
use App\Source\OglasnikAdapter;
use App\Source\ResponseArchive;
use App\Source\RunOutcome;
use App\Source\Source;
use App\Source\SourceBlocked;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Filesystem\Filesystem;

require __DIR__.'/bootstrap.php';
require __DIR__.'/Site.php';
require __DIR__.'/Seed.php';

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
$em = entityManager($db);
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

// Our tree, from the extracts of the official data: the county and the city from DGU, the districts from OpenStreetMap.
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
check('Index is asked by county for Zagreb and by city for Osijek, from the depth of the place alone', 'includeCountyIds' === IndexAdapter::filter($at['index']) && 'includeCityIds' === IndexAdapter::filter($osijekAt['index']));

$archive = new ResponseArchive($em, $files, $bodies);
$apply = new ApplyResponse($em, $archive, new ListingStore($em), $sites);
$fetch = new FetchNewest($em, $archive, $apply, $sites);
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
    check(sprintf('%s: %d page(s) archived and parsed, outcome %s', $name, count($responses('r.run = '.$run->id)), $run->outcome?->value), RunOutcome::Capped === $run->outcome && null !== $run->newestBumpedAt);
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
check(sprintf('the fetch created no location: there are the %d of the seed (2 counties, 2 cities, %d districts of Zagreb, %d of Osijek), and every listing is in Zagreb', $locations, $one('SELECT COUNT(*) FROM location WHERE parent_id = '.$zagreb->id), $one('SELECT COUNT(*) FROM location WHERE parent_id = '.$osijek->id)), 36 === $locations && 178 === $listingsIn($zagreb) && 0 === $listingsIn($location('Trnje')) && 0 === $one("SELECT COUNT(*) FROM location WHERE ref NOT LIKE 'dgu:%' AND ref NOT LIKE 'osm:r%'"));
$busiest = $connection->fetchAssociative('SELECT p.source, COUNT(*) n FROM source_place p JOIN listing l ON l.place_id = p.id WHERE p.mapped = 0 GROUP BY p.id ORDER BY n DESC LIMIT 1');
printf("        the unmapped list is a query: %d places, by site %s; the busiest has %d listings\n", $places, json_encode(array_column($connection->fetchAllAssociative('SELECT source, COUNT(*) n FROM source_place WHERE mapped = 0 GROUP BY source'), 'n', 'source')), $busiest['n'] ?? 0);

echo "\n== the rule maps every place that has the name of exactly one location below its own, as the rule compares names\n";
check('names are compared without case, diacritics, punctuation and the words of the registers; a near spelling is not the same', 'tresnjevka jug' === MapPlacesByName::key('Trešnjevka - Jug') && 'tresnjevka jug' === MapPlacesByName::key('Gradska četvrt Trešnjevka – jug') && 'cvjetno' === MapPlacesByName::key('Mjesni odbor Cvjetno') && MapPlacesByName::key('Gornji grad / Centar') !== MapPlacesByName::key('Gornji grad') && MapPlacesByName::key('Kostabella') !== MapPlacesByName::key('Costabella'));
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
$run = new FetchRun($njuskalo(), $clock());
$em->persist($run);
$serve($page = $withNew($page, 'X3', '2026-12-14T12:50:00+00:00'));
$archive->store($run, $sites['njuskalo']->fetchPage($njuskalo(), 1), $clock());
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

echo "\n== constraints\n";
$fails = static function (string $sql) use ($connection): bool {
    try {
        $connection->executeStatement($sql);

        return false;
    } catch (Doctrine\DBAL\Exception) {
        return true;
    }
};
$copy = 'INSERT INTO listing (source, external_id, place_id, url, title, private_seller, bumped_at, first_seen_at, last_seen_at) SELECT %s, %s, %s, url, title, private_seller, bumped_at, first_seen_at, last_seen_at FROM listing WHERE id = 1';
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
    check('a location must say where it comes from: dgu:, osm:r, osm:n or manual:', 'manual:zagreb-okolica' === new Location(LocationKind::County, 'x', 'manual:zagreb-okolica')->ref);
}

$connection->close();
$files->remove([$db, $db.'-wal', $db.'-shm', $bodies]); // they hold real listings

exit(isset($failed) ? 1 : 0);
