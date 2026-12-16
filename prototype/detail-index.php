<?php
// Inventory of Index's ad detail (the ad URL with ".data", turbo-stream), over every saved detail response.
// Prints: the samples and their cost, every field of routes/ad-detail with its fill rate and shape, the site's own
// attribute schema (data.category) with the fill rate of each attribute, the comparison with the list, the signals
// of a listing that is gone, and the paths that hold personal data.
// Never prints a description, a title or a value of the seller: only counts, shapes, enum values and numbers.
// Reads out/ only, no network. Usage: php prototype/detail-index.php > prototype/out/details/index/inventory.out
require __DIR__ . '/../vendor/autoload.php';

use App\Scraper\Index\TurboStream;

const OUT = __DIR__ . '/out';

// Strings whose values are printed in full: enums and place names of the ad, never anything of the seller.
const SHOWN = ['/^ad\.(module|category|priceCurrency|countryName|countyName|cityName|settlementName|locationName)$/',
    '/^ad\.permutiveData\.(module|categories\[\]|location\[\])$/', '/^ad\.redirectData\.(module|category|categoryLv1Id)$/',
    '/^(gaName|moduleSlug|categorySlug|ownerVerifyReason)$/', '/^seo\.structuredData\[\d\]\.(@context|@type|offers\.@type|offers\.availability|offers\.itemCondition|itemListElement\[\d\]\.@type)$/',
    '/^ad\.sharingConfiguration\.(header|description)$/', '/^seller\.(countryName)$/'];

// The floor scale of ListingData from flatFloorPosition: the option titles of data.category, and docs/sources/index.md.
function floor_of(int $position): ?float
{
    return match (true) {
        31 === $position => -1.0,
        1 === $position => 0.0,
        2 === $position => 0.5,
        $position >= 3 && $position <= 27 => (float) ($position - 2),
        28 === $position => 100.0,
        29 === $position => 100.5,
        30 === $position => 101.0,
        default => null,
    };
}

function shape_of(mixed $v): string
{
    return match (true) {
        null === $v => 'null',
        is_bool($v) => 'bool',
        is_int($v) => 'int',
        is_float($v) => 'float',
        is_array($v) => array_is_list($v) ? 'list' : 'object',
        1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v) => 'uuid',
        1 === preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/', $v) => 'datetime',
        1 === preg_match('#^https?://#', $v) => 'url',
        '' === $v => 'empty',
        default => 'text',
    };
}

/** Leaf paths: a list of scalars is "path[]" => the list, a list of objects is walked as "path[0]", "path[1]"... */
function flatten(mixed $value, string $path, array &$out): void
{
    if (is_array($value) && [] !== $value && (!array_is_list($value) || is_array($value[0] ?? null))) {
        if (array_is_list($value)) {
            $out["$path#"] = count($value);
            foreach ($value as $i => $item) {
                flatten($item, "{$path}[$i]", $out);
            }
            return;
        }
        foreach ($value as $k => $v) {
            flatten($v, '' === $path ? (string) $k : "$path.$k", $out);
        }
        return;
    }
    if (is_array($value)) {
        $out["$path#"] = count($value);
        foreach ($value as $item) {
            $out["{$path}[]"][] = $item;
        }
        return;
    }
    $out[$path] = $value;
}

function filled(mixed $v): bool
{
    return null !== $v && '' !== $v && [] !== $v;
}

function km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371.0;
    $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
    return 2 * $r * asin(sqrt($a));
}

// ---- Samples: one per listing, the newest response of a code wins.
$files = array_merge(glob(OUT . '/cities/*/index-detail.data'), glob(OUT . '/raw/d[0-9].data'), glob(OUT . '/details/index/*.data'));
$samples = $statuses = [];
foreach ($files as $file) {
    $raw = file_get_contents($file);
    $head = is_file("$file.headers") ? file_get_contents("$file.headers") : '';
    $status = preg_match('/^HTTP\S* (\d{3})/', $head, $m) ? (int) $m[1] : 0;
    $statuses[$status] = ($statuses[$status] ?? 0) + 1;
    if (200 !== $status || !str_starts_with($raw, '[')) {
        $samples['non-200 ' . basename($file)] = ['file' => $file, 'status' => $status, 'bytes' => strlen($raw), 'head' => $head];
        continue;
    }
    $data = TurboStream::decode($raw)['routes/ad-detail']['data'];
    preg_match('/^date: (.+)$/mi', $head, $date);
    $meta = is_file(substr($file, 0, -5) . '.meta.json') ? json_decode(file_get_contents(substr($file, 0, -5) . '.meta.json'), true) : null;
    $code = (string) $data['ad']['code'];
    $samples[$code] = ['file' => substr($file, strlen(OUT) + 1), 'status' => $status, 'bytes' => strlen($raw), 'wire' => $meta['bytes_on_wire'] ?? null,
        'request' => $meta['request'] ?? null, 'fetched' => new DateTimeImmutable(trim($date[1] ?? 'now')), 'data' => $data, 'head' => $head];
}
$ok = array_filter($samples, static fn (array $s): bool => isset($s['data']));
$n = count($ok);

echo "# Samples\n\n";
echo count($files) . " responses, $n listings with a 200 detail. Status codes: " . json_encode($statuses) . "\n";
foreach (['cities/' => 'cities, one each', 'raw/' => 'Zagreb, saved earlier', 'details/index/' => 'Zagreb, fetched for this'] as $prefix => $label) {
    echo sprintf("  %-15s %2d  (%s)\n", $prefix, count(array_filter($ok, static fn (array $s): bool => str_starts_with($s['file'], $prefix))), $label);
}
$bytes = array_column($ok, 'bytes');
sort($bytes);
$wire = array_values(array_filter(array_column($ok, 'wire')));
sort($wire);
echo sprintf("Body bytes: min %d, median %d, max %d. On the wire (gzip, %d with a meta file): min %s, median %s, max %s.\n",
    $bytes[0], $bytes[intdiv(count($bytes), 2)], end($bytes), count($wire), $wire[0] ?? '-', $wire[intdiv(count($wire), 2)] ?? '-', end($wire) ?: '-');
$sent = array_values(array_filter(array_column($ok, 'request'), static fn (?array $r): bool => is_array($r) && count($r) > 1));
echo 'Request headers sent: ' . json_encode(array_slice($sent[0] ?? [], 1), JSON_UNESCAPED_SLASHES) . "\n";
$respHeaders = [];
foreach ($ok as $s) {
    foreach (explode("\n", $s['head']) as $line) {
        if (preg_match('/^([a-z0-9-]+): (.*)$/i', trim($line), $m)) {
            $respHeaders[strtolower($m[1])]['set-cookie' === strtolower($m[1]) ? strtok($m[2], '=') . '=…' : $m[2]] = true;
        }
    }
}
foreach (['content-type', 'cache-control', 'set-cookie', 'x-remix-response', 'cf-cache-status', 'content-encoding'] as $h) {
    echo "  response $h: " . implode(' | ', array_keys($respHeaders[$h] ?? ['(none)' => 1])) . "\n";
}
$keys = [];
foreach ($ok as $s) {
    $keys[implode(',', array_keys($s['data']))] = ($keys[implode(',', array_keys($s['data']))] ?? 0) + 1;
}
echo 'Keys of routes/ad-detail.data: ' . json_encode($keys) . "\n";
$seconds = array_column(array_filter(array_map(static fn (string $f): ?array => json_decode((string) file_get_contents($f), true), glob(OUT . '/details/index/*.meta.json'))), 'seconds');
sort($seconds);
echo sprintf("Seconds a request: min %.2f, median %.2f, max %.2f (%d)\n", $seconds[0], $seconds[intdiv(count($seconds), 2)], end($seconds), count($seconds));
$share = array_map(static fn (array $s): float => strlen(json_encode($s['data']['category'], JSON_UNESCAPED_UNICODE)) / strlen(json_encode($s['data'], JSON_UNESCAPED_UNICODE)), $ok);
echo sprintf("data.category as a share of routes/ad-detail.data, as JSON: %.0f%% to %.0f%%\n", 100 * min($share), 100 * max($share));
$schemas = array_count_values(array_map(static fn (array $s): string => md5(json_encode($s['data']['category'])), $ok));
echo 'Distinct data.category (the attribute schema): ' . count($schemas) . "\n\n";

// ---- Attribute schema of the category, by field.
$schema = [];
foreach (reset($ok)['data']['category']['groups'] as $group) {
    foreach ($group['attributes'] ?? [] as $a) {
        $schema[$a['field']] = ['group' => $group['name'], 'title' => $a['title'] ?? $a['label'] ?? '', 'type' => $a['type'] ?? $group['type'], 'unit' => $a['unit'] ?? '', 'options' => array_column($a['options'] ?? [], 'title', 'value')];
    }
    foreach ($group['attributeGroups'] ?? [] as $sub) {
        foreach ($sub['attributes'] as $a) {
            $schema[$a['field']] = ['group' => "{$group['name']} > {$sub['name']}", 'title' => $a['title'], 'type' => 'Flag', 'unit' => '', 'options' => []];
        }
    }
}
foreach (reset($ok)['data']['category']['section'] as $a) {
    $schema[$a['field']] ??= ['group' => 'section', 'title' => $a['label'], 'type' => $a['type'], 'unit' => $a['unit'] ?? '', 'options' => array_column($a['options'] ?? [], 'title', 'value')];
}

// ---- Every field.
$paths = [];
foreach ($ok as $code => $s) {
    $flat = [];
    $data = $s['data'];
    unset($data['category'], $data['breadcrumbs']);
    flatten($data, '', $flat);
    foreach ($flat as $path => $v) {
        $p = &$paths[$path];
        $p['present'] = ($p['present'] ?? 0) + 1;
        $values = str_ends_with($path, '[]') ? $v : [$v];
        $p['filled'] = ($p['filled'] ?? 0) + (array_filter($values, filled(...)) ? 1 : 0);
        foreach ($values as $x) {
            $p['shapes'][shape_of($x)] = true;
            if (is_int($x) || is_float($x)) {
                $p['min'] = min($p['min'] ?? $x, $x);
                $p['max'] = max($p['max'] ?? $x, $x);
            }
            if (is_string($x) && !in_array(shape_of($x), ['uuid', 'datetime', 'empty'], true)) {
                $p['len'][] = mb_strlen($x);
            }
            if (is_scalar($x) || null === $x) {
                $p['values'][var_export($x, true)] = ($p['values'][var_export($x, true)] ?? 0) + 1;
            }
        }
        unset($p);
    }
}
ksort($paths);
echo "# Fields of routes/ad-detail.data ($n listings; data.category and breadcrumbs left out)\n\n";
echo "path | present | filled | shape | values\n";
foreach ($paths as $path => $p) {
    $shown = (bool) array_filter(SHOWN, static fn (string $re): bool => 1 === preg_match($re, $path));
    $shapes = implode('/', array_keys($p['shapes'] ?? []));
    $values = '';
    $distinct = $p['values'] ?? [];
    $strings = array_intersect(array_keys($p['shapes'] ?? []), ['text', 'url']);
    if (str_ends_with($path, '#')) {
        $values = "count {$p['min']}..{$p['max']}";
    } elseif (([] !== $strings || str_starts_with($path, 'seller.') && isset($p['shapes']['float'])) && !$shown) {
        $values = isset($p['len']) ? sprintf('length %d..%d, %d distinct', min($p['len']), max($p['len']), count($distinct)) : count($distinct) . ' distinct, not shown';
    } elseif (count($distinct) <= 12 && !in_array('uuid', array_keys($p['shapes'] ?? []), true) && !in_array('datetime', array_keys($p['shapes'] ?? []), true)) {
        arsort($distinct);
        $field = preg_replace('/^ad\./', '', $path);
        $labels = $schema[$field]['options'] ?? [];
        $values = implode(', ', array_map(static fn (string $k, int $c): string => $k . (isset($labels[trim($k, "'")]) ? ' "' . $labels[trim($k, "'")] . '"' : '') . " ×$c", array_keys($distinct), $distinct));
    } elseif (isset($p['min'])) {
        $values = "{$p['min']}..{$p['max']}, " . count($distinct) . ' distinct';
    } else {
        $values = count($distinct) . ' distinct';
    }
    echo "$path | {$p['present']} | {$p['filled']} | $shapes | $values\n";
}

// ---- The site's attribute schema, with the fill rate of each attribute in ad.
echo "\n# Attributes of data.category (the site's form for flats for rent), filled in ad\n\n";
echo "field | group | title | type | unit | filled | values\n";
foreach ($schema as $field => $a) {
    $p = $paths["ad.$field"] ?? $paths["ad.{$field}[]"] ?? null;
    $values = [];
    foreach ($p['values'] ?? [] as $k => $c) {
        if ('NULL' !== $k) {
            $values[] = $k . (isset($a['options'][trim($k, "'")]) ? ' "' . $a['options'][trim($k, "'")] . '"' : '') . " ×$c";
        }
    }
    if (in_array($field, ['description', 'exchangeDescription', 'propertyCode'], true)) {
        $values = [isset($p['len']) ? 'length ' . min($p['len']) . '..' . max($p['len']) : ''];
    }
    echo sprintf("%s | %s | %s | %s | %s | %d | %s\n", $field, $a['group'], $a['title'], $a['type'], $a['unit'], $p['filled'] ?? 0, implode(', ', $values));
}
echo "\nListings with at least one attribute filled, by group of the form:\n";
$groups = [];
foreach ($schema as $field => $a) {
    $groups[$a['group']][] = $field;
}
$groups['Vrsta parkinga, with numberOfParkingSpaces'] = [...$groups['Više informacija > Vrsta parkinga'], 'numberOfParkingSpaces'];
$groups['balcony, loggia or terrace, with their areas'] = [...$groups['Više informacija > Balkon/Lođa/Terasa'], 'balconyArea', 'loggiaArea', 'terraceArea'];
$groups['heating: heatingSystem or a heating flag'] = ['heatingSystem', 'underfloorHeating', 'wallHeating', 'fireplace', 'cityHeating'];
foreach ($groups as $group => $fields) {
    $c = count(array_filter($ok, static fn (array $s): bool => [] !== array_filter($fields, static fn (string $f): bool => filled($s['data']['ad'][$f] ?? null))));
    echo sprintf("  %-55s %2d\n", $group, $c);
}
$known = array_merge(array_keys($schema), ['postedTime', 'id', 'favoriteCount', 'code', 'module', 'category', 'smartLink', 'creatorId', 'status', 'renewalTime',
    'expirationPeriod', 'externalUrl', 'is18Old', 'cityId', 'countryId', 'countyId', 'settlementId', 'title', 'images', 'floorPlans', 'price', 'priceM2',
    'previousPrice', 'priceReductionPercentage', 'videoUrl', 'isPromoted', 'premiumPromotionSlot', 'promotionStartDate', 'promotionExpirationDate',
    'promotionPackageId', 'hasPhones', 'latitude', 'longitude', 'isPreciseLocation', 'featuredProperty', 'priceCurrency', 'rentPriceType', 'validDataGuarantee',
    'legalEntity', 'hasActionSticker', 'countryName', 'countyName', 'cityName', 'settlementName', 'locationName', 'locationScope', 'locationAreas',
    'settlementLatitude', 'settlementLongitude', 'permutiveData', 'redirectData', 'sharingConfiguration']);
$adFields = [];
foreach ($ok as $s) {
    foreach ($s['data']['ad'] as $k => $v) {
        if (!in_array($k, $known, true)) {
            $adFields[$k][] = $v;
        }
    }
}
echo "\nFields of ad that are neither in the schema nor read above: ";
echo json_encode(array_map(static fn (array $v): string => count(array_filter($v, filled(...))) . ' filled, values ' . json_encode(array_count_values(array_map(static fn ($x): string => var_export($x, true), $v))), $adFields)) . "\n";

// ---- Comparison with the list.
$rows = [];
foreach (json_decode(file_get_contents(OUT . '/details/index/list.json'), true) as $row) {
    $rows[$row['external_id']] = $row + ['from' => 'app database'];
}
// The other samples: the same ad in the saved list pages, normalized as IndexAdapter::toListingData() does.
foreach (array_merge(glob(OUT . '/cities/*/index-list*.data'), glob(OUT . '/raw/s[0-9].data')) as $file) {
    $raw = file_get_contents($file);
    if (!str_starts_with($raw, '[')) {
        continue;
    }
    foreach (TurboStream::decode($raw)['routes/seo-page']['data']['data']['listing']['ads'] ?? [] as $ad) {
        $code = (string) $ad['code'];
        if (!isset($ok[$code]) || isset($rows[$code])) {
            continue;
        }
        $point = null !== $ad['latitude'] && $ad['latitude'] > 42 && $ad['latitude'] < 47;
        $rows[$code] = ['from' => 'list page', 'price_eur' => 1 === $ad['rentPriceType'] && $ad['price'] > 1 ? (int) round($ad['price']) : null,
            'area_m2' => ($ad['summary']['area'] ?? 0) > 1 ? $ad['summary']['area'] : null,
            'rooms' => isset($ad['summary']['numberOfRooms']) ? min(5.0, (float) $ad['summary']['numberOfRooms']) : null, 'floor' => null,
            'lat' => $point ? $ad['latitude'] : null, 'lon' => $point ? $ad['longitude'] : null,
            'location_precision' => $point ? ($ad['isPreciseLocation'] ? 'exact' : 'approximate') : null, 'private_seller' => (int) !$ad['legalEntity'],
            'published_at' => $ad['postedTime'] == $ad['renewalTime'] ? null : $ad['postedTime'], 'bumped_at' => $ad['renewalTime'] ?? $ad['postedTime'], 'why' => 'city sample',
            'images' => $ad['images'], 'photo_url' => isset($ad['images'][0]) ? 'https://www.index.hr/oglasi/api/image/direct/' . $ad['images'][0] : null];
    }
}
$cmp = [];
$note = static function (string $field, string $verdict, string $code, string $detail = '') use (&$cmp): void {
    $cmp[$field][$verdict][] = '' === $detail ? $code : "$code ($detail)";
};
// Whole seconds: the detail has milliseconds, the app's columns do not.
$utc = static fn (?string $t): ?DateTimeImmutable => null === $t ? null : new DateTimeImmutable('@' . new DateTimeImmutable($t, new DateTimeZone('UTC'))->getTimestamp());
foreach ($ok as $code => $s) {
    $code = (string) $code;
    if (!isset($rows[$code])) {
        $note('row', 'no list row', $code);
        continue;
    }
    $r = $rows[$code];
    $ad = $s['data']['ad'];
    $pairs = [
        'price' => [$r['price_eur'], 1 === ($ad['rentPriceType'] ?? null) && ($ad['price'] ?? 0) > 1 ? (int) round($ad['price']) : null],
        'area' => [null === $r['area_m2'] ? null : (float) $r['area_m2'], isset($ad['area']) && $ad['area'] > 1 ? (float) $ad['area'] : null],
        'rooms' => [null === $r['rooms'] ? null : (float) $r['rooms'], isset($ad['numberOfRooms']) ? (float) $ad['numberOfRooms'] : null],
        'floor' => [$r['floor'], isset($ad['flatFloorPosition']) ? floor_of($ad['flatFloorPosition']) : null],
        'private seller' => [(bool) $r['private_seller'], isset($ad['legalEntity']) ? 'legalEntity=' . var_export($ad['legalEntity'], true) : null],
        'precision' => [$r['location_precision'], isset($ad['latitude']) && $ad['latitude'] > 42 ? (($ad['isPreciseLocation'] ?? false) ? 'exact' : 'approximate') : null],
    ];
    foreach ($pairs as $field => [$list, $detail]) {
        $verdict = match (true) {
            null === $list && null === $detail => 'both empty',
            null === $list => 'detail only',
            null === $detail => 'list only',
            'private seller' === $field => ($list === ('legalEntity=1' === $detail) ? 'agree, legalEntity 1 is private and 2 is not' : "differ: list private=" . var_export($list, true) . ", detail $detail"),
            $list == $detail => 'equal',
            default => 'differ',
        };
        $note($field, $verdict, $code, 'differ' === $verdict ? "list $list, detail $detail" : '');
    }
    $listPoint = null !== $r['lat'] ? [(float) $r['lat'], (float) $r['lon']] : null;
    $detailPoint = isset($ad['latitude']) && $ad['latitude'] > 42 ? [$ad['latitude'], $ad['longitude']] : null;
    if (null !== $listPoint && null !== $detailPoint) {
        $d = km($listPoint[0], $listPoint[1], $detailPoint[0], $detailPoint[1]) * 1000;
        $note('point', $d < 1 ? 'equal (< 1 m)' : 'differ', $code, $d < 1 ? '' : sprintf('%.0f m', $d));
    } else {
        $note('point', null === $listPoint ? (null === $detailPoint ? 'both empty' : 'detail only') : 'list only', $code);
    }
    if (isset($ad['settlementLatitude'], $detailPoint)) {
        $d = km($ad['settlementLatitude'], $ad['settlementLongitude'], $detailPoint[0], $detailPoint[1]) * 1000;
        $note('point vs settlement centre', ($d < 1 ? 'equal (< 1 m)' : ($d < 1000 ? 'under 1 km' : 'over 1 km')) . ', ' . (($ad['isPreciseLocation'] ?? false) ? 'exact' : 'approximate'), $code,
            sprintf('%.0f m, %s', $d, ($ad['isPreciseLocation'] ?? false) ? 'exact' : 'approximate'));
    }
    $cover = isset($ad['images'][0]) ? 'https://www.index.hr/oglasi/api/image/direct/' . $ad['images'][0] : null;
    $note('cover photo', $cover === $r['photo_url'] ? 'equal' : 'differ', $code);
    if (isset($r['images'])) {
        $note('all photos (list page samples)', $r['images'] === $ad['images'] ? 'same list' : 'differ', $code, sprintf('list %d, detail %d', count($r['images']), count($ad['images'])));
    }
    $posted = $utc($ad['postedTime'] ?? null);
    $listPublished = $utc($r['published_at']);
    $note('published', match (true) {
        null === $listPublished => 'list empty, detail has postedTime',
        $listPublished == $posted => 'equal',
        default => 'differ',
    }, $code, null !== $listPublished && $listPublished != $posted ? 'list ' . $listPublished->format('c') . ', detail ' . $posted?->format('c') : '');
    $renewal = $utc($ad['renewalTime'] ?? $ad['postedTime'] ?? null);
    $bumped = $utc($r['bumped_at']);
    $note('bumped (renewalTime ?? postedTime)', $renewal == $bumped ? 'equal' : 'differ', $code, $renewal == $bumped ? '' : 'list ' . $bumped->format('c') . ', detail ' . $renewal?->format('c'));
    if (null !== $posted && null !== $renewal) {
        $days = ($renewal->getTimestamp() - $posted->getTimestamp()) / 86400;
        $note('renewal after first publication', null === ($ad['renewalTime'] ?? null) ? 'never renewed' : ($days > 30 ? 'over 30 days' : 'within 30 days'), $code, sprintf('%.0f days', $days));
    }
}
echo "\n# Detail against the list ($n listings; Zagreb rows from the app database, the others from the saved list page)\n\n";
foreach ($cmp as $field => $verdicts) {
    echo "$field:\n";
    foreach ($verdicts as $verdict => $codes) {
        echo sprintf("  %-38s %2d", $verdict, count($codes)) . (in_array(preg_replace('/, (exact|approximate)$/', '', $verdict), ['differ', 'over 1 km', 'under 1 km', 'over 30 days', 'within 30 days', 'never renewed'], true) ? '  ' . implode(', ', $codes) : '') . "\n";
    }
}

// ---- What the typed values would be.
echo "\n# Normalization\n\n";
$count = static function (array $values): string {
    $c = array_count_values(array_map(static fn ($v): string => (string) $v, $values));
    arsort($c);
    return json_encode($c, JSON_UNESCAPED_UNICODE);
};
$col = static fn (callable $f): array => array_values(array_filter(array_map($f, $ok), static fn ($v): bool => null !== $v));
echo 'depositAmount / price (months of rent): ' . $count($col(static fn (array $s) => isset($s['data']['ad']['depositAmount']) ? round($s['data']['ad']['depositAmount'] / $s['data']['ad']['price'], 2) . ($s['data']['ad']['price'] <= 1 ? ' (price placeholder)' : '') : null)) . "\n";
echo 'billsPrice / price: ' . $count($col(static fn (array $s) => isset($s['data']['ad']['billsPrice']) ? round($s['data']['ad']['billsPrice'] / $s['data']['ad']['price'], 2) : null)) . "\n";
echo 'includedBills with billsPrice: ' . $count($col(static fn (array $s) => isset($s['data']['ad']['includedBills']) ? 'includedBills, billsPrice ' . var_export($s['data']['ad']['billsPrice'] ?? null, true) : null)) . "\n";
foreach (['yearBuilt', 'structuralRemodelYear'] as $f) {
    echo "$f as a year in Europe/Zagreb: " . $count($col(static fn (array $s) => isset($s['data']['ad'][$f]) ? new DateTimeImmutable($s['data']['ad'][$f])->setTimezone(new DateTimeZone('Europe/Zagreb'))->format('Y') : null)) . "\n";
    echo "$f, the time of day in Europe/Zagreb: " . $count($col(static fn (array $s) => isset($s['data']['ad'][$f]) ? new DateTimeImmutable($s['data']['ad'][$f])->setTimezone(new DateTimeZone('Europe/Zagreb'))->format('m-d H:i') : null)) . "\n";
}
echo 'numberOfRooms of the detail against rooms of the list: ' . $count($col(static fn (array $s) => isset($rows[(string) $s['data']['ad']['code']]) ? 'detail ' . $s['data']['ad']['numberOfRooms'] . ' / list ' . $rows[(string) $s['data']['ad']['code']]['rooms'] : null)) . "\n";
echo 'flatFloorPosition by flatType: ' . $count($col(static fn (array $s) => 'flatType ' . ($s['data']['ad']['flatType'] ?? '-') . ', floor ' . (isset($s['data']['ad']['flatFloorPosition']) ? 'yes' : 'no'))) . "\n";
echo 'Two shapes of ad (makeId is present on some): ' . $count($col(static fn (array $s) => sprintf('makeId %s, legalEntity %d, expirationPeriod %d, floorPosition %s',
    isset($s['data']['ad']['makeId']) ? 'yes' : 'no', $s['data']['ad']['legalEntity'], $s['data']['ad']['expirationPeriod'],
    !isset($s['data']['ad']['floorPosition']) ? 'none' : ($s['data']['ad']['floorPosition'] === ($s['data']['ad']['flatFloorPosition'] ?? null) ? '= flatFloorPosition' : '!= flatFloorPosition')))) . "\n";
echo 'numberOfFloors with flatFloorPosition: ' . $count($col(static fn (array $s) => isset($s['data']['ad']['numberOfFloors']) ? 'numberOfFloors ' . $s['data']['ad']['numberOfFloors'] . ', flatFloorPosition ' . ($s['data']['ad']['flatFloorPosition'] ?? '-') : null)) . "\n";
echo 'Promotion now (isPromoted) against promotionExpirationDate: ' . $count($col(static fn (array $s) => 'isPromoted ' . var_export($s['data']['ad']['isPromoted'], true) . ', expiration ' . (null === ($s['data']['ad']['promotionExpirationDate'] ?? null) ? 'none' : (new DateTimeImmutable($s['data']['ad']['promotionExpirationDate']) > $s['fetched'] ? 'future' : 'past')))) . "\n";
// Words in the description, counted only: what a seller writes as text instead of in the form.
$words = ['deposit' => '/polog|depozit|kaucij/iu', 'utilities' => '/režij/iu', 'pets' => '/ljubim|kućn\w* ljub|pas\b|mač/iu', 'available from' => '/useljiv|slobod\w* od|dostup\w* od|od \d{1,2}\.\s?\d{1,2}\./iu',
    'air conditioning' => '/klim/iu', 'parking' => '/parking|garaž|parkirn/iu', 'balcony or terrace' => '/balkon|teras|lođ/iu', 'elevator' => '/lift|dizal/iu', 'heating' => '/grijan|toplan|plin/iu',
    'furnished' => '/namješt|opremlj/iu', 'energy class' => '/energ\w* razred|energetsk/iu', 'floor' => '/\bkat\b|katu\b|prizem|potkrov/iu', 'students' => '/student/iu'];
echo "Descriptions that mention (of $n):\n";
foreach ($words as $what => $re) {
    echo sprintf("  %-20s %2d\n", $what, count(array_filter($ok, static fn (array $s): bool => 1 === preg_match($re, $s['data']['ad']['description'] ?? ''))));
}

// ---- Signals that a listing is gone.
echo "\n# Gone signals\n\n";
foreach (['ad.status', 'ad.redirectData.status', 'hidden', 'ad.expirationPeriod', 'seo.structuredData[0].offers.availability', 'isOwnAd', 'own', 'ownerVerifyReason'] as $path) {
    echo "$path: " . json_encode($paths[$path]['values'] ?? null, JSON_UNESCAPED_SLASHES) . "\n";
}
$expired = [];
foreach ($ok as $code => $s) {
    $ad = $s['data']['ad'];
    $from = $utc($ad['renewalTime'] ?? $ad['postedTime']);
    $ends = $from->modify('+' . ($ad['expirationPeriod'] ?? 0) . ' days');
    $left = ($ends->getTimestamp() - $s['fetched']->getTimestamp()) / 86400;
    $expired[$left < 0 ? 'past renewal + expirationPeriod' : ($left < 14 ? 'under 14 days left' : '14 days or more left')][] = sprintf('%s (%.0f)', $code, $left);
}
foreach ($expired as $k => $v) {
    echo sprintf("%-32s %2d  %s\n", $k, count($v), 'past renewal + expirationPeriod' === $k || 'under 14 days left' === $k ? implode(', ', $v) : '');
}
foreach ($samples as $key => $s) {
    if (!isset($s['data'])) {
        $body = (string) file_get_contents($s['file']);
        $redirect = str_starts_with($body, '[') ? TurboStream::decode($body) : null;
        $to = $redirect['args'][0]['redirect'] ?? null;
        $code = basename($s['file'], '.data');
        echo "$key: HTTP {$s['status']}, {$s['bytes']} bytes, " . (null === $to ? 'not a redirect' : sprintf('%s with status %s to %s, %s',
            $redirect['__plugin'], $redirect['args'][0]['status'] ?? '?', str_ends_with($to, "/$code") ? 'the same code' : 'another path',
            str_contains($s['head'], 'HTTP') && str_contains((string) json_encode(json_decode(file_get_contents(OUT . '/details/index/list.json'), true)), '\/oglas\/' . basename(dirname($to)) . '\/' . $code) ? 'the same slug' : 'another slug than the URL in the app')) . "\n";
    }
}

// ---- Listings picked as gone or near the end of their period: out/details/index/gone/, not counted above.
echo "\n# Gone candidates and the expiry rule (details/index/gone/)\n\n";
$rows = array_column(json_decode(file_get_contents(OUT . '/details/index/gone/list.json'), true), null, 'external_id');
foreach (glob(OUT . '/details/index/gone/*.data') as $file) {
    $code = basename($file, '.data');
    $head = file_get_contents("$file.headers");
    $meta = json_decode(file_get_contents(OUT . "/details/index/gone/$code.meta.json"), true);
    preg_match('/^content-type: (.*)$/m', $head, $type);
    $decoded = TurboStream::decode(file_get_contents($file));
    $line = sprintf('%s HTTP %d, %d bytes, %s, x-remix-response %s, why "%s": ', $code, $meta['status'], $meta['bytes_body'], trim($type[1] ?? '-'),
        str_contains($head, 'x-remix-response: yes') ? 'yes' : 'no', $rows[$code]['why']);
    $error = $decoded['routes/ad-detail']['error'] ?? null;
    if (null !== $error) {
        [$data, $status, $text] = $error['args'];
        $line .= sprintf('routes/ad-detail.error is %s(%d, "%s") with data keys %s, %s', $error['__plugin'], $status, $text,
            json_encode(array_keys($data)), json_encode(array_map(static fn ($v) => is_array($v) ? array_keys($v) : $v, $data)));
    } else {
        $ad = $decoded['routes/ad-detail']['data']['ad'];
        $ends = $utc($ad['renewalTime'] ?? $ad['postedTime'])->modify("+{$ad['expirationPeriod']} days");
        $line .= sprintf('status %d, legalEntity %d, expirationPeriod %d, renewal %s, %s days left by the rule', $ad['status'], $ad['legalEntity'],
            $ad['expirationPeriod'], null === $ad['renewalTime'] ? 'none' : 'set', $ad['expirationPeriod'] > 9999 ? 'unlimited' : round(($ends->getTimestamp() - strtotime($meta['fetched_at'])) / 86400));
    }
    echo $line, "\n";
}

// ---- Personal data.
echo "\n# Personal data: paths and how many listings fill them (values never printed)\n\n";
$email = '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i';
$phone = '/(?:\+385|00385|\b0)[\s\/.-]*\d{1,2}[\s\/.-]*\d{3}[\s\/.-]*\d{3,4}\b/';
$pattern = [];
foreach ($ok as $s) {
    $flat = [];
    flatten($s['data'], '', $flat);
    foreach ($flat as $path => $v) {
        foreach ((array) $v as $x) {
            if (!is_string($x) || str_starts_with($path, 'category.') || 'text' !== shape_of($x) || str_contains($path, 'image')) {
                continue;
            }
            foreach (['email' => $email, 'phone' => $phone] as $kind => $re) {
                if (preg_match($re, $x)) {
                    $pattern["$path ($kind pattern)"] = ($pattern["$path ($kind pattern)"] ?? 0) + 1;
                }
            }
        }
    }
}
foreach (['seller.username', 'seller.avatar', 'seller.street', 'seller.houseNumber', 'seller.zipCode', 'seller.settlementName', 'seller.cityName',
    'seller.latitude', 'seller.description', 'seller.websiteUrl', 'seller.facebookUrl', 'seller.instagramUrl', 'seller.registrationDate', 'seller.id',
    'ad.creatorId', 'seller.storeGalleryPhotos[]', 'seller.workingHoursWorkingDay', 'ad.hasPhones', 'seller.hasPhones', 'ad.description', 'ad.title', 'ad.images[]'] as $path) {
    $by = ['private' => 0, 'business' => 0];
    foreach ($ok as $s) {
        $flat = [];
        flatten($s['data'], '', $flat);
        $v = $flat[$path] ?? null;
        if (str_ends_with($path, '[]') ? [] !== array_filter((array) $v, filled(...)) : filled($v)) {
            ++$by[1 === $s['data']['ad']['legalEntity'] ? 'private' : 'business'];
        }
    }
    echo "$path: " . ($paths[$path]['filled'] ?? 0) . " filled ({$by['private']} private, {$by['business']} business)\n";
}
foreach ($pattern as $k => $c) {
    echo "$k: $c listings\n";
}
