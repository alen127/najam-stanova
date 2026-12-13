<?php
// Samples cities on all three sources. Every raw response (body and headers) goes to out/cities/<city>/ or,
// when several cities share it, out/cities/_locations/. A response already on disk is not fetched again, so a
// rerun only fetches what is missing.
// Usage: php prototype/cities.php oglasnik|index|njuskalo|zagreb-pages|availability <city>
require __DIR__ . '/http.php';
require __DIR__ . '/turbo.php';

const OUT = __DIR__ . '/out/cities';
// city slug => [city name, county name] as the sites spell them
const CITIES = [
    'split' => ['Split', 'Splitsko-dalmatinska'],
    'rijeka' => ['Rijeka', 'Primorsko-goranska'],
    'osijek' => ['Osijek', 'Osječko-baranjska'],
    'zadar' => ['Zadar', 'Zadarska'],
    'varazdin' => ['Varaždin', 'Varaždinska'],
    'velika-gorica' => ['Velika Gorica', 'Zagrebačka'],
    'makarska' => ['Makarska', 'Splitsko-dalmatinska'],
];
const NJ_BROWSE_INCLUDE = 'adListItems.image.variations,badges,category,mainImage.browseVariation,user';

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

// Njuškalo location choices: [parent id => [child id => label]], from the saved responses. Each file is named
// after the parents it was asked for, so a parent without children is known too. Only unknown parents are fetched.
function nj_children(array $parentIds): array
{
    $known = [];
    $read = function (string $file) use (&$known): void {
        foreach (explode(',', preg_replace('/^njuskalo-children-(.*)\.json$/', '$1', basename($file))) as $p) { $known[$p] ??= []; }
        foreach (json_decode(file_get_contents($file), true)['data'] as $c) {
            $known[$c['relationships']['groups']['data']['id']][$c['id']] = $c['attributes']['label'];
        }
    };
    array_map($read, glob(OUT . '/_locations/njuskalo-children-*.json'));
    $missing = array_values(array_diff(array_map('strval', $parentIds), array_map('strval', array_keys($known))));
    if ($missing) {
        $file = OUT . '/_locations/njuskalo-children-' . implode(',', $missing) . '.json';
        nj_get($file, '/v2/form-data/choice/location?filter[parent]=' . implode(',', $missing));
        $read($file);
    }
    return $known;
}

function nj_browse(int|string $locationId, int $offset = 0, array $filter = [], int $limit = 30): string
{
    return '/v4/ad-browse?' . http_build_query([
        'page' => ['limit' => $limit, 'offset' => $offset],
        'filter' => ['mainCategoryId' => 10920, 'locationIds' => $locationId] + $filter,
        'sort' => 'new',
        'include' => NJ_BROWSE_INCLUDE,
    ]);
}

function nj_city_ids(): array
{
    $counties = nj_get(OUT . '/_locations/njuskalo-counties.json', '/v2/form-data/choice/location')['data'];
    $labels = array_column(array_column($counties, 'attributes', 'id'), 'label');
    $ids = array_column($counties, 'id');
    $countyIds = array_map(fn ($c) => $ids[array_search($c[1], $labels, true)], CITIES);
    $children = nj_children($countyIds);
    $cityIds = [];
    foreach (CITIES as $slug => [$cityName]) {
        $cityIds[$slug] = (string) array_search($cityName, $children[$countyIds[$slug]], true);
    }
    return [$countyIds, $cityIds];
}

function njuskalo(): void
{
    [$countyIds, $cityIds] = nj_city_ids();
    nj_children($cityIds);
    // Lists for every city before any detail.
    $first = [];
    foreach ($cityIds as $slug => $id) {
        $list = nj_get(OUT . "/$slug/njuskalo-list.json", nj_browse($id));
        $first[$slug] = $list['data'][0]['id'] ?? null;
        echo "$slug njuskalo county {$countyIds[$slug]} city $id total ", $list['meta']['total'] ?? '?', "\n";
    }
    foreach ($first as $slug => $adId) {
        if ($adId !== null) { nj_get(OUT . "/$slug/njuskalo-detail.json", "/v2/classified-page/$adId?include=360View"); }
    }
}

// Pages 1 and 2 of the newest Zagreb list on each site, the two pages of a site one right after the other.
function zagreb_pages(): void
{
    $index = 'https://www.index.hr/oglasi/nekretnine/najam-stanova/grad-zagreb/pretraga.data?';
    $q = ['category' => 'najam-stanova', 'module' => 'nekretnine', 'includeCountyIds' => ['056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb'], 'sortOption' => 4];
    foreach (['', '-p2'] as $page => $suffix) {
        cached(OUT . "/zagreb/oglasnik-list$suffix.html", 'https://oglasnik.hr/stanovi-najam?f[4][7442]=true&sort=newest&page=' . ($page + 1));
    }
    foreach (['', '-p2'] as $page => $suffix) {
        cached(OUT . "/zagreb/index-list$suffix.data", $index . http_build_query(['searchQuery' => json_encode($q + ($page ? ['page' => 2] : []))], '', '&', PHP_QUERY_RFC3986));
    }
    foreach (['', '-p2'] as $page => $suffix) {
        nj_get(OUT . "/zagreb/njuskalo-list$suffix.json", nj_browse(1153, $page * 30));
    }
}

// Njuškalo totals of one city for each choice of the yearlyAvailability filter (njuskalo-app/04-filter.body).
// The app sends a Select choice as filter[<name>][<choice id>]=1 (ClearableFilterValuesProviderSelect, bt5).
// The choice's "values" ("all-year") sent as filter[<name>]=<value> matched nothing; those files are kept.
function availability(string $slug): void
{
    [, $cityIds] = nj_city_ids();
    foreach (['all_year', 'out_off_tourist_season', 'during_tourist_season'] as $choice) {
        $d = nj_get(OUT . "/$slug/njuskalo-availability-$choice.json", nj_browse($cityIds[$slug], 0, ['yearlyAvailability' => [$choice => 1]], 1));
        echo "$slug $choice {$d['meta']['total']}\n";
    }
}

$cmd = $argv[1] ?? '';
match ($cmd) {
    'oglasnik' => oglasnik(),
    'index' => index(),
    'njuskalo' => njuskalo(),
    'zagreb-pages' => zagreb_pages(),
    'availability' => availability($argv[2]),
    default => fwrite(STDERR, "usage: php cities.php oglasnik|index|njuskalo|zagreb-pages|availability <city>\n"),
};
