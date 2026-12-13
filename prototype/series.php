<?php
// Hourly time series of the newest Zagreb flat rentals: page 1 on each site, every hour with up to 5 min of
// jitter, 24 rounds. Index also gets page 2 (index-p2), because on Index the promoted listings come first and
// fill all of page 1 in Zagreb. Bodies and headers go to out/series/<site>/<UTC timestamp>.<ext>, and every request is
// logged to out/series/series.log. A block, captcha or 429 stops the whole run.
// Usage: php prototype/series.php [rounds=24]
require __DIR__ . '/http.php';

const SERIES = __DIR__ . '/out/series';
const ZAGREB_INDEX = '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb';

function series_log(string $line): void
{
    $line = gmdate('Y-m-d\TH:i:s\Z') . " $line\n";
    echo $line;
    file_put_contents(SERIES . '/series.log', $line, FILE_APPEND);
}

function index_url(int $page): string
{
    $q = ['category' => 'najam-stanova', 'module' => 'nekretnine', 'includeCountyIds' => [ZAGREB_INDEX], 'sortOption' => 4];
    if ($page > 1) { $q['page'] = $page; }
    return 'https://www.index.hr/oglasi/nekretnine/najam-stanova/grad-zagreb/pretraga.data?'
        . http_build_query(['searchQuery' => json_encode($q)], '', '&', PHP_QUERY_RFC3986);
}

function series_round(): void
{
    $sites = [
        'oglasnik' => ['html', fn () => polite_get('https://oglasnik.hr/stanovi-najam?f[4][7442]=true&sort=newest')],
        'index' => ['data', fn () => polite_get(index_url(1))],
        'index-p2' => ['data', fn () => polite_get(index_url(2))],
        'njuskalo' => ['json', fn () => nj_request('/v4/ad-browse?' . http_build_query([
            'page' => ['limit' => 30, 'offset' => 0],
            'filter' => ['mainCategoryId' => 10920, 'locationIds' => 1153],
            'sort' => 'new',
            'include' => 'adListItems.image.variations,badges,category,mainImage.browseVariation,user',
        ]))],
    ];
    foreach ($sites as $site => [$ext, $fetch]) {
        [$status, $headers, $body] = $fetch();
        $file = SERIES . "/$site/" . gmdate('Ymd-His') . ".$ext";
        save($file, $headers, $body);
        series_log("$site $status " . strlen($body) . ' ' . basename($file));
    }
}

$rounds = (int) ($argv[1] ?? 24);
@mkdir(SERIES, 0777, true);
$start = time();
for ($r = 1; $r <= $rounds; $r++) {
    $at = $r === 1 ? $start : $start + ($r - 1) * 3600 + random_int(-300, 300);
    if ($at > time()) {
        series_log("round $r at " . gmdate('H:i:s', $at) . ' UTC');
        sleep($at - time());
    }
    series_log("round $r of $rounds");
    series_round();
}
series_log('done');
