<?php
require __DIR__ . '/decode.php';
$html = file_get_contents($argv[1] ?? '/tmp/og.html');
$ads = oglasnik_ads($html);
echo count($ads), " ads\n";
$a = $ads[0];
echo implode(', ', array_keys($a)), "\n";
foreach (array_slice($ads, 0, 5) as $a) {
    echo $a['id'], ' | ', $a['title'], ' | ', $a['price']['eur'] ?? json_encode($a['price']), ' | ', end($a['location'])['name'] ?? '', ' | ', $a['sort_date'] ?? '', "\n";
}

@mkdir(__DIR__.'/out');
file_put_contents(__DIR__.'/out/oglasnik.json', json_encode($ads, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
$a = $ads[1];
echo "\n--- sample fields ---\n";
echo "price: ", json_encode($a['price'], JSON_UNESCAPED_UNICODE), "\n";
echo "location: ", json_encode(array_map(fn($l) => [$l['id'], $l['name'], $l['point'] ?? null], $a['location']), JSON_UNESCAPED_UNICODE), "\n";
echo "publish/sort_date/expire: ", $a['publish'], ' / ', $a['sort_date'], ' / ', $a['expire'], "\n";
echo "user: ", json_encode(array_intersect_key($a['user'], array_flip(['type','id'])), JSON_UNESCAPED_UNICODE), " keys=", implode(',', array_keys($a['user'])), "\n";
echo "phones count: ", count($a['phones'] ?? []), "\n";
echo "media[0]: ", json_encode($a['media'][0] ?? null), " count=", count($a['media']), "\n";
echo "description: ", is_string($a['description']) ? mb_substr($a['description'], 0, 80) : json_encode($a['description']), "\n";
echo "params: ";
foreach ($a['details'] as $g) foreach ($g['params'] as $p) echo $p['slug'] ?? $p['name'], '=', $p['formattedText'] ?? json_encode($p['value'], JSON_UNESCAPED_UNICODE), '; ';
echo "\nsearchable keys: ", implode(',', array_keys($a['searchable'] ?? [])), "\n";
echo "url in object? ", json_encode(array_intersect_key($a, array_flip(['url','slug','href']))), "\n";
$types = array_count_values(array_map(fn($x) => $x['user']['type'] ?? 'null', $ads)); echo "user types: ", json_encode($types, JSON_UNESCAPED_UNICODE), "\n";
$refs = count(array_filter($ads, fn($x) => is_string($x['description']) && str_starts_with($x['description'], '$'))); echo "description refs: $refs\n";
preg_match_all('#href="(/stanovi-najam/[^"]*-oglas-(\d+))"#', $html, $h); echo "hrefs: ", count(array_unique($h[2])), " e.g. ", $h[1][0] ?? '', "\n";
