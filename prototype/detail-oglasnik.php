<?php
// Inventory of the whole ad object of Oglasnik's list pages: every field, how full, its value shapes, what the
// app stores of it, and where the object disagrees with itself. Oglasnik has no detail request: the list page
// carries the ad as the ad page shows it (docs/sources/oglasnik.md, "Detail").
//
// No network. Reads the saved pages in out/ and, when given, a copy of the app's response archive with its
// database:
//   docker compose cp app:/app/var/data/responses/oglasnik /tmp/ogl/
//   for f in dev.db dev.db-wal dev.db-shm; do docker compose cp app:/app/var/data/$f /tmp/ogl/; done
//   php prototype/detail-oglasnik.php /tmp/ogl/oglasnik /tmp/ogl/dev.db > prototype/out/detail-oglasnik.txt
//
// Prints counts, labels of the site's own fields and lengths. Never a description, a title, a name, a phone or
// an address.

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\Labels;
use App\Source\ListingData;
use App\Source\Oglasnik\OglasnikAdapter;
use App\Source\RawResponse;
use App\Source\Source;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\JsonStreamer\JsonStreamReader;

require dirname(__DIR__) . '/vendor/autoload.php';

[, $archiveDir, $dbPath] = $argv + [null, null, null];

// Paths whose values are personal data or listing text: only their fill and length are printed.
const PRIVATE_PATHS = ['/^title$/', '/^description$/', '/^user\.(name|slug|shop_title|id)$/', '/^phones/',
    '/^param\.parameter_[45]\.(value|formattedText)$/', '/^media\[\]\./', '/^location\[\]\.point/'];

// ---- 1. The responses: the archive (joined with fetch_response) and the saved pages in out/.

$responses = [];
if (null !== $archiveDir && null !== $dbPath) {
    $db = new PDO('sqlite:' . $dbPath);
    $rows = $db->query("SELECT r.id, r.url, r.status, r.headers, r.body_sha256, r.fetched_at FROM fetch_response r
        JOIN fetch_run u ON u.id = r.run_id JOIN source_place p ON p.id = u.place_id
        WHERE p.source = 'oglasnik' ORDER BY r.fetched_at, r.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $file = glob("$archiveDir/*/{$row['body_sha256']}.gz")[0] ?? null;
        if (null === $file) {
            fwrite(STDERR, "no body for response {$row['id']}\n");
            continue;
        }
        $responses[] = ['origin' => 'archive', 'url' => $row['url'], 'status' => (int) $row['status'],
            'headers' => array_map(fn ($v) => implode(', ', $v), json_decode($row['headers'], true)),
            'fetchedAt' => new DateTimeImmutable($row['fetched_at'], new DateTimeZone('UTC')),
            'gz' => filesize($file), 'body' => gzdecode(file_get_contents($file))];
    }
}
$saved = array_merge(glob(__DIR__ . '/out/oglasnik-*.html'), glob(__DIR__ . '/out/cities/*/oglasnik-list*.html'),
    glob(__DIR__ . '/out/series/oglasnik/*.html'));
foreach ($saved as $file) {
    $headers = [];
    $status = 0;
    foreach (is_file("$file.headers") ? file("$file.headers", FILE_IGNORE_NEW_LINES) : [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ': ')) {
            [$k, $v] = explode(': ', $line, 2);
            $headers[strtolower($k)] = $v;
        }
    }
    $body = file_get_contents($file);
    // The saved pages do not keep their URL: the place is the first place filter in the page's own links.
    preg_match('#f%5B4%5D%5B(\d+)%5D=true|f\[4\]\[(\d+)\]=true#', $body, $m);
    // A page without one is of the whole country, which is place 1 in location[].
    $place = ($m[1] ?? '') ?: ($m[2] ?? '') ?: '1';
    $responses[] = ['origin' => 'out', 'url' => "https://oglasnik.hr/stanovi-najam?f%5B4%5D%5B$place%5D=true&sort=newest",
        'status' => $status ?: 200, 'headers' => $headers, 'fetchedAt' => new DateTimeImmutable($headers['date'] ?? '@' . filemtime($file)),
        'gz' => strlen(gzencode($body, 6)), 'body' => $body];
}
usort($responses, fn ($a, $b) => $a['fetchedAt'] <=> $b['fetchedAt']);

// ---- 2. Decode every response with the app's adapter (what the app stores) and as whole objects.

$adapter = new OglasnikAdapter(new MockHttpClient(), JsonStreamReader::create());
$endOfObject = new ReflectionMethod(OglasnikAdapter::class, 'endOfObject');
$location = new Location(LocationKind::County, 'x', 'manual:x');

$latest = [];       // id => the newest observation: ['ad' => array, 'item' => ?ListingData, 'at' => fetchedAt, 'ref' => bool]
$history = [];      // id => list of [fetchedAt, price, params hash, expire, publish, sort_date]
$cost = [];
$skipped = $shopKeys = 0;
foreach ($responses as $r) {
    $cost[] = ['raw' => strlen($r['body']), 'gz' => $r['gz'], 'status' => $r['status'], 'origin' => $r['origin']];
    parse_str((string) parse_url($r['url'], PHP_URL_QUERY), $query);
    $placeId = (string) array_key_first($query['f'][4] ?? ['' => 1]);
    $items = [];
    if (200 === $r['status'] && '' !== $placeId) {
        $page = $adapter->parse(new RawResponse($r['url'], $r['status'], [], $r['body']), new SourcePlace(Source::Oglasnik, $placeId, 'x', null, $location));
        foreach ($page->items as $item) {
            $items[$item->externalId] = $item;
        }
        $skipped += count($page->skipped);
    }
    // The same flight text that OglasnikAdapter::parse() reads, decoded whole.
    $flight = '';
    foreach (array_slice(explode('self.__next_f.push([1,"', $r['body']), 1) as $part) {
        $flight .= json_decode('"' . substr($part, 0, (int) strpos($part, '"])')) . '"');
    }
    $cost[array_key_last($cost)] += ['flight' => strlen($flight), 'ads' => 0];
    // A seller's block outside the ads (a featured shop): its contact keys, counted.
    $shopKeys += preg_match_all('#"slug":"/trgovina/[^"]*","image":"[^"]*","description":"[^"]*","intro":"[^"]*","phone":"[^"]*","email":"[^"]*"#', $flight);
    for ($at = 0; false !== $start = strpos($flight, '"ad":{"id":', $at); $at = $end) {
        $end = $endOfObject->invoke(null, $flight, $start + 5);
        $ad = json_decode(substr($flight, $start + 5, $end - $start - 5), true, 512, JSON_THROW_ON_ERROR);
        ++$cost[array_key_last($cost)]['ads'];
        $ref = is_string($ad['description'] ?? null) && preg_match('/^\$([0-9a-f]+)$/', $ad['description'], $m);
        if ($ref && preg_match('/(?:^|\n)' . $m[1] . ':T([0-9a-f]+),/', $flight, $row, PREG_OFFSET_CAPTURE)) {
            $ad['description'] = substr($flight, $row[0][1] + strlen($row[0][0]), hexdec($row[1][0]));
        }
        $id = $ad['id'];
        $history[$id][] = [$r['fetchedAt'], $ad['price']['value'] ?? null, md5(json_encode($ad['details'])), $ad['expire'] ?? null, $ad['publish'] ?? null, $ad['sort_date'] ?? null, md5(json_encode($ad['media'])), md5((string) $ad['description'])];
        $latest[$id] = ['ad' => $ad, 'item' => $items[(string) $id] ?? null, 'at' => $r['fetchedAt'], 'ref' => $ref, 'place' => $placeId];
    }
}

$n = count($latest);
$obs = array_sum(array_map('count', $history));
$archived = count(array_filter($responses, fn ($r) => 'archive' === $r['origin']));
printf("%d responses (%d from the archive, %d saved in out/), %d ad objects, %d distinct ads. Counts below are of the %d distinct ads, each in its newest copy.\n",
    count($responses), $archived, count($responses) - $archived, $obs, $n, $n);
printf("The app's parser skipped %d ads.\n", $skipped);
printf("Shop blocks with phone and email outside the ads: %d in %d responses.\n\n", $shopKeys, count($responses));

// ---- 3. Every path of the object.

function isFilled(mixed $v): bool
{
    return null !== $v && '' !== $v && [] !== $v && '$undefined' !== $v;
}

/** The leaves of an ad, by path. details[].params[] and list[] are keyed by their slug; a repeated slug is a list. */
function leaves(array $ad): array
{
    $out = [];
    $walk = function (mixed $v, string $path) use (&$walk, &$out): void {
        if (is_array($v) && [] !== $v) {
            foreach ($v as $k => $w) {
                $walk($w, $path . (array_is_list($v) ? '[]' : ('' === $path ? '' : '.') . $k));
            }
        } else {
            $out[$path][] = $v;
        }
    };
    foreach ($ad as $key => $value) {
        if ('details' === $key) {
            foreach ($value as $group) {
                foreach ($group['params'] as $p) {
                    foreach (['value', 'formattedText', 'name', 'typeId'] as $f) {
                        $out["param.{$p['slug']}.$f"][] = $p[$f] ?? null;
                    }
                    $out["param.{$p['slug']}.group"][] = $group['group'];
                }
            }
        } elseif ('list' === $key) {
            foreach ($value as $p) {
                $out["list.{$p['slug']}.value"][] = $p['value'] ?? null;
            }
        } else {
            $walk($value, $key);
        }
    }

    return $out;
}

function shape(mixed $v): string
{
    return match (true) {
        is_string($v) && is_numeric($v) => 'numeric string',
        is_string($v) && 1 === preg_match('/^\d\d\.\d\d\.\d{4} \d\d:\d\d:\d\d$/', $v) => 'date "d.m.Y H:i:s"',
        is_string($v) && 1 === preg_match('/^\d{4}-\d\d-\d\d$/', $v) => 'date "Y-m-d"',
        is_string($v) && str_starts_with($v, 'https://') => 'URL',
        is_string($v) => 'string',
        default => get_debug_type($v),
    };
}

$paths = [];
foreach ($latest as $id => $o) {
    foreach (leaves($o['ad']) as $path => $values) {
        $p = &$paths[$path];
        $p['ads'] = ($p['ads'] ?? 0) + 1;
        $filled = array_values(array_filter($values, 'isFilled'));
        $p['filled'] = ($p['filled'] ?? 0) + ([] !== $filled ? 1 : 0);
        $p['perAd'][] = count($filled);
        foreach ($values as $v) {
            $p['shapes'][shape($v)] = true;
            if (is_scalar($v) || null === $v) {
                $p['values'][json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] = ($p['values'][json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] ?? 0) + 1;
            }
            if (is_string($v)) {
                $p['len'][] = mb_strlen($v);
            }
            if (is_numeric($v)) {
                $p['num'][] = (float) $v;
            }
        }
        unset($p);
    }
}
ksort($paths);
echo "== Paths: ads that have the path / ads where it is filled, of $n; value shapes; values when there are 25 or fewer\n";
foreach ($paths as $path => $p) {
    $p['values'] ??= [];
    $private = array_filter(PRIVATE_PATHS, fn ($re) => preg_match($re, $path));
    $line = sprintf('%-42s %4d %4d  %s', $path, $p['ads'], $p['filled'], implode('|', array_keys($p['shapes'])));
    if (max($p['perAd']) > 1) {
        $line .= sprintf('  values per ad %d-%d', min($p['perAd']), max($p['perAd']));
    }
    if (isset($p['len'])) {
        $line .= sprintf('  length %d-%d', min($p['len']), max($p['len']));
    }
    if (isset($p['num']) && count($p['values']) > 25 && !$private) {
        $line .= sprintf('  range %s..%s', min($p['num']), max($p['num']));
    }
    $line .= sprintf('  %d distinct', count($p['values']));
    if (!$private && count($p['values']) <= 25) {
        arsort($p['values']);
        $line .= ': ' . implode(', ', array_map(fn ($v, $c) => "{$v}×$c", array_keys($p['values']), $p['values']));
    }
    echo $line, "\n";
}

// ---- 4. What the app stores, and where the object disagrees with itself.

echo "\n== What the app stores (ListingData from OglasnikAdapter::parse) against the object\n";
$c = array_fill_keys(['noLocation', 'descNewline', 'sortEq', 'nameNumeric', 'phoneIsName', 'expired', 'pointPlaces',  'item',  'rooms', 'roomsTitle', 'roomsTitleDiffers', 'roomsTitleHigher', 'area', 'areaTitle', 'areaTitleDiffers', 'areaSearchableDiffers',
    'areaRounded', 'floor', 'floorRange', 'price', 'pricePlaceholder', 'priceEurText', 'private', 'publishEq', 'publishBefore', 'publishAfter',
    'pointLeaf', 'descRef', 'descHtml', 'listEqParams'], 0);
$typeCounts = $productCounts = $publishGap = $expireDays = $leafPoints = $decimals = $roomPairs = $unreadFloors = $mediaCount = $mediaHosts = $slugShapes = $phoneShapes = $descLength = [];
$zagreb = new DateTimeZone('Europe/Zagreb');
foreach ($latest as $id => $o) {
    $ad = $o['ad'];
    $item = $o['item'];
    $params = [];
    foreach ($ad['details'] as $g) {
        foreach ($g['params'] as $p) {
            $params[$p['slug']] = $p['value'];
        }
    }
    $c['item'] += null !== $item ? 1 : 0;
    $rooms = isset($params['re_flat_room_number']) ? Labels::rooms($params['re_flat_room_number']) : null;
    $c['rooms'] += null !== $rooms ? 1 : 0;
    $roomsTitle = Labels::roomsInTitle($ad['title']);
    if (null !== $roomsTitle) {
        ++$c['roomsTitle'];
        if (null !== $rooms && $roomsTitle !== $rooms) {
            ++$c['roomsTitleDiffers'];
            $roomPairs["{$params['re_flat_room_number']} / $roomsTitle"] = ($roomPairs["{$params['re_flat_room_number']} / $roomsTitle"] ?? 0) + 1;
            $c['roomsTitleHigher'] += $roomsTitle > $rooms ? 1 : 0;
        }
    }
    $area = isset($params['re_total_area']) ? (float) $params['re_total_area'] : null;
    $c['area'] += $area > 1 ? 1 : 0;
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:m2|m²|kvadrat)/iu', $ad['title'], $m)) {
        ++$c['areaTitle'];
        $c['areaTitleDiffers'] += null !== $area && abs((float) str_replace(',', '.', $m[1]) - $area) >= 1 ? 1 : 0;
    }
    $searchable = $ad['searchable']['re_total_area'] ?? null;
    $c['areaSearchableDiffers'] += null !== $area && null !== $searchable && (float) $searchable !== $area ? 1 : 0;
    $c['areaRounded'] += null !== $area && floor($area) !== $area ? 1 : 0;
    $floor = isset($params['re_floor_number']) ? Labels::floor($params['re_floor_number']) : null;
    $c['floor'] += null !== $floor ? 1 : 0;
    if (null === $floor && isset($params['re_floor_number'])) {
        $unreadFloors[$params['re_floor_number']] = ($unreadFloors[$params['re_floor_number']] ?? 0) + 1;
    }
    $c['floorRange'] += null !== $floor && $floor[0] !== $floor[1] ? 1 : 0;
    $price = $ad['price']['value'];
    $c['price'] += $price > 1 ? 1 : 0;
    $c['pricePlaceholder'] += $price <= 1 ? 1 : 0;
    $c['priceEurText'] += (int) preg_replace('/\D/', '', $ad['price']['eur'] ?? '') === $price ? 1 : 0;
    $typeCounts[$ad['user']['type']] = ($typeCounts[$ad['user']['type']] ?? 0) + 1;
    $productCounts["{$ad['product']}/{$ad['product_tier']}"] = ($productCounts["{$ad['product']}/{$ad['product_tier']}"] ?? 0) + 1;
    $publish = DateTimeImmutable::createFromFormat('d.m.Y H:i:s', $ad['publish'], $zagreb);
    $gap = $ad['sort_date'] - $publish->getTimestamp();
    $c[0 === $gap ? 'publishEq' : ($gap > 0 ? 'publishBefore' : 'publishAfter')]++;
    if (0 !== $gap) {
        $publishGap[] = $gap;
    }
    $expire = DateTimeImmutable::createFromFormat('d.m.Y H:i:s', $ad['expire'], $zagreb);
    $days = (int) round(($expire->getTimestamp() - $ad['sort_date']) / 86400);
    $bucket = match (true) { $days <= 31 => 'up to 31', $days <= 60 => '32-60', $days <= 120 => '61-120', $days <= 365 => '121-365', default => 'over 365' };
    $expireDays[$bucket] = ($expireDays[$bucket] ?? 0) + 1;
    $c['expired'] += $expire < $o['at'] ? 1 : 0;
    $c['sortEq'] += $ad['sort'] === $ad['sort_date'] ? 1 : 0;
    if ([] === $ad['location']) {
        ++$c['noLocation'];
    } else {
        $leaf = end($ad['location']);
        $leafPoints[$leaf['id']][] = $leaf['point']['lat'] . ',' . $leaf['point']['lon'];
        $places = strlen(rtrim(explode('.', $leaf['point']['lat'])[1] ?? '', '0'));
        $decimals[$places] = ($decimals[$places] ?? 0) + 1;
    }
    $c['descRef'] += $o['ref'] ? 1 : 0;
    $c['descHtml'] += preg_match('/<[a-z]+[\s>\/]/i', $ad['description']) ? 1 : 0;
    $c['descNewline'] += str_contains($ad['description'], "\n") ? 1 : 0;
    $descLength[] = mb_strlen($ad['description']);
    $mediaCount[] = count($ad['media']);
    foreach ($ad['media'] as $m) {
        foreach ($m as $size => $url) {
            $pattern = $size . ' ' . preg_replace(['#^(https?://[^/]+/[^/]+/).*#'], ['$1…'], $url);
            $mediaHosts[$pattern] = ($mediaHosts[$pattern] ?? 0) + 1;
        }
    }
    $slug = preg_replace('#^(/[^/]+/).*#', '$1…', $ad['user']['slug']) . ' ' . $ad['user']['type'];
    $slugShapes[$slug] = ($slugShapes[$slug] ?? 0) + 1;
    $c['nameNumeric'] += preg_match('/^[\d\s+\/-]{6,}$/', $ad['user']['name']) ? 1 : 0;
    foreach ($ad['phones'] as $phone) {
        $shape = preg_replace('/\d/', '9', $phone);
        $phoneShapes[$shape] = ($phoneShapes[$shape] ?? 0) + 1;
        $c['phoneIsName'] += preg_replace('/\D/', '', $phone) === preg_replace('/\D/', '', $ad['user']['name']) ? 1 : 0;
    }
    $listed = array_column($ad['list'], 'value', 'slug');
    $c['listEqParams'] += array_intersect_key($params, $listed) == $listed ? 1 : 0;
}
printf("parsed by the app: %d of %d (the rest are outside the searched place or have no link)\n", $c['item'], $n);
printf("rooms: re_flat_room_number gives a number for %d. The title names rooms for %d; of those with both, %d differ, %d of them with more rooms in the title.\n",
    $c['rooms'], $c['roomsTitle'], $c['roomsTitleDiffers'], $c['roomsTitleHigher']);
printf("area: re_total_area > 1 for %d, with decimals for %d. searchable.re_total_area differs from it for %d. The title names an area for %d; it differs by 1 m² or more for %d.\n",
    $c['area'], $c['areaRounded'], $c['areaSearchableDiffers'], $c['areaTitle'], $c['areaTitleDiffers']);
printf("floor: re_floor_number read for %d, as a range for %d.\n", $c['floor'], $c['floorRange']);
printf("price: price.value > 1 for %d, a placeholder 0 or 1 for %d. price.eur names the same number for %d.\n", $c['price'], $c['pricePlaceholder'], $c['priceEurText']);
ksort($typeCounts);
printf("user.type: %s\n", json_encode($typeCounts, JSON_UNESCAPED_UNICODE));
printf("product/product_tier: %s\n", json_encode($productCounts, JSON_UNESCAPED_UNICODE));
$gaps = [];
foreach ($publishGap as $s) {
    $bucket = match (true) { $s < 3600 => 'under 1 h', $s < 3 * 3600 => '1-3 h', $s < 24 * 3600 => '3-24 h', default => 'over 1 day' };
    $gaps[$bucket] = ($gaps[$bucket] ?? 0) + 1;
}
printf("publish against sort_date (publish read in Europe/Zagreb): equal %d, before %d, after %d. Gaps: %s\n",
    $c['publishEq'], $c['publishBefore'], $c['publishAfter'], json_encode($gaps));
printf("expire minus sort_date, in days: %s\n", json_encode($expireDays));
$several = array_filter($leafPoints, fn ($points) => count($points) > 1);
printf("point: no location[] at all for %d. The narrowest level of location[] is one of %d places; %d of them hold 2 or more ads, and %d of those give the same point to all their ads (the centre of the place, not of the flat). Decimals of its latitude: %s\n",
    $c['noLocation'], count($leafPoints), count($several), count(array_filter($several, fn ($points) => 1 === count(array_unique($points)))), json_encode($decimals));
sort($descLength);
printf("description: a \$ref to a T-row in %d, an HTML tag in %d, a line break in %d. Length in characters: min %d, median %d, max %d.\n",
    $c['descRef'], $c['descHtml'], $c['descNewline'], $descLength[0], $descLength[intdiv($n, 2)], end($descLength));
sort($mediaCount);
printf("media[]: photos per ad min %d, median %d, max %d; none for %d. URL shapes: %s\n", $mediaCount[0], $mediaCount[intdiv($n, 2)], end($mediaCount),
    count(array_filter($mediaCount, fn ($x) => 0 === $x)), json_encode(array_slice((arsort($mediaHosts) ? $mediaHosts : []), 0, 8), JSON_UNESCAPED_SLASHES));
arsort($phoneShapes);
printf("user.slug and user.type: %s\n", json_encode($slugShapes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
printf("phones[]: shapes %s. A phone equals user.name for %d. user.name is a phone number for %d.\n", json_encode($phoneShapes), $c['phoneIsName'], $c['nameNumeric']);
arsort($roomPairs);
printf("rooms, re_flat_room_number / rooms in the title, where they differ: %s\n", json_encode($roomPairs, JSON_UNESCAPED_UNICODE));
printf("re_floor_number values that Labels::floor() does not read: %s\n", json_encode($unreadFloors, JSON_UNESCAPED_UNICODE));
printf("sort equals sort_date for %d. expire was already past when the response was fetched for %d.\n", $c['sortEq'], $c['expired']);
printf("list[] (the card) equals the same slugs of details[] in %d.\n", $c['listEqParams']);

// Free text that names what no parameter holds: counts only.
$mentions = ['deposit' => '/\b(polog|depozit|kaucij|jamčevin)/iu', 'utilities' => '/režij/iu', 'pets' => '/ljubim|\bpas\b|mač(ka|ke)/iu',
    'parking' => '/parking|garaž|parkirn/iu', 'balcony' => '/balkon|lođ|teras/iu', 'elevator' => '/\blift|dizal/iu',
    'air conditioning' => '/klima/iu', 'energy class' => '/energetsk|\benerg\. razred/iu', 'available from' => '/useljiv|slobod(an|no) od|dostupan od/iu',
    'total floors' => '/od\s+\d+\s+kat|\d+\s*\/\s*\d+\s*kat|katnic/iu', 'agency fee' => '/provizij|agencijsk/iu', 'phone' => '/(\+385|0)\s?\d{1,2}[\s\/-]?\d{3}[\s-]?\d{3,4}/',
    'email' => '/[\w.+-]+@[\w-]+\.[\w.]+/'];
echo "\n== Descriptions that mention, of $n (a regex hit, not a value)\n";
foreach ($mentions as $what => $re) {
    printf("%-16s %4d\n", $what, count(array_filter($latest, fn ($o) => is_string($o['ad']['description']) && preg_match($re, strip_tags($o['ad']['description'])))));
}

// ---- 5. The same ad across responses.

$seen = array_filter($history, fn ($h) => count($h) > 1);
$changed = array_fill_keys(['price', 'params', 'expire', 'publish', 'sort_date', 'media', 'description'], 0);
foreach ($seen as $h) {
    foreach (array_keys($changed) as $i => $key) {
        $changed[$key] += count(array_unique(array_column($h, $i + 1))) > 1 ? 1 : 0;
    }
}
printf("\n== The same ad in more than one response: %d ads. Ads where a field changed: %s\n", count($seen), json_encode($changed));

// ---- 6. Cost and headers.

$raw = array_column($cost, 'raw');
sort($raw);
$gz = array_column($cost, 'gz');
sort($gz);
$perAd = array_map(fn ($x) => $x['ads'] ? $x['raw'] / $x['ads'] : null, $cost);
$perAd = array_values(array_filter($perAd));
sort($perAd);
$statuses = array_count_values(array_column($cost, 'status'));
printf("\n== Cost: %d responses, status %s\n", count($cost), json_encode($statuses));
printf("raw body bytes: min %d, median %d, max %d. gzip: min %d, median %d, max %d.\n", $raw[0], $raw[intdiv(count($raw), 2)], end($raw), $gz[0], $gz[intdiv(count($gz), 2)], end($gz));
printf("raw bytes per ad: min %d, median %d, max %d. Flight text is %d%% of the raw body.\n", $perAd[0], $perAd[intdiv(count($perAd), 2)], end($perAd),
    round(100 * array_sum(array_column($cost, 'flight')) / array_sum($raw)));
$names = [];
foreach ($responses as $r) {
    foreach (array_keys($r['headers']) as $h) {
        $names[$h] = ($names[$h] ?? 0) + 1;
    }
}
ksort($names);
printf("response header names: %s\n", json_encode($names));
