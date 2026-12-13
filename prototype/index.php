<?php
// Throwaway prototype: newest flat rentals in Grad Zagreb from Index oglasi, decoded to out/index.json.
// Usage: php prototype/index.php [maxPages=3]
require __DIR__ . '/turbo.php';
require __DIR__ . '/http.php';

const BASE = 'https://www.index.hr/oglasi';
const GRAD_ZAGREB = '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb'; // county id; Zagreb's districts are "cities" under it

$maxPages = (int) ($argv[1] ?? 3);
@unlink(__DIR__ . '/out/cookies.txt'); // start without cookies, to see whether .data needs any

function search_query(int $page): string
{
    $q = ['category' => 'najam-stanova', 'module' => 'nekretnine', 'includeCountyIds' => [GRAD_ZAGREB], 'sortOption' => 4];
    if ($page > 1) { $q['page'] = $page; }
    return http_build_query(['searchQuery' => json_encode($q)], '', '&', PHP_QUERY_RFC3986);
}

function data_get(string $path): array
{
    [$status, , $body] = polite_get(BASE . $path);
    fwrite(STDERR, "$status $path\n");
    return [$status, turbo_decode($body)];
}

// A location filter on the generic path answers 202 with a SingleFetchRedirect to the location's slug path.
[$status, $d] = data_get('/nekretnine/najam-stanova/pretraga.data?' . search_query(1));
if (($d['__plugin'] ?? null) === 'SingleFetchRedirect') {
    $redirect = $d['args'][0]['redirect'];
    $path = parse_url($redirect, PHP_URL_PATH);
    fwrite(STDERR, "redirect -> $path\n");
    [$status, $d] = data_get("$path.data?" . search_query(1));
} else {
    $path = '/nekretnine/najam-stanova/pretraga';
}

$ads = [];
$meta = [];
for ($page = 1; ; $page++) {
    if ($page > 1) {
        [$status, $d] = data_get("$path.data?" . search_query($page));
    }
    $listing = $d['routes/seo-page']['data']['data']['listing'];
    $meta = ['count' => $listing['count'], 'pageCount' => $listing['pageCount'], 'pagesFetched' => $page];
    foreach ($listing['ads'] as $a) {
        $a['page'] = $page;
        $a['absoluteUrl'] = BASE . $a['url'];
        $a['imageUrls'] = array_map(fn ($i) => BASE . "/api/image/direct/$i", $a['images']);
        $ads[] = $a;
    }
    $nonPromoted = count(array_filter($ads, fn ($a) => !$a['isPromoted']));
    if ($page >= $maxPages || $listing['nextPage'] === null || $nonPromoted >= 24) { break; }
}

file_put_contents(__DIR__ . '/out/index.json', json_encode(
    ['fetchedAt' => date(DATE_ATOM), 'path' => $path, 'meta' => $meta, 'ads' => $ads],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
));
foreach ($ads as $a) {
    printf("%d p%d %s %-5s %5s EUR %s m2 %s rooms %s / %s %s %s\n", $a['code'], $a['page'], $a['isPromoted'] ? 'PROMO' : '     ',
        $a['legalEntity'] ? 'firma' : 'priv', $a['price'] ?? 'n/a', $a['summary']['area'] ?? '?', $a['summary']['numberOfRooms'] ?? '?',
        $a['cityName'], $a['settlementName'], $a['postedTime'], $a['renewalTime'] ?? '-');
}
printf("%d ads, %d total in Grad Zagreb, %d pages -> out/index.json\n", count($ads), $meta['count'], $meta['pageCount']);
