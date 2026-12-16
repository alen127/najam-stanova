<?php
// Finds the listings that are most likely gone, from a read-only copy of the app's response archive and database.
// The app's runs read the newest pages of a place until they reach ads they have seen ("newest" mode), so an ad that
// is not seen for long is mostly an old ad that no run read again. This script looks for a stronger signal: a later
// page of the same place covered the ad's renewal time (the ad's time is between the oldest and the newest ad of
// the page that are not promoted), and the ad was not on it, nor on any page after.
//
//   docker compose cp app:/app/var/data/responses /tmp/detail-gaps/
//   docker compose cp app:/app/var/data/dev.db /tmp/detail-gaps/
//   php prototype/detail-gone.php index|oglasnik /tmp/detail-gaps/responses /tmp/detail-gaps/dev.db [how many] > rows.json
//
// Prints a JSON list of the app's rows, the most likely gone first, with "why" set to "gone: missed by N pages".
// Prints counts to stderr. Reads no network.
require __DIR__ . '/../vendor/autoload.php';

use App\Scraper\Index\TurboStream;

[, $site, $archive, $dbPath, $limit] = $argv + [null, null, null, null, 15];
if (!in_array($site, ['index', 'oglasnik'], true) || !is_dir((string) $archive) || !is_file((string) $dbPath)) {
    exit("Usage: php prototype/detail-gone.php index|oglasnik <responses dir> <dev.db> [how many]\n");
}
$db = new PDO('sqlite:file:' . $dbPath . '?mode=ro', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

/** @return list<array{id: string, at: int, promoted: bool}> the ads of one list page, in page order */
function ads(string $site, string $body): array
{
    $out = [];
    if ('index' === $site) {
        foreach (TurboStream::decode($body)['routes/seo-page']['data']['data']['listing']['ads'] ?? [] as $ad) {
            $out[] = ['id' => (string) $ad['code'], 'at' => strtotime($ad['renewalTime'] ?? $ad['postedTime']), 'promoted' => (bool) $ad['isPromoted']];
        }

        return $out;
    }
    $flight = '';
    foreach (array_slice(explode('self.__next_f.push([1,"', $body), 1) as $part) {
        $flight .= json_decode('"' . substr($part, 0, (int) strpos($part, '"])')) . '"');
    }
    preg_match_all('/"ad":\{"id":(\d+),.*?"sort_date":(\d+).*?"product":"([^"]+)"/', $flight, $m, PREG_SET_ORDER);
    foreach ($m as [, $id, $at, $product]) {
        $out[] = ['id' => $id, 'at' => (int) $at, 'promoted' => 'osnovni' !== $product];
    }

    return $out;
}

$responses = $db->prepare("SELECT r.url, r.status, r.body_sha256, r.fetched_at, u.place_id FROM fetch_response r
    JOIN fetch_run u ON u.id = r.run_id JOIN source_place p ON p.id = u.place_id
    WHERE p.source = ? AND r.status = 200 ORDER BY r.fetched_at, r.id");
$responses->execute([$site]);
$pages = [];
foreach ($responses as $r) {
    $file = glob("$archive/$site/*/{$r['body_sha256']}.gz")[0] ?? null;
    if (null === $file) {
        continue;
    }
    $ads = ads($site, gzdecode(file_get_contents($file)));
    $times = array_column(array_filter($ads, fn (array $a): bool => !$a['promoted']), 'at');
    if ([] === $times) {
        continue;
    }
    $pages[] = ['place' => $r['place_id'], 'at' => strtotime($r['fetched_at'] . ' UTC'), 'ids' => array_flip(array_column($ads, 'id')),
        'from' => min($times), 'to' => max($times), 'ads' => $ads];
}

// The last sighting of each ad, and the later pages of its place that should have shown it.
$last = [];
foreach ($pages as $i => $page) {
    foreach ($page['ads'] as $ad) {
        $last[$ad['id']] = ['page' => $i, 'place' => $page['place'], 'at' => $ad['at'], 'promoted' => $ad['promoted'], 'seen' => $page['at']];
    }
}
$missed = [];
foreach ($last as $id => $l) {
    for ($i = $l['page'] + 1, $n = count($pages); $i < $n; ++$i) {
        $p = $pages[$i];
        if ($p['place'] === $l['place'] && !$l['promoted'] && $l['at'] > $p['from'] && $l['at'] < $p['to'] && !isset($p['ids'][$id])) {
            $missed[$id][] = $p['at'];
        }
    }
}
uasort($missed, fn (array $a, array $b): int => count($b) <=> count($a) ?: $a[0] <=> $b[0]);
fwrite(STDERR, sprintf("%d pages, %d ads; %d ads were missed by a later page that covered their time and not seen after it.\n",
    count($pages), count($last), count($missed)));

// The columns of out/details/index/pick.sql, which detail-index.php compares with the detail.
$row = $db->prepare("SELECT external_id, url, price_eur, previous_price_eur, area_m2, rooms, floor, floor_to, lat, lon, location_precision,
    private_seller, published_at, bumped_at, first_seen_at, last_seen_at, photo_url FROM listing WHERE source = ? AND external_id = ?");
$rows = [];
foreach (array_slice($missed, 0, (int) $limit, true) as $id => $at) {
    $row->execute([$site, (string) $id]);
    $rows[] = ['why' => sprintf('gone: missed by %d pages, first at %s', count($at), gmdate('Y-m-d H:i', $at[0]))] + ($row->fetch(PDO::FETCH_ASSOC) ?: ['external_id' => (string) $id]);
}
echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
