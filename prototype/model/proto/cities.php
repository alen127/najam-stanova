<?php

declare(strict_types=1);

// Does a place one level below the county read right, and does every floor label get a number? Parses the saved
// list pages of seven cities on all three sites, each searched by its city. Prints counts and floor labels only.
// Run: php cities.php

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\IndexAdapter;
use App\Source\ListingData;
use App\Source\NjuskaloAdapter;
use App\Source\OglasnikAdapter;
use App\Source\RawResponse;
use App\Source\Source;

require __DIR__.'/autoload.php';

const CITIES = '/home/alen/najam-stanova/prototype/out/cities/';
$names = ['split' => 'Split', 'rijeka' => 'Rijeka', 'osijek' => 'Osijek', 'zadar' => 'Zadar', 'varazdin' => 'Varaždin', 'makarska' => 'Makarska', 'velika-gorica' => 'Velika Gorica'];
$labels = [];
$failed = false;

printf("%-14s %-9s %5s %7s %10s %9s %10s %17s %12s %9s\n", 'city', 'site', 'items', 'skipped', 'no place', '1 place', '2 places', 'place = the city', 'floor range', 'promoted');
foreach ($names as $slug => $name) {
    $ours = new Location(LocationKind::City, $name, 'manual:'.$slug, new Location(LocationKind::County, 'a county', 'manual:county-of-'.$slug));

    // Oglasnik: the id of the city is in the path of every ad, under the county.
    $html = (string) file_get_contents(CITIES."$slug/oglasnik-list.html");
    preg_match('/\\\\"id\\\\":(\d+),\\\\"name\\\\":\\\\"'.$name.'\\\\"/', $html, $m);
    // Index: the search of locations gives the id; level 2 is a city.
    $locations = json_decode((string) file_get_contents(CITIES."$slug/index-locations.json"), true)['locations'];
    $index = current(array_filter($locations, static fn (array $l): bool => 2 === $l['level'] && $l['name'] === $name));

    $pages = [
        'oglasnik' => [new OglasnikAdapter(), 'oglasnik-list.html', Source::Oglasnik, $m[1]],
        'index' => [new IndexAdapter(), 'index-list.data', Source::Index, $index['id']],
        'njuskalo' => [new NjuskaloAdapter(), 'njuskalo-list.json', Source::Njuskalo, 'not read by parse()'],
    ];
    foreach ($pages as $site => [$adapter, $file, $source, $id]) {
        $searched = new SourcePlace($source, $id, $name, new SourcePlace($source, 'a county', 'a county', null, $ours->parent ?? $ours), $ours, watched: true);
        $body = (string) file_get_contents(CITIES."$slug/$file");
        $page = $adapter->parse(new RawResponse('https://example.invalid/?page=1', 200, [], $body), $searched);
        // Every floor label of the page, read here without the adapter, to see that the adapter leaves none without a number.
        if ('oglasnik' === $site) {
            preg_match_all('/\\\\"value\\\\":\\\\"([^"\\\\]*)\\\\",\\\\"formattedText\\\\":\\\\"[^"\\\\]*\\\\",\\\\"slug\\\\":\\\\"re_floor_number\\\\"/u', $body, $found);
            $labels = array_merge($labels, $found[1]);
        } elseif ('njuskalo' === $site) {
            foreach (json_decode($body, true)['data'] as $ad) {
                $labels = array_merge($labels, array_filter(array_column($ad['attributes']['abstract'], 'value'), static fn (string $v): bool => !str_ends_with($v, 'm²')));
            }
        }
        $depth = array_count_values(array_map(static fn (ListingData $d): int => count($d->places), $page->items));
        $isCity = count(array_filter($page->items, static fn (ListingData $d): bool => [] !== $d->places && $d->places[0]->name === $name));
        $withId = count(array_filter($page->items, static fn (ListingData $d): bool => [] !== $d->places && null !== $d->places[0]->externalId));
        printf("%-14s %-9s %5d %7d %10d %9d %10d %17d %12d %9d\n", $slug, $site, count($page->items), count($page->skipped), $depth[0] ?? 0, $depth[1] ?? 0, $depth[2] ?? 0, $isCity,
            count(array_filter($page->items, static fn (ListingData $d): bool => $d->floor !== $d->floorTo)), count(array_filter($page->items, static fn (ListingData $d): bool => $d->promoted)));
        // A wrong level would give two places. Oglasnik and Index name places by id, Njuškalo by name.
        // In a small town the only place can have the name of the town (Makarska): that is what the site says.
        $failed = $failed || [] === $page->items || [] !== $page->skipped || isset($depth[2]) || $withId !== ('njuskalo' === $site ? 0 : $depth[1] ?? 0);
    }
}
echo $failed ? "FAIL\n" : "ok: every page parses, and every listing has at most one place below its city\n";

$labels = array_count_values(array_map(mb_strtolower(...), $labels));
ksort($labels);
$unread = array_filter(array_keys($labels), static fn (string $label): bool => null === App\Source\Labels::floor($label));
printf("\nfloor labels of Oglasnik and Njuškalo in these pages: %d listings, %d distinct labels, %d without a number%s\n", array_sum($labels), count($labels), count($unread), [] === $unread ? '' : ': '.implode(', ', $unread));
foreach ($labels as $label => $n) {
    printf("  %-20s %4d  %s\n", $label, $n, json_encode(App\Source\Labels::floor((string) $label)));
}
$failed = $failed || [] !== $unread || count($labels) < 15;
exit($failed ? 1 : 0);
