<?php
// Samples cities other than Zagreb on all three sources. Every raw response (body and headers) goes to
// out/cities/<city>/ or, when several cities share it, out/cities/_locations/. A response already on disk is
// not fetched again, so a rerun only fetches what is missing.
// Usage: php prototype/cities.php oglasnik|index|njuskalo
require __DIR__ . '/http.php';
require __DIR__ . '/turbo.php';

const OUT = __DIR__ . '/out/cities';
// city slug => [city name, county name] as the sites spell them
const CITIES = [
    'split' => ['Split', 'Splitsko-dalmatinska'],
    'rijeka' => ['Rijeka', 'Primorsko-goranska'],
    'osijek' => ['Osijek', 'Osječko-baranjska'],
    'zadar' => ['Zadar', 'Zadarska'],
];

function save(string $file, array $headers, string $body): void
{
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, $body);
    file_put_contents("$file.headers", implode("\n", $headers));
}

// GET through polite_get (6 s apart, stops on 403/429/503), saved once.
function cached(string $file, string $url, array $headers = []): string
{
    if (!file_exists($file)) {
        [$status, $h, $body] = polite_get($url, $headers);
        save($file, $h, $body);
        fwrite(STDERR, "$status " . strlen($body) . " $url\n");
    }
    return file_get_contents($file);
}

function by_name(array $items, string $name, string $key = 'name'): array
{
    foreach ($items as $i) {
        if (($i[$key] ?? null) === $name) { return $i; }
    }
    throw new RuntimeException("$name not found");
}

function oglasnik(): void
{
    $api = 'https://oglasnik.hr/bapi/location';
    $counties = json_decode(cached(OUT . '/_locations/oglasnik-counties.json', "$api/county"), true);
    foreach (CITIES as $slug => [$cityName, $countyName]) {
        $county = by_name($counties, $countyName);
        $cities = json_decode(cached(OUT . "/_locations/oglasnik-county-{$county['id']}.json", "$api/county/{$county['id']}"), true);
        $city = by_name($cities, $cityName);
        cached(OUT . "/_locations/oglasnik-city-{$city['id']}.json", "$api/county/{$city['id']}/city");
        cached(OUT . "/$slug/oglasnik-list.html", "https://oglasnik.hr/stanovi-najam?f[4][{$city['id']}]=true&sort=newest");
        echo "$slug oglasnik county {$county['id']} city {$city['id']}\n";
    }
}

function index(): void
{
    $base = 'https://www.index.hr/oglasi';
    foreach (CITIES as $slug => [$cityName, $countyName]) {
        $q = rawurlencode($cityName);
        // The search box sent all five names; one of them filters, and repeating that request is the safe choice.
        $locations = json_decode(cached(OUT . "/$slug/index-locations.json",
            "$base/lokacije.json?query=$q&q=$q&text=$q&term=$q&search=$q"), true)['locations'];
        $city = current(array_filter($locations, fn ($l) => $l['level'] === 2 && $l['name'] === $cityName && $l['countyName'] === $countyName))
            ?: throw new RuntimeException("$cityName not in index-locations.json");
        $query = http_build_query(['searchQuery' => json_encode([
            'category' => 'najam-stanova', 'module' => 'nekretnine', 'includeCityIds' => [$city['id']], 'sortOption' => 4,
        ])], '', '&', PHP_QUERY_RFC3986);
        // A location filter on the generic path answers 202 with a SingleFetchRedirect to the location's slug path.
        $redirect = turbo_decode(cached(OUT . "/$slug/index-list-redirect.data", "$base/nekretnine/najam-stanova/pretraga.data?$query"));
        $path = parse_url($redirect['args'][0]['redirect'], PHP_URL_PATH);
        $list = turbo_decode(cached(OUT . "/$slug/index-list.data", "$base$path.data?$query"));
        $ads = $list['routes/seo-page']['data']['data']['listing']['ads'];
        $ad = current(array_filter($ads, fn ($a) => !$a['isPromoted'])) ?: $ads[0];
        cached(OUT . "/$slug/index-detail.data", "$base{$ad['url']}.data");
        echo "$slug index county {$city['countyId']} city {$city['id']} path $path detail {$ad['url']}\n";
    }
}

// Njuškalo's Android API: at least 30 s apart, at most 10 requests in total, one token, stop at the first
// response that is not 200 JSON. The token and cookies come from the run in out/njuskalo-app/ (NOTES.md there).
const NJ_API = 'https://iapi.njuskalo.hr/ccapi';
const NJ_FINGERPRINT = 'a1b2c3d4e5f60718';
const NJ_GAP = 35;
const NJ_MAX = 10;

function nj_cookies(): array
{
    $file = OUT . '/njuskalo-cookies.json';
    if (file_exists($file)) { return json_decode(file_get_contents($file), true); }
    $cookies = [];
    foreach (['01-token', '03-detail'] as $name) {
        preg_match_all('/^set-cookie: ([^=]+)=([^;]*)/mi', file_get_contents(__DIR__ . "/out/njuskalo-app/$name.headers"), $m, PREG_SET_ORDER);
        foreach ($m as [, $k, $v]) { $cookies[$k] = $v; }
    }
    return $cookies;
}

function nj_token(): string
{
    $meta = parse_ini_file(__DIR__ . '/out/njuskalo-app/01-token.meta');
    $token = json_decode(file_get_contents(__DIR__ . '/out/njuskalo-app/01-token.body'), true);
    if (strtotime($meta['started_at']) + $token['expires_in'] - 600 < time()) {
        throw new RuntimeException('The saved token expires within 10 minutes. Fetch a new one as NOTES.md says.');
    }
    return $token['access_token'];
}

function nj_get(string $file, string $path): array
{
    if (file_exists($file)) { return json_decode(file_get_contents($file), true); }
    $log = OUT . '/njuskalo-requests.log';
    $done = file_exists($log) ? count(file($log)) : 0;
    if ($done >= NJ_MAX) {
        fwrite(STDERR, "Skipped $path: " . NJ_MAX . " Njuškalo requests already made\n");
        return [];
    }
    $stamp = OUT . '/njuskalo-last_request';
    $wait = NJ_GAP - (time() - (int) @file_get_contents($stamp));
    if ($wait > 0) { sleep($wait); }
    $cookies = nj_cookies();
    $headers = [];
    $ch = curl_init(NJ_API . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Dalvik/2.1.0 (Linux; U; Android 14; Pixel 7 Build/UQ1A.240205.004)',
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . nj_token(),
            'Accept: application/vnd.api+json',
            'Content-Type: application/vnd.api+json',
            'X-Client-Application-Version: 10005613',
            'X-Fingerprint: ' . NJ_FINGERPRINT,
            'Cookie: ' . implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($cookies), $cookies)),
        ],
        CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$headers) { $headers[] = trim($h); return strlen($h); },
        CURLOPT_TIMEOUT => 30,
    ]);
    $body = (string) curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    file_put_contents($stamp, (string) time());
    file_put_contents($log, date('c') . " $status " . strlen($body) . " $path\n", FILE_APPEND);
    fwrite(STDERR, "$status " . strlen($body) . " $path\n");
    foreach ($headers as $h) {
        if (preg_match('/^set-cookie: ([^=]+)=([^;]*)/i', $h, $m)) { $cookies[$m[1]] = $m[2]; }
    }
    file_put_contents(OUT . '/njuskalo-cookies.json', json_encode($cookies, JSON_PRETTY_PRINT));
    if ($status !== 200 || !str_contains($type, 'json') || preg_match('/captcha|perfdrive/i', $body)) {
        save("$file.blocked", $headers, $body);
        fwrite(STDERR, "Stopped: HTTP $status, $type. Not retrying.\n");
        exit(2);
    }
    save($file, $headers, $body);
    return json_decode($body, true);
}

function njuskalo(): void
{
    $choices = '/v2/form-data/choice/location';
    $counties = nj_get(OUT . '/_locations/njuskalo-counties.json', $choices);
    $labels = fn (array $doc) => array_map(fn ($c) => $c['attributes']['label'], array_column($doc['data'] ?? [], null, 'id'));
    $countyIds = array_map(fn ($c) => array_search($c[1], $labels($counties), true), CITIES);
    $cities = nj_get(OUT . '/_locations/njuskalo-cities.json', "$choices?filter[parent]=" . implode(',', $countyIds));
    $cityIds = array_map(fn ($c) => array_search($c[0], $labels($cities), true), CITIES);
    nj_get(OUT . '/_locations/njuskalo-districts.json', "$choices?filter[parent]=" . implode(',', $cityIds));
    // Lists for every city before any detail, so that the request cap drops a detail and not a list.
    $first = [];
    foreach ($cityIds as $slug => $id) {
        $list = nj_get(OUT . "/$slug/njuskalo-list.json", '/v4/ad-browse?' . http_build_query([
            'page' => ['limit' => 30, 'offset' => 0],
            'filter' => ['mainCategoryId' => 10920, 'locationIds' => $id],
            'sort' => 'new',
            'include' => 'adListItems.image.variations,badges,category,mainImage.browseVariation,user',
        ]));
        $first[$slug] = $list['data'][0]['id'] ?? null;
        echo "$slug njuskalo county {$countyIds[$slug]} city $id total ", $list['meta']['total'] ?? '?', "\n";
    }
    foreach ($first as $slug => $adId) {
        if ($adId !== null) { nj_get(OUT . "/$slug/njuskalo-detail.json", "/v2/classified-page/$adId?include=360View"); }
    }
}

$cmd = $argv[1] ?? '';
match ($cmd) {
    'oglasnik' => oglasnik(),
    'index' => index(),
    'njuskalo' => njuskalo(),
    default => fwrite(STDERR, "usage: php cities.php oglasnik|index|njuskalo\n"),
};
