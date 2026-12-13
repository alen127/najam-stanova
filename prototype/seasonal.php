<?php
// How many listings of a city are year-round, only out of the tourist season, or holiday rentals, from the
// saved list pages: words in the title and description (the first rule that matches wins), prices low
// enough to be per night, and Njuškalo's yearlyAvailability totals when they are saved.
// Usage: php prototype/seasonal.php [city=makarska] [-v]
require __DIR__ . '/decode.php';

const RULES = [
    'off-season' => '/zimsk|van (turističke )?sezone|izvan sezone|do (početka )?sezone|do (lipnja|svibnja|travnja)|do 1?\d\. ?[4-6]\.|od (rujna|listopada|studenog)/iu',
    'holiday' => '/apartman|noćenj|nocenj|po noći|dnevni najam|turist|sezonsk|ljetn/iu',
    'year-round' => '/dugoro[čc]|cjelogodi|cijele godine|cijelu godinu/iu',
];
const PER_NIGHT_BELOW = 250;

$city = $argv[1] ?? 'makarska';
$verbose = in_array('-v', $argv, true);
$dir = __DIR__ . "/out/cities/$city";
foreach (['oglasnik' => 'html', 'index' => 'data', 'njuskalo' => 'json'] as $site => $ext) {
    $rows = [];
    foreach (glob("$dir/$site-list{,-p[0-9]}.$ext", GLOB_BRACE) as $file) { $rows = array_merge($rows, list_rows($site, file_get_contents($file))); }
    $classes = [];
    foreach ($rows as $r) {
        $class = 'unstated';
        foreach (RULES as $name => $re) {
            if (preg_match($re, "{$r['title']} {$r['text']}")) { $class = $name; break; }
        }
        $classes[$class][] = $r;
    }
    $cheap = array_filter($rows, fn ($r) => $r['price'] !== null && $r['price'] > 1 && $r['price'] < PER_NIGHT_BELOW);
    echo "== $site: ", count($rows), ' listings; ', implode(', ', array_map(fn ($c, $l) => "$c " . count($l), array_keys($classes), $classes)),
        '; below ' . PER_NIGHT_BELOW . ' EUR: ' . count($cheap), $site === 'oglasnik' ? '' : ' (no description in the list)', "\n";
    if ($verbose) {
        foreach ($classes as $c => $list) {
            foreach ($list as $r) { echo "   $c: {$r['price']} EUR, {$r['title']}\n"; }
        }
    }
}
$availability = glob("$dir/njuskalo-availability-*_*.json");
if ($availability) {
    $total = json_decode(file_get_contents("$dir/njuskalo-list.json"), true)['meta']['total'];
    echo "== njuskalo yearlyAvailability of $total listings: ";
    $sum = 0;
    foreach ($availability as $f) {
        $n = json_decode(file_get_contents($f), true)['meta']['total'];
        $sum += $n;
        echo preg_replace('/^njuskalo-availability-(.*)\.json$/', '$1', basename($f)), " $n, ";
    }
    echo 'not set ', $total - $sum, "\n";
}
