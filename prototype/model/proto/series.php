<?php

declare(strict_types=1);

// The seam for the hourly series of Zagreb pages that is still being collected in prototype/out/series/.
// Plays every saved round through the real fetch loop, in order and at the time it was fetched, and reports what
// the stop rule and the hash of the body did. It runs on whatever rounds exist. Run: php series.php

use App\Entity\FetchResponse;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ApplyResponse;
use App\Source\FetchNewest;
use App\Source\IndexAdapter;
use App\Source\ListingStore;
use App\Source\NjuskaloAdapter;
use App\Source\OglasnikAdapter;
use App\Source\ResponseArchive;
use App\Source\Source;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Filesystem\Filesystem;

require __DIR__.'/bootstrap.php';
require __DIR__.'/Site.php';

const SERIES = '/home/alen/najam-stanova/prototype/out/series/';

$db = __DIR__.'/var/series.db';
$bodies = __DIR__.'/var/series-responses';
$files = new Filesystem();
$files->remove([$db, $db.'-wal', $db.'-shm', $bodies]);
$em = entityManager($db);
(new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
$em->persist($zagreb = new Location(LocationKind::City, 'Zagreb', 'manual:zagreb', new Location(LocationKind::County, 'Grad Zagreb', 'manual:grad-zagreb')));
$em->persist($zagreb->parent ?? $zagreb);

// page 1 of every round, and for Index also page 2 where the series has it
$sites = [
    'oglasnik' => [new Site(new OglasnikAdapter()), Source::Oglasnik, '7442', ['oglasnik/*.html']],
    'index' => [new Site(new IndexAdapter()), Source::Index, '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb', ['index/*.data', 'index-p2/*.data']],
    'njuskalo' => [new Site(new NjuskaloAdapter()), Source::Njuskalo, '1153', ['njuskalo/*.json']],
];
$adapters = array_map(static fn (array $site): Site => $site[0], $sites);
$archive = new ResponseArchive($em, $files, $bodies);
$fetch = new FetchNewest($em, $archive, new ApplyResponse($em, $archive, new ListingStore($em), $adapters), $adapters);

printf("%-9s %6s %9s %11s %9s %14s %22s %20s\n", 'site', 'rounds', 'hours', 'caught up', 'capped', 'new listings', 'body equal to the last', 'body files / bodies');
foreach ($sites as $name => [$site, $source, $id, $globs]) {
    $em->persist($place = new SourcePlace($source, $id, 'Grad Zagreb', null, $zagreb, watched: true));
    $em->flush();
    $pages = array_map(static fn (string $glob): array => glob(SERIES.$glob) ?: [], $globs);
    $outcomes = ['caught_up' => 0, 'capped' => 0, 'exhausted' => 0];
    $new = [];
    $equal = 0;
    $last = null;
    foreach ($pages[0] as $round => $file) {
        // The series began to save page 2 some rounds after page 1, so the last rounds are the ones that have it.
        $second = ($pages[1] ?? [])[$round - count($pages[0]) + count($pages[1] ?? [])] ?? null;
        $site->pages = ['Grad Zagreb' => [(string) file_get_contents($file), ...(null === $second ? [] : [(string) file_get_contents($second)])]];
        $time = DateTimeImmutable::createFromFormat('Ymd-His', substr(basename($file), 0, 15), new DateTimeZone('UTC')) ?: throw new LogicException($file);
        $before = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM listing WHERE source = ?', [$source->value]);
        $run = $fetch($place, count($site->pages['Grad Zagreb']), static function () use (&$time): DateTimeImmutable {
            return $time = $time->modify('+1 second');
        });
        ++$outcomes[$run->outcome->value ?? 'capped'];
        $new[] = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM listing WHERE source = ?', [$source->value]) - $before;
        $equal += (int) ($last === $site->pages['Grad Zagreb'][0]);
        $last = $site->pages['Grad Zagreb'][0];
    }
    $rounds = count($pages[0]);
    $hours = $rounds < 2 ? 0 : (strtotime(substr(basename($pages[0][$rounds - 1]), 0, 15)) - strtotime(substr(basename($pages[0][0]), 0, 15))) / 3600;
    $responses = (int) $em->createQuery('SELECT COUNT(r) FROM '.FetchResponse::class.' r JOIN r.run run WHERE run.place = :place')->setParameter('place', $place)->getSingleScalarResult();
    $stored = is_dir("$bodies/$name") ? iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$bodies/$name", FilesystemIterator::SKIP_DOTS))) : 0;
    printf("%-9s %6d %9.1f %11d %9d %14s %22d %20s\n", $name, $rounds, $hours, $outcomes['caught_up'], $outcomes['capped'], implode('+', $new), $equal, "$stored / $responses");
}
echo "\nA round that is \"capped\" after the first one reached the end of the saved pages before it reached a known listing:\n";
echo "the stop rule wanted one more page. \"new listings\" is per round; the first round is the cold start.\n";

$em->getConnection()->close();
$files->remove([$db, $db.'-wal', $db.'-shm', $bodies]);
