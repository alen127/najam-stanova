<?php

declare(strict_types=1);

// Scales a copy of the live database to about 20k listings and gives half of them a detail row with fake values.
// Run on a copy that already has the listing_detail table: php scale.php /tmp/effective/base.db

$db = new PDO('sqlite:'.$argv[1]);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
mt_srand(42);
$db->beginTransaction();
$columns = 'source, url, title, price_eur, previous_price_eur, price_changed_at, area_m2, rooms, floor, floor_to, lat, lon, location_precision, private_seller, photo_url, published_at, bumped_at, first_seen_at, last_seen_at, place_id, last_response_id';
$original = (int) $db->query('SELECT MAX(id) FROM listing')->fetchColumn();
for ($copy = 1; $copy < 8; ++$copy) {
    $select = str_replace([' price_eur,', ' first_seen_at,'], [" CAST(price_eur * (0.8 + (abs(random()) % 40) / 100.0) AS INTEGER),", " datetime(first_seen_at, '-$copy days', '-' || (abs(random()) % 1440) || ' minutes'),"], $columns);
    $db->exec("INSERT INTO listing (external_id, $columns) SELECT external_id || '-$copy', $select FROM listing WHERE id <= $original");
}
$insert = $db->prepare('INSERT INTO listing_detail (listing_id, response_id, rooms, floor, floor_to, lat, lon, location_precision, published_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$details = 0;
foreach ($db->query('SELECT id, source, rooms, floor, published_at, first_seen_at, last_response_id FROM listing WHERE id % 2 = 0')->fetchAll(PDO::FETCH_ASSOC) as $l) {
    $rooms = $l['rooms'] ?? (float) mt_rand(0, 4);
    if (mt_rand(1, 10) === 1) {
        $rooms += 1;
    }
    $floor = 'index' === $l['source'] || null === $l['floor'] ? (float) mt_rand(0, 8) : (float) $l['floor'];
    $point = 'njuskalo' === $l['source'] ? [45.8 + mt_rand(-500, 500) / 10000, 15.97 + mt_rand(-800, 800) / 10000, 'approximate'] : [null, null, null];
    $published = 'index' === $l['source'] ? date('Y-m-d H:i:s', strtotime($l['first_seen_at']) - mt_rand(1, 90) * 86400) : null;
    $insert->execute([$l['id'], $l['last_response_id'], $rooms, $floor, $floor, ...$point, $published]);
    ++$details;
}
$db->commit();
printf("%d listings, %d with a detail\n", $db->query('SELECT COUNT(*) FROM listing')->fetchColumn(), $details);
