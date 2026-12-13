<?php
// Field inventory of every saved list and detail response, per source and kind.
// For each field: in how many records it occurs, how many are null or empty, the value types, the range of
// numbers, and the values when they repeat. Then the location, rooms, floor and seller fields by city.
// Reads out/ only, no network. Usage: php prototype/inventory.php [source]
require __DIR__ . '/decode.php';

const DIR = __DIR__ . '/out';

// source => kind => [glob => city]; a city of null means the folder name under out/cities/.
// Files are read in this order and a record seen before (same source, kind and id) is skipped.
const FILES = [
    'oglasnik' => ['list' => [
        'oglasnik-zagreb.html' => 'zagreb',
        'cities/*/oglasnik-list*.html' => null,
        'oglasnik-hrvatska.html' => 'hrvatska',
    ]],
    'index' => [
        'list' => ['raw/s[0-9].data' => 'zagreb', 'cities/*/index-list*.data' => null],
        'detail' => ['raw/d[0-9].data' => 'zagreb', 'cities/*/index-detail.data' => null],
    ],
    'njuskalo-app' => [
        'list' => ['njuskalo-app/*-browse*.body' => 'zagreb', 'cities/*/njuskalo-list*.json' => null],
        'detail' => ['njuskalo-app/*-detail.body' => 'zagreb', 'cities/*/njuskalo-detail.json' => null],
    ],
    'njuskalo-web' => [
        'list' => ['njuskalo-list.html' => 'zagreb'],
        'detail' => ['njuskalo-detail.html' => 'zagreb'],
    ],
];

// Fields whose values are listed in full, by city: location levels, district, rooms, floor, seller type.
const DIMENSIONS = [
    'oglasnik' => ['location.depth', 'location.l1', 'location.l2', 'location.l3', 'location.l4',
        'param.re_flat_room_number', 'param.re_floor_number', 'user.type', 'price.placeholder'],
    'index' => ['countyName', 'cityName', 'settlementName', 'summary.numberOfRooms', 'numberOfRooms', 'flatFloorPosition',
        'floorPosition', 'legalEntity', 'rentPriceType', 'priceType', 'isPreciseLocation'],
    'njuskalo-app' => ['location', 'abstract.floor', 'user.isAdOwnerResidentialSeller', 'isPriceOnRequest', 'hidePrice',
        'userType', 'kv.Lokacija:', 'kv.Broj soba:', 'kv.Kat:', 'contact.adOwnerIsResidentialSeller.isAdOwnerResidentialSeller'],
    'njuskalo-web' => ['location', 'abstract.floor', 'abstract.Lokacija', 'isOwnerResidentialSeller', 'isPriceOnRequest'],
];

const FLOOR = '/\bkat\b|prizem|suteren|potkrov|visoko|mezanin|podrum/iu';

// Each decoder returns [id => record] for one saved response; a record is a nested array of the fields as the
// source has them, with lists of objects reshaped into named fields where the name is in the data.
function records(string $source, string $kind, string $file): array
{
    $raw = file_get_contents($file);
    $out = [];
    if ($source === 'oglasnik') {
        foreach (oglasnik_ads($raw) as $ad) {
            foreach ($ad['details'] ?? [] as $group) {
                foreach ($group['params'] ?? [] as $p) { $ad['param'][$p['slug'] ?? $p['name']] = $p['formattedText'] ?? $p['value']; }
            }
            $levels = [];
            foreach ($ad['location'] ?? [] as $i => $l) { $levels["l$i"] = "{$l['name']} ({$l['id']})"; }
            $ad['location.depth'] = count($levels);
            $ad['location'] = $levels;
            $ad['price.placeholder'] = isset($ad['price']['value']) && $ad['price']['value'] <= 1;
            $ad['phones'] = count($ad['phones'] ?? []);
            unset($ad['details'], $ad['searchable']);
            $out[$ad['id']] = $ad;
        }
    } elseif ($source === 'index') {
        $d = turbo_decode($raw);
        if ($kind === 'list') {
            foreach ($d['routes/seo-page']['data']['data']['listing']['ads'] ?? [] as $ad) { $out[$ad['code']] = $ad; }
        } else {
            $x = $d['routes/ad-detail']['data'];
            $out[$x['ad']['code']] = $x['ad'] + ['seller' => $x['seller']];
        }
    } elseif ($source === 'njuskalo-app') {
        $d = json_decode($raw, true);
        $inc = [];
        foreach ($d['included'] ?? [] as $r) { $inc[$r['type'] . ':' . $r['id']] = $r; }
        $rel = fn (array $r, string $name) => $inc[($r['relationships'][$name]['data']['type'] ?? '') . ':' . ($r['relationships'][$name]['data']['id'] ?? '')] ?? null;
        if ($kind === 'list') {
            foreach ($d['data'] as $ad) {
                $a = $ad['attributes'];
                $a['highlights'] = array_column($a['highlights'] ?? [], 'label', 'id');
                $a['abstract'] = abstracts($a['abstract'] ?? []);
                $a['user'] = $rel($ad, 'user')['attributes'] ?? null;
                $a['badges'] = array_column($ad['relationships']['badges']['data'] ?? [], 'id');
                $out[$ad['id']] = $a;
            }
        } else {
            $a = $d['data']['attributes'];
            $label = fn (?array $r) => $r['attributes']['label'] ?? null;
            foreach ($d['included'] as $r) {
                if ($r['type'] === 'key-value-display-element') {
                    $key = 'kv.' . $label($rel($r, 'key'));
                    for ($n = 2; array_key_exists($key, $a); $n++) { $key = preg_replace('/#\d+$/', '', $key) . "#$n"; }
                    $a[$key] = $label($rel($r, 'value'));
                }
                match ($r['type']) {
                    'price-display-element' => $a['price'] = $r['attributes'],
                    'contact-info-display-element' => $a['contact'] = $r['attributes'],
                    'dial-phone-number-action' => $a['phones'] = count($r['attributes']['phoneNumbers'] ?? []),
                    'map-action' => $a['map'] = $rel($r, 'currentClassified')['attributes'] ?? null,
                    'text-display-element' => str_starts_with($r['id'], 'expandable-text') ? $a['description'] = $label($r) : null,
                    default => null,
                };
            }
            $a['media'] = count(array_filter($d['included'], fn ($r) => $r['type'] === 'mediaItem'));
            $out[$d['data']['id']] = $a;
        }
    } elseif ($source === 'njuskalo-web') {
        $s = njuskalo_state($raw);
        if ($kind === 'list') {
            $pd = $s['browseListings']['pageData'];
            foreach (['regularListings' => false, 'promotedListings' => true] as $key => $promoted) {
                foreach ($pd[$key] ?? [] as $l) {
                    $l['abstract'] = abstracts($l['abstracts'] ?? []);
                    $l['highlights'] = array_column($l['highlights'] ?? [], 'value', 'id');
                    unset($l['abstracts']);
                    $out[$l['id']] = $l + ['promoted' => $promoted];
                }
            }
        } else {
            $l = $s['listingDetail']['pageData']['listing'];
            $out[$l['id']] = $l;
        }
    }
    return $out;
}

// Njuškalo's abstracts are a list of short texts; name them by caption, or by what they look like.
function abstracts(array $list): array
{
    $out = [];
    foreach ($list as $x) {
        $v = $x['value'] ?? null;
        $name = $x['caption'] ?? (preg_match('/m²|m2/u', (string) $v) ? 'area' : (preg_match(FLOOR, (string) $v) ? 'floor' : 'other'));
        $out[isset($out[$name]) ? "$name#2" : $name] = $v;
    }
    return $out;
}

// Flatten to path => the values at that path, arrays included. The elements of a list are under "key[]".
function flatten(mixed $v, string $path, array &$out): void
{
    if ($path !== '') { $out[$path][] = $v; }
    if (is_array($v)) {
        foreach ($v as $k => $x) { flatten($x, array_is_list($v) ? "{$path}[]" : ($path === '' ? (string) $k : "$path.$k"), $out); }
    }
}

function type_of(mixed $v): string
{
    return match (true) {
        $v === null => 'null',
        is_array($v) => $v === [] ? 'empty' : (array_is_list($v) ? 'list' : 'object'),
        is_string($v) && is_numeric($v) => 'numstr',
        default => get_debug_type($v),
    };
}

function short(mixed $v): string
{
    $s = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
    $s = str_replace("\n", '\n', $s);
    return mb_strlen($s) > 40 ? mb_substr($s, 0, 40) . '…' : $s;
}

function counts(array $values): string
{
    arsort($values);
    return implode(', ', array_map(fn ($v, $n) => short($v) . " $n", array_keys($values), $values));
}

$only = $argv[1] ?? null;
foreach (FILES as $source => $kinds) {
    if ($only !== null && $only !== $source) { continue; }
    foreach ($kinds as $kind => $globs) {
        $records = [];
        $files = 0;
        $dupes = 0;
        foreach ($globs as $glob => $city) {
            foreach (glob(DIR . "/$glob") as $file) {
                $files++;
                $c = $city ?? basename(dirname($file));
                foreach (records($source, $kind, $file) as $id => $r) {
                    if (isset($records[$id])) { $dupes++; continue; }
                    $records[$id] = ['city' => $c, 'fields' => $r];
                }
            }
        }
        $n = count($records);
        $byCity = array_count_values(array_column($records, 'city'));
        echo "\n== $source $kind: $n records from $files files ($dupes repeated ids skipped); ", counts($byCity), "\n";
        $stats = [];
        foreach ($records as $rec) {
            $flat = [];
            flatten($rec['fields'], '', $flat);
            foreach ($flat as $path => $values) {
                $s = &$stats[$path];
                $s['present'] = ($s['present'] ?? 0) + 1;
                $s['nullRecords'] = ($s['nullRecords'] ?? 0) + (int) !array_filter($values, fn ($v) => $v !== null);
                $s['emptyRecords'] = ($s['emptyRecords'] ?? 0) + (int) !array_filter($values, fn ($v) => $v !== null && $v !== '' && $v !== []);
                foreach ($values as $v) {
                    $s['types'][type_of($v)] = ($s['types'][type_of($v)] ?? 0) + 1;
                    if (is_int($v) || is_float($v)) {
                        $s['min'] = min($s['min'] ?? $v, $v);
                        $s['max'] = max($s['max'] ?? $v, $v);
                    }
                    if (!is_array($v)) {
                        $key = is_bool($v) ? var_export($v, true) : ($v === null ? 'null' : (string) $v);
                        $s['values'][$key] = ($s['values'][$key] ?? 0) + 1;
                    }
                }
                unset($s);
            }
        }
        ksort($stats, SORT_NATURAL);
        printf("%-58s %9s %5s %5s  %s\n", 'field', 'present', 'null', 'blank', 'types, range, repeated values');
        foreach ($stats as $path => $s) {
            $info = implode('/', array_keys($s['types']));
            if (isset($s['min'])) { $info .= " [{$s['min']}..{$s['max']}]"; }
            $distinct = count($s['values'] ?? []);
            if ($distinct > 0 && $distinct <= 8 && $distinct < array_sum($s['values']) / 2) { $info .= ': ' . counts($s['values']); }
            elseif ($distinct > 0) { $info .= " ($distinct distinct)"; }
            printf("%-58s %4d/%-4d %5d %5d  %s\n", mb_strimwidth($path, 0, 58), $s['present'], $n, $s['nullRecords'], $s['emptyRecords'], $info);
        }
        foreach (DIMENSIONS[$source] as $dim) {
            $line = [];
            foreach ($records as $rec) {
                $flat = [];
                flatten($rec['fields'], '', $flat);
                foreach ($flat[$dim] ?? [] as $v) {
                    $key = is_bool($v) ? var_export($v, true) : ($v === null ? 'null' : (string) $v);
                    $line[$rec['city']][$key] = ($line[$rec['city']][$key] ?? 0) + 1;
                }
            }
            if ($line === []) { continue; }
            echo "-- $dim\n";
            foreach ($line as $city => $values) { echo "   $city: ", counts($values), "\n"; }
        }
    }
}
