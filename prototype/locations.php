<?php
// Location reference data, and how the sites' county, city, district and neighbourhood names match it.
//   fetch: DGU's open datasets (Upravne jedinice INSPIRE, Registar geografskih imena) and OpenStreetMap extracts
//          from Overpass into out/locations/, and Oglasnik's Zagreb location lists into out/cities/_locations/.
//          A file already on disk is not fetched again.
//   match: matches every name in the saved site samples and location lists against those datasets, per city
//          and source. Prints the report and writes it to out/locations/match.txt. No network.
// Usage: php prototype/locations.php fetch|match
require __DIR__ . '/http.php';
require __DIR__ . '/decode.php';

const OUT = __DIR__ . '/out';
const LOC = OUT . '/locations';
const CONTACT_UA = 'najam-stanova location prototype (https://github.com/alen127)';
// Another public instance (https://wiki.openstreetmap.org/wiki/Overpass_API#Public_Overpass_API_instances) can stand in when this one is busy.
define('OVERPASS', getenv('OVERPASS_URL') ?: 'https://overpass-api.de/api/interpreter');
const DGU_AU_ZIP = 'https://geoportal.dgu.hr/services/atom/INSPIRE_Administrative_Units_(AU).zip';
const DGU_RGI_WFS = 'https://rgi.dgu.hr/geoserver/wfshr/wfs';
// Registar geografskih imena feature types that name a place where people live, or an area of one.
const RGI_TYPES = ['županija', 'glavni grad', 'grad (jls)', 'općina', 'naselje', 'dio naselja',
    'dio gradskog naselja, gradska četvrt', 'selo', 'zaselak', 'područje'];
// slug => [name on the sites, county on the sites, OSM relation of the city's administrative boundary, DGU name of the city]
const CITIES = [
    'zagreb' => ['Zagreb', 'Grad Zagreb', 226224, 'Grad Zagreb'],
    'split' => ['Split', 'Splitsko-dalmatinska', 2826807, 'Split'],
    'rijeka' => ['Rijeka', 'Primorsko-goranska', 2260028, 'Rijeka'],
    'osijek' => ['Osijek', 'Osječko-baranjska', 8309777, 'Osijek'],
    'zadar' => ['Zadar', 'Zadarska', 5404230, 'Zadar'],
];

function download(string $file, string $url, ?string $post = null): void
{
    if (file_exists($file)) { return; }
    @mkdir(dirname($file), 0777, true);
    $fh = fopen("$file.part", 'w');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_USERAGENT => CONTACT_UA, CURLOPT_TIMEOUT => 1800,
        CURLOPT_ENCODING => ''] + ($post === null ? [] : [CURLOPT_POSTFIELDS => $post]));
    curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    fclose($fh);
    fwrite(STDERR, "$status " . filesize("$file.part") . " $url\n");
    if ($status !== 200) { throw new RuntimeException("HTTP $status for $url, response in $file.part"); }
    rename("$file.part", $file);
}

function write_csv(string $file, array $header, iterable $rows): void
{
    $fh = fopen($file, 'w');
    fputcsv($fh, $header, escape: '');
    foreach ($rows as $r) { fputcsv($fh, $r, escape: ''); }
    fclose($fh);
}

function read_csv(string $file): array
{
    $rows = array_map(fn ($l) => str_getcsv($l, escape: ''), file($file, FILE_IGNORE_NEW_LINES));
    $header = array_shift($rows);
    return array_map(fn ($r) => array_combine($header, $r), $rows);
}

// ETRS89-LAEA (EPSG:3035) northing and easting to WGS84 latitude and longitude, from the inverse formulas in
// IOGP Guidance Note 7-2, section 3.4.2. ETRS89 and WGS84 differ by less than a metre, which does not matter here.
function laea_to_wgs84(float $n, float $e): array
{
    static $c = null;
    if ($c === null) {
        $a = 6378137.0;
        $e2 = 0.00669438002290;
        $ecc = sqrt($e2);
        $q = fn (float $phi) => (1 - $e2) * (sin($phi) / (1 - $e2 * sin($phi) ** 2)
            - 1 / (2 * $ecc) * log((1 - $ecc * sin($phi)) / (1 + $ecc * sin($phi))));
        $phi0 = deg2rad(52);
        $qp = $q(M_PI / 2);
        $beta0 = asin($q($phi0) / $qp);
        $rq = $a * sqrt($qp / 2);
        $d = $a * cos($phi0) / (sqrt(1 - $e2 * sin($phi0) ** 2) * $rq * cos($beta0));
        $c = compact('e2', 'beta0', 'rq', 'd');
    }
    ['e2' => $e2, 'beta0' => $beta0, 'rq' => $rq, 'd' => $d] = $c;
    $x = $e - 4321000.0;
    $y = $n - 3210000.0;
    $rho = sqrt(($x / $d) ** 2 + ($d * $y) ** 2);
    $cc = 2 * asin($rho / (2 * $rq));
    $beta = asin(cos($cc) * sin($beta0) + $d * $y * sin($cc) * cos($beta0) / $rho);
    $lon = deg2rad(10) + atan2($x * sin($cc), $d * $rho * cos($beta0) * cos($cc) - $d ** 2 * $y * sin($beta0) * sin($cc));
    $lat = $beta + ($e2 / 3 + 31 * $e2 ** 2 / 180 + 517 * $e2 ** 3 / 5040) * sin(2 * $beta)
        + (23 * $e2 ** 2 / 360 + 251 * $e2 ** 3 / 3780) * sin(4 * $beta) + 761 * $e2 ** 3 / 45360 * sin(6 * $beta);
    return [rad2deg($lat), rad2deg($lon)];
}

// Area-weighted centroid of the exterior rings, in the projected (equal-area) coordinates the rings are in.
function centroid(array $rings): array
{
    $sa = $sx = $sy = 0.0;
    foreach ($rings as $ring) {
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            [$x0, $y0] = $ring[$i];
            [$x1, $y1] = $ring[$i + 1];
            $cross = $x0 * $y1 - $x1 * $y0;
            $sa += $cross;
            $sx += ($x0 + $x1) * $cross;
            $sy += ($y0 + $y1) * $cross;
        }
    }
    return [$sx / (3 * $sa), $sy / (3 * $sa)];
}

// Upravne jedinice INSPIRE: a 200 MB zip with one 600 MB GML file of every unit down to the census circle.
// Writes the counties, cities and municipalities (JLS) and settlements (naselja) with their centroid to
// dgu-au.csv, and the boundaries of the CITIES and their settlements to dgu-au-cities.geojson.
function dgu_au(): void
{
    $zip = LOC . '/dgu-au.zip';
    download($zip, DGU_AU_ZIP);
    if (file_exists(LOC . '/dgu-au.csv')) { return; }
    ini_set('memory_limit', '2G'); // a county's boundary has hundreds of thousands of points
    $names = array_column(CITIES, 3);
    $r = new XMLReader();
    $r->open("zip://$zip#AdministrativeUnit.gml", null, LIBXML_PARSEHUGE);
    $rows = [];
    $features = [];
    while ($r->read()) {
        if ($r->nodeType !== XMLReader::ELEMENT || $r->localName !== 'AdministrativeUnit') { continue; }
        $dom = new DOMDocument();
        $dom->appendChild($dom->importNode($r->expand(), true));
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('au', 'http://inspire.ec.europa.eu/schemas/au/4.0');
        $xp->registerNamespace('gml', 'http://www.opengis.net/gml/3.2');
        $xp->registerNamespace('gn', 'http://inspire.ec.europa.eu/schemas/gn/4.0');
        $xp->registerNamespace('base', 'http://inspire.ec.europa.eu/schemas/base/3.3');
        $xp->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
        $val = fn (string $q) => $xp->evaluate("string($q)");
        $level = $val('//au:nationalLevelName');
        if (!in_array($level, ['Županija', 'Jedinica lokalne samouprave', 'Naselje'], true)) { continue; }
        $id = preg_replace('/^AdministrativeUnit\./', '', $val('/*/@gml:id'));
        $name = $val('//au:name//gn:text');
        $parent = preg_replace('/^#AdministrativeUnit\./', '', $val('//au:upperLevelUnit/@xlink:href'));
        $parentName = $val('//au:upperLevelUnit/@xlink:title');
        // posList is "northing easting ...": EPSG:3035 has the axes in that order.
        $rings = [];
        foreach ($xp->query('//gml:exterior//gml:posList') as $pl) {
            $v = array_map('floatval', preg_split('/\s+/', trim($pl->textContent)));
            $rings[] = array_map(fn ($i) => [$v[$i + 1], $v[$i]], range(0, count($v) - 2, 2));
        }
        [$e, $n] = centroid($rings);
        [$lat, $lon] = laea_to_wgs84($n, $e);
        $rows[] = [$id, $val('//base:localId'), $val('//au:nationalCode'), $level, $name, $parent, $parentName,
            round($lat, 6), round($lon, 6)];
        if (($level === 'Jedinica lokalne samouprave' && in_array($name, $names, true))
            || ($level === 'Naselje' && in_array($parentName, $names, true))) {
            $coords = array_map(fn ($ring) => [array_map(function ($p) {
                [$la, $lo] = laea_to_wgs84($p[1], $p[0]);
                return [round($lo, 6), round($la, 6)];
            }, $ring)], $rings);
            $features[] = ['type' => 'Feature', 'properties' => compact('id', 'level', 'name', 'parent', 'parentName'),
                'geometry' => ['type' => 'MultiPolygon', 'coordinates' => $coords]];
        }
    }
    write_csv(LOC . '/dgu-au.csv', ['id', 'local_id', 'national_code', 'level', 'name', 'parent_id', 'parent_name', 'lat', 'lon'], $rows);
    file_put_contents(LOC . '/dgu-au-cities.geojson', json_encode(['type' => 'FeatureCollection', 'features' => $features],
        JSON_UNESCAPED_UNICODE));
    fwrite(STDERR, count($rows) . " units in dgu-au.csv, " . count($features) . " boundaries in dgu-au-cities.geojson\n");
}

// Registar geografskih imena: named points, one WFS request for the RGI_TYPES.
function dgu_rgi(): void
{
    if (file_exists(LOC . '/dgu-rgi.csv')) { return; }
    $json = LOC . '/dgu-rgi.json';
    $filter = 'vrstaobiljezja IN (' . implode(',', array_map(fn ($t) => "'$t'", RGI_TYPES)) . ')';
    download($json, DGU_RGI_WFS . '?' . http_build_query(['SERVICE' => 'WFS', 'REQUEST' => 'GetFeature', 'version' => '2.0.0',
        'typeNames' => 'wfshr:nippimenovanomjesto', 'outputFormat' => 'application/json', 'srsName' => 'EPSG:4326',
        'CQL_FILTER' => $filter]));
    $rows = array_map(fn ($f) => [$f['properties']['identifikator'], $f['properties']['vrstaobiljezja'],
        $f['properties']['geografskoime'], $f['properties']['status'],
        $f['geometry']['coordinates'][1], $f['geometry']['coordinates'][0]], json_decode(file_get_contents($json), true)['features']);
    write_csv(LOC . '/dgu-rgi.csv', ['id', 'type', 'name', 'status', 'lat', 'lon'], $rows);
    unlink($json);
}

// Overpass: the counties and cities of Croatia, then per city its administrative areas below the city and its
// place=* objects. One query at a time, 10 s apart, and a busy server (HTTP 429, 502, 504) is retried after
// 30, 60 and 120 s (https://dev.overpass-api.de/overpass-doc/en/preface/commons.html).
function osm(): void
{
    $queries = ['osm-hr.json' => '[out:json][timeout:180];area["ISO3166-1"="HR"][admin_level=2]->.hr;'
        . 'rel(area.hr)[boundary=administrative][admin_level~"^(4|7)$"];out tags center;'];
    foreach (CITIES as $slug => [, , $rel]) {
        $queries["osm-$slug.json"] = "[out:json][timeout:180];rel($rel)->.c;.c map_to_area->.a;(.c;"
            . 'rel(area.a)[boundary=administrative][admin_level~"^(8|9|10|11)$"];'
            . 'nwr(area.a)[place~"^(suburb|quarter|neighbourhood|city_block|village|hamlet|isolated_dwelling|locality|town|city)$"];'
            . ');out tags center;';
    }
    foreach ($queries as $file => $q) {
        if (file_exists(LOC . "/$file")) { continue; }
        foreach ([30, 60, 120, 0] as $backoff) {
            try {
                download(LOC . "/$file", OVERPASS, http_build_query(['data' => $q]));
                // A busy or broken instance can answer 200 with an HTML error page or a "remark".
                $d = json_decode(file_get_contents(LOC . "/$file"), true);
                if (!isset($d['elements']) || str_contains($d['remark'] ?? '', 'error')) {
                    rename(LOC . "/$file", LOC . "/$file.part");
                    throw new RuntimeException("HTTP 502 (an error in a 200 response) for $file");
                }
                break;
            } catch (RuntimeException $e) {
                if ($backoff === 0 || !preg_match('/HTTP (429|502|504) /', $e->getMessage())) { throw $e; }
                unlink(LOC . "/$file.part");
                sleep($backoff);
            }
        }
        sleep(10);
    }
}

// Oglasnik's Zagreb lists, as prototype/cities.php fetches them for other cities: the county's children are the
// city districts (gradske četvrti), and each district's children are its neighbourhoods.
function oglasnik_zagreb(): void
{
    $api = 'https://oglasnik.hr/bapi/location';
    $get = function (string $file, string $url): array {
        if (!file_exists($file)) {
            [$status, $h, $body] = polite_get($url);
            file_put_contents($file, $body);
            file_put_contents("$file.headers", implode("\n", $h));
            fwrite(STDERR, "$status " . strlen($body) . " $url\n");
        }
        return json_decode(file_get_contents($file), true);
    };
    $dir = OUT . '/cities/_locations';
    $county = current(array_filter($get("$dir/oglasnik-counties.json", "$api/county"), fn ($c) => $c['name'] === 'Grad Zagreb'));
    foreach ($get("$dir/oglasnik-county-{$county['id']}.json", "$api/county/{$county['id']}") as $district) {
        $get("$dir/oglasnik-city-{$district['id']}.json", "$api/county/{$district['id']}/city");
    }
}

// ---- match -----------------------------------------------------------------------------------------------------

function fold(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['č' => 'c', 'ć' => 'c', 'đ' => 'd', 'š' => 's', 'ž' => 'z', 'dž' => 'dz']);
    $s = (string) iconv('UTF-8', 'ASCII//TRANSLIT', $s);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

// The simple normalizations: the parts around " / ", the text in and outside parentheses, without a
// "- okolica" suffix, without the unit words the datasets add (županija, grad, općina, gradska četvrt, gradski
// kotar, mjesni odbor) and quotes, and "sv." as "sveti".
function variants(string $s): array
{
    $out = [$s];
    foreach (preg_split('#\s*/\s*#', $s) as $p) { $out[] = $p; }
    if (preg_match('/^(.*?)\s*\((.*)\)\s*$/', $s, $m)) { array_push($out, $m[1], $m[2]); }
    $more = [];
    foreach ($out as $v) {
        $more[] = preg_replace('/\s*-\s*okolica$/iu', '', $v);
        $more[] = preg_replace('/\s+županija$/iu', '', $v);
        $more[] = preg_replace('/^(grad|općina|gradska četvrt|gradski kotar|mjesni odbor)\s+/iu', '', $v);
        $more[] = preg_replace('/^sv\.\s*/iu', 'sveti ', $v);
    }
    return array_values(array_unique(array_filter(array_map('fold', array_merge($out, $more)), 'strlen')));
}

// Candidates: [name => [kinds]] for one dataset. Returns [tier, candidate, kinds of every candidate with that
// spelling] with tier exact, folded, normalized or near (edit distance 1, or 2 for names of 9 or more letters,
// 5 letters at least), or null.
function match_name(string $name, array $cands, array $index): ?array
{
    // The kinds are those of every candidate that shares a normalized spelling with the name.
    $hit = function (string $tier, array $names) use ($cands, $index, $name) {
        foreach (variants($name) as $v) { $names = array_merge($names, $tier === 'near' ? [] : $index['variant'][$v] ?? []); }
        $kinds = array_values(array_unique(array_merge(...array_map(fn ($c) => $cands[$c], array_unique($names)))));
        return [$tier, $names[0], $kinds];
    };
    if (isset($cands[$name])) { return $hit('exact', array_unique(array_merge([$name], $index['fold'][fold($name)] ?? []))); }
    if (isset($index['fold'][fold($name)])) { return $hit('folded', $index['fold'][fold($name)]); }
    foreach (variants($name) as $v) {
        if (isset($index['variant'][$v])) { return $hit('normalized', $index['variant'][$v]); }
    }
    $best = null;
    foreach ($index['variant'] as $v => $names) {
        foreach (variants($name) as $w) {
            $d = levenshtein($w, (string) $v);
            if ($d <= (strlen($w) >= 9 ? 2 : 1) && strlen($w) >= 5 && ($best === null || $d < $best[0])) { $best = [$d, $names]; }
        }
    }
    return $best ? $hit('near', $best[1]) : null;
}

function cand_index(array $cands): array
{
    $index = ['fold' => [], 'variant' => []];
    foreach (array_keys($cands) as $c) {
        $c = (string) $c;
        $index['fold'][fold($c)][] = $c;
        foreach (variants($c) as $v) { $index['variant'][$v][] = $c; }
    }
    return $index;
}

function point_in_rings(float $lon, float $lat, array $multipolygon): bool
{
    foreach ($multipolygon as $polygon) {
        $ring = $polygon[0];
        $in = false;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if (($yi > $lat) !== ($yj > $lat) && $lon < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi) { $in = !$in; }
        }
        if ($in) { return true; }
    }
    return false;
}

function osm_names(array $tags): array
{
    $names = [];
    foreach (['name', 'name:hr', 'official_name', 'alt_name', 'old_name', 'short_name', 'loc_name'] as $k) {
        foreach (explode(';', $tags[$k] ?? '') as $n) {
            if (trim($n) !== '') { $names[trim($n)] = $k === 'name' || $k === 'name:hr' ? '' : " ($k)"; }
        }
    }
    return $names;
}

// Per city: [dataset => [name => [kinds]]] for the districts and neighbourhoods.
function city_datasets(): array
{
    $au = read_csv(LOC . '/dgu-au.csv');
    $rgi = read_csv(LOC . '/dgu-rgi.csv');
    $geo = json_decode(file_get_contents(LOC . '/dgu-au-cities.geojson'), true)['features'];
    $out = [];
    foreach (CITIES as $slug => [, , , $dguName]) {
        $jls = current(array_filter($geo, fn ($f) => $f['properties']['level'] === 'Jedinica lokalne samouprave'
            && $f['properties']['name'] === $dguName));
        $ds = ['DGU AU' => [], 'DGU RGI' => [], 'OSM' => []];
        foreach ($au as $u) {
            if ($u['level'] === 'Naselje' && $u['parent_id'] === $jls['properties']['id']) { $ds['DGU AU'][$u['name']][] = 'naselje'; }
        }
        foreach ($rgi as $p) {
            if (point_in_rings((float) $p['lon'], (float) $p['lat'], $jls['geometry']['coordinates'])) { $ds['DGU RGI'][$p['name']][] = $p['type']; }
        }
        foreach (json_decode(file_get_contents(LOC . "/osm-$slug.json"), true)['elements'] as $e) {
            $t = $e['tags'] ?? [];
            $kind = isset($t['admin_level']) && ($t['boundary'] ?? '') === 'administrative' ? "admin_level={$t['admin_level']}" : "place={$t['place']}";
            foreach (osm_names($t) as $n => $via) { $ds['OSM'][$n][] = $kind . $via; }
        }
        $out[$slug] = array_map(fn ($d) => array_map(fn ($k) => array_values(array_unique($k)), $d), $ds);
    }
    return $out;
}

// Every name the sites give, from their location lists and from the ads in the saved lists:
// [[city, source, level, name, in list, ads]], level "district" for Zagreb's gradske četvrti.
function site_names(): array
{
    $rows = [];
    $add = function (string $city, string $source, string $level, string $name, bool $list) use (&$rows) {
        $name = trim($name);
        if ($name === '') { return; }
        $k = "$city|$source|$level|$name";
        $rows[$k] ??= [$city, $source, $level, $name, false, 0];
        $list ? $rows[$k][4] = true : $rows[$k][5]++;
    };
    $dir = OUT . '/cities/_locations';
    $json = fn (string $f) => file_exists($f) ? json_decode(file_get_contents($f), true) : null;
    $slugOf = fn (string $city): ?string => array_search($city, array_map(fn ($c) => $c[0], CITIES), true) ?: null;

    // Oglasnik lists: county => cities (for Zagreb, districts) => neighbourhoods.
    $counties = array_column($json("$dir/oglasnik-counties.json"), null, 'name');
    foreach (CITIES as $slug => [$cityName, $countyName]) {
        $children = $json("$dir/oglasnik-county-{$counties[$countyName]['id']}.json") ?? [];
        $parents = $slug === 'zagreb' ? $children : array_filter($children, fn ($c) => $c['name'] === $cityName);
        foreach ($parents as $p) {
            if ($slug === 'zagreb') { $add($slug, 'oglasnik', 'district', $p['name'], true); }
            // A district without children can answer 400 with an error object (Novi Zagreb, 7551).
            $list = $json("$dir/oglasnik-city-{$p['id']}.json") ?? [];
            foreach (array_is_list($list) ? $list : [] as $n) { $add($slug, 'oglasnik', 'neighbourhood', $n['name'], true); }
        }
    }
    // Oglasnik ads: location is Hrvatska, county, city (for Zagreb, district), neighbourhood.
    foreach (['oglasnik-zagreb.html' => 'zagreb'] + array_fill_keys(glob(OUT . '/cities/*/oglasnik-list.html'), null) as $f => $slug) {
        $file = str_starts_with($f, '/') ? $f : OUT . "/$f";
        $slug ??= basename(dirname($file));
        if (!isset(CITIES[$slug])) { continue; }
        foreach (oglasnik_ads(file_get_contents($file)) as $ad) {
            $l = array_column($ad['location'] ?? [], 'name');
            if ($slug === 'zagreb') {
                if (($l[1] ?? '') !== 'Grad Zagreb') { continue; }
                $add($slug, 'oglasnik', 'district', $l[2] ?? '', false);
            } elseif (($l[2] ?? '') !== CITIES[$slug][0]) { continue; }
            $add($slug, 'oglasnik', 'neighbourhood', $l[3] ?? '', false);
        }
    }

    // Index lists: level 1 county, 2 city (for Zagreb, district), 3 neighbourhood.
    $indexLists = ['zagreb' => OUT . '/raw/loc.json'];
    foreach (CITIES as $slug => $_) { $indexLists[$slug] ??= OUT . "/cities/$slug/index-locations.json"; }
    foreach ($indexLists as $slug => $f) {
        $cityName = CITIES[$slug][0];
        foreach ($json($f)['locations'] ?? [] as $l) {
            if ($slug === 'zagreb' && $l['level'] === 2 && $l['countyName'] === 'Grad Zagreb') { $add($slug, 'index', 'district', $l['name'], true); }
            if ($l['level'] === 3 && ($slug === 'zagreb' ? $l['countyName'] === 'Grad Zagreb' : $l['cityName'] === $cityName)) {
                $add($slug, 'index', 'neighbourhood', $l['name'], true);
            }
        }
    }
    // Index ads.
    foreach (array_merge(glob(OUT . '/raw/s[0-9].data'), glob(OUT . '/cities/*/index-list.data')) as $f) {
        foreach (turbo_decode(file_get_contents($f))['routes/seo-page']['data']['data']['listing']['ads'] ?? [] as $ad) {
            $slug = $ad['countyName'] === 'Grad Zagreb' ? 'zagreb' : $slugOf($ad['cityName'] ?? '');
            if ($slug === null) { continue; }
            if ($slug === 'zagreb') { $add($slug, 'index', 'district', $ad['cityName'] ?? '', false); }
            $add($slug, 'index', 'neighbourhood', $ad['settlementName'] ?? '', false);
        }
    }

    // Njuškalo lists: njuskalo-children-<parent ids>.json, each child with its parent as "groups".
    $labels = [];
    $children = [];
    foreach (array_merge(glob("$dir/njuskalo-children-*.json"), glob("$dir/njuskalo-counties.json")) as $f) {
        foreach ($json($f)['data'] as $c) {
            $labels[$c['id']] = $c['attributes']['label'];
            $children[$c['relationships']['groups']['data']['id'] ?? 'root'][$c['id']] = $c['attributes']['label'];
        }
    }
    foreach (CITIES as $slug => [$cityName, $countyName]) {
        $county = array_search($countyName, $children['root'] ?? [], true);
        $cities = $children[$county] ?? [];
        $parents = $slug === 'zagreb' ? $cities : array_filter($cities, fn ($l) => $l === $cityName);
        foreach ($parents as $id => $label) {
            if ($slug === 'zagreb') { $add($slug, 'njuskalo', 'district', $label, true); }
            foreach ($children[$id] ?? [] as $n) { $add($slug, 'njuskalo', 'neighbourhood', $n, true); }
        }
    }
    // Njuškalo ads (app and website lists): location is "neighbourhood - city", for Zagreb "neighbourhood - district".
    $locations = [];
    foreach (array_merge(glob(OUT . '/njuskalo-app/*-browse*.body'), glob(OUT . '/cities/*/njuskalo-list.json')) as $f) {
        foreach ($json($f)['data'] ?? [] as $ad) { $locations[] = $ad['attributes']['location'] ?? ''; }
    }
    $pd = njuskalo_state(file_get_contents(OUT . '/njuskalo-list.html'))['browseListings']['pageData'];
    foreach (array_merge($pd['regularListings'] ?? [], $pd['promotedListings'] ?? []) as $l) { $locations[] = $l['location'] ?? ''; }
    $districts = array_flip(array_map(fn ($r) => $r[3], array_filter($rows, fn ($r) => $r[0] === 'zagreb' && $r[2] === 'district')));
    foreach ($locations as $loc) {
        [$nbh, $parent] = array_pad(explode(' - ', $loc, 2), 2, '');
        $slug = $slugOf($parent) ?? (isset($districts[$parent]) ? 'zagreb' : null);
        if ($slug === null) { continue; }
        if ($slug === 'zagreb') { $add($slug, 'njuskalo', 'district', $parent, false); }
        $add($slug, 'njuskalo', 'neighbourhood', $nbh, false);
    }
    return array_values($rows);
}

// County and city names of the sites against DGU's counties and JLS (and naselja) and OSM's admin_level 4 and 7.
function admin_report(array $au): string
{
    $dir = OUT . '/cities/_locations';
    $sets = ['county' => [], 'city' => []];
    foreach (json_decode(file_get_contents("$dir/oglasnik-counties.json"), true) as $c) {
        $sets['county']['oglasnik'][] = $c['name'];
        foreach (glob("$dir/oglasnik-county-{$c['id']}.json") as $f) {
            if ($c['name'] === 'Grad Zagreb') { continue; }
            foreach (json_decode(file_get_contents($f), true) as $x) { $sets['city']['oglasnik'][] = $x['name']; }
        }
    }
    $root = [];
    $byParent = [];
    foreach (array_merge(glob("$dir/njuskalo-counties.json"), glob("$dir/njuskalo-children-*.json")) as $f) {
        foreach (json_decode(file_get_contents($f), true)['data'] as $c) {
            $p = $c['relationships']['groups']['data']['id'] ?? null;
            $p === null ? $root[$c['id']] = $c['attributes']['label'] : $byParent[$p][] = $c['attributes']['label'];
        }
    }
    $sets['county']['njuskalo'] = array_values($root);
    foreach ($root as $id => $_) { foreach ($byParent[$id] ?? [] as $l) { $sets['city']['njuskalo'][] = $l; } }
    foreach (array_merge([OUT . '/raw/loc.json'], glob(OUT . '/cities/*/index-locations.json')) as $f) {
        foreach (json_decode(file_get_contents($f), true)['locations'] as $l) {
            if ($l['level'] === 1) { $sets['county']['index'][] = $l['name']; }
            if ($l['level'] === 2 && $l['countyName'] !== 'Grad Zagreb') { $sets['city']['index'][] = $l['name']; }
        }
    }
    $osm = json_decode(file_get_contents(LOC . '/osm-hr.json'), true)['elements'];
    $ds = [
        'county' => ['DGU AU' => array_column(array_filter($au, fn ($u) => $u['level'] === 'Županija'), 'name'),
            'OSM' => array_map(fn ($e) => $e['tags']['name'], array_filter($osm, fn ($e) => $e['tags']['admin_level'] === '4'))],
        'city' => ['DGU AU' => array_column(array_filter($au, fn ($u) => in_array($u['level'], ['Jedinica lokalne samouprave', 'Naselje'], true)), 'name'),
            'OSM' => array_map(fn ($e) => $e['tags']['name'], array_filter($osm, fn ($e) => $e['tags']['admin_level'] === '7'))],
    ];
    $out = "Counties and cities (sites' lists for the counties fetched so far; city names against DGU JLS or naselje, OSM admin_level=7)\n";
    foreach ($sets as $level => $bySource) {
        foreach ($bySource as $source => $names) {
            $names = array_values(array_unique($names));
            $line = sprintf("  %-7s %-9s %4d names", $level, $source, count($names));
            foreach ($ds[$level] as $dsName => $list) {
                $cands = array_fill_keys($list, ['']);
                $idx = cand_index($cands);
                $tiers = [];
                $miss = [];
                foreach ($names as $n) {
                    $m = match_name($n, $cands, $idx);
                    $t = $m[0] ?? 'none';
                    $tiers[$t] = ($tiers[$t] ?? 0) + 1;
                    if ($m === null || $m[0] === 'near') { $miss[] = $n . ($m ? " (~{$m[1]})" : ''); }
                }
                $ok = count($names) - ($tiers['none'] ?? 0) - ($tiers['near'] ?? 0);
                $line .= sprintf("\n      %-8s %4d  %s", $dsName, $ok, tiers_text($tiers));
                if ($miss) { $line .= '; not matched: ' . implode(', ', $miss); }
            }
            $out .= "$line\n";
        }
    }
    return $out;
}

function tiers_text(array $t): string
{
    return implode(' ', array_map(fn ($k) => substr($k, 0, 4) . ' ' . ($t[$k] ?? 0), ['exact', 'folded', 'normalized', 'near', 'none']));
}

function report(): string
{
    $au = read_csv(LOC . '/dgu-au.csv');
    $datasets = city_datasets();
    $names = site_names();
    $out = "Site names matched against DGU (Upravne jedinice naselja, Registar geografskih imena) and OSM, per city.\n"
        . "Tiers: exact, folded (case and diacritics), normalized (parts around \"/\", parentheses, \"- okolica\", \"sv.\"),\n"
        . "near (edit distance 1, or 2 for 9+ letters; not counted as a match), none. \"any\" is DGU or OSM up to normalized.\n"
        . "Names come from each site's location list and from the ads in the saved list pages.\n\n";
    $out .= admin_report($au) . "\n";
    $unmatched = '';
    $kinds = [];
    foreach (CITIES as $slug => [$cityName]) {
        $ds = $datasets[$slug];
        $idx = array_map('cand_index', $ds);
        $out .= sprintf("== %s: DGU AU %d naselja, DGU RGI %d names, OSM %d names\n", $cityName, count($ds['DGU AU']), count($ds['DGU RGI']), count($ds['OSM']));
        foreach (['district', 'neighbourhood'] as $level) {
            foreach (['oglasnik', 'index', 'njuskalo'] as $source) {
                $rows = array_filter($names, fn ($r) => $r[0] === $slug && $r[1] === $source && $r[2] === $level);
                if (!$rows) { continue; }
                $stats = [];
                $anyOk = 0;
                $adsTotal = $adsOk = 0;
                $miss = [];
                foreach ($rows as [, , , $name, $inList, $ads]) {
                    $ok = false;
                    $near = [];
                    foreach ($ds as $dsName => $cands) {
                        $m = match_name($name, $cands, $idx[$dsName]);
                        $t = $m[0] ?? 'none';
                        $stats[$dsName][$t] = ($stats[$dsName][$t] ?? 0) + 1;
                        if ($m !== null && $t !== 'near') {
                            $ok = true;
                            foreach ($m[2] as $k) { $kinds[$slug][$level]["$dsName $k"] = ($kinds[$slug][$level]["$dsName $k"] ?? 0) + 1; }
                        } elseif ($m !== null) { $near[] = "$dsName: {$m[1]}"; }
                    }
                    $anyOk += (int) $ok;
                    $adsTotal += $ads;
                    $adsOk += $ok ? $ads : 0;
                    if (!$ok) { $miss[] = $name . ($inList ? '' : ' [ads only]') . ($ads ? " ($ads ads)" : '') . ($near ? ' ~ ' . implode('; ', $near) : ''); }
                }
                $n = count($rows);
                $line = sprintf("  %-13s %-9s %4d names (%d in list), any %d (%d%%)", $level, $source, $n,
                    count(array_filter($rows, fn ($r) => $r[4])), $anyOk, round(100 * $anyOk / $n));
                if ($adsTotal) { $line .= sprintf(", ads %d/%d", $adsOk, $adsTotal); }
                $out .= "$line\n";
                foreach ($stats as $dsName => $t) {
                    $ok = $n - ($t['none'] ?? 0) - ($t['near'] ?? 0);
                    $out .= sprintf("      %-8s %4d (%3d%%)  %s\n", $dsName, $ok, round(100 * $ok / $n), tiers_text($t));
                }
                if ($miss) { $unmatched .= "$cityName $level $source (" . count($miss) . "): " . implode(', ', $miss) . "\n"; }
            }
        }
    }
    $out .= "\nThe sites' own lists compared with each other (names in both lists, exact / folded)\n";
    foreach (CITIES as $slug => $_) {
        foreach (['district', 'neighbourhood'] as $level) {
            $lists = [];
            foreach ($names as [$c, $source, $l, $name, $inList]) {
                if ($c === $slug && $l === $level && $inList) { $lists[$source][] = $name; }
            }
            $pairs = [];
            foreach ([['oglasnik', 'index'], ['oglasnik', 'njuskalo'], ['index', 'njuskalo']] as [$a, $b]) {
                if (!isset($lists[$a], $lists[$b])) { continue; }
                $folded = count(array_intersect(array_map('fold', $lists[$a]), array_map('fold', $lists[$b])));
                $pairs[] = sprintf('%s %d & %s %d: %d / %d', $a, count($lists[$a]), $b, count($lists[$b]),
                    count(array_intersect($lists[$a], $lists[$b])), $folded);
            }
            if ($pairs) { $out .= "  $slug $level: " . implode('; ', $pairs) . "\n"; }
        }
    }
    $out .= "\nWhat the matches are, per city and level (dataset and kind: site names matched, summed over the three sources)\n";
    foreach ($kinds as $slug => $levels) {
        foreach ($levels as $level => $k) {
            arsort($k);
            $out .= "  $slug $level: " . implode(', ', array_map(fn ($a, $b) => "$a $b", array_keys($k), $k)) . "\n";
        }
    }
    return $out . "\nNot matched in any dataset (\"~\" is the nearest name within the edit distance)\n" . $unmatched;
}

$cmd = $argv[1] ?? '';
match ($cmd) {
    'fetch' => (function () {
        @mkdir(LOC, 0777, true);
        dgu_rgi();
        osm();
        oglasnik_zagreb();
        dgu_au();
    })(),
    'match' => (function () {
        $r = report();
        file_put_contents(LOC . '/match.txt', $r);
        echo $r;
    })(),
    default => fwrite(STDERR, "usage: php prototype/locations.php fetch|match\n"),
};
