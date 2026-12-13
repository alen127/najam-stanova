<?php
// Reads the hourly series in out/series/<site>/ and reports, per site and round, what changed on page 1
// since the round before. No network. Usage: php prototype/series-report.php
//   rows     listings on the page (promoted ones in parentheses)
//   new      ids not seen in any earlier round; "fresh" of them were first published after the previous round
//            (Njuškalo only: its list has the first publication time)
//   renewed  ids seen before whose sort time moved forward
//   price    ids seen before with another price than the last time
//   dropped  ids of the previous round that are not on the page any more
//   same     the body is byte-identical to the previous round
//   rows=    the rows (ids, order, sort times, prices) are the same as in the previous round
//   gzip     the body compressed with gzip level 6, which is about what goes over the wire
require __DIR__ . '/decode.php';

const SITES = ['oglasnik' => 'html', 'index' => 'data', 'index-p2' => 'data', 'njuskalo' => 'json'];

foreach (SITES as $site => $ext) {
    $files = glob(__DIR__ . "/out/series/$site/*.$ext");
    if (!$files) { continue; }
    $decoder = $site === 'index-p2' ? 'index' : $site;
    $lastSort = [];
    $lastPrice = [];
    $prevIds = null;
    $prevHash = null;
    $prevTime = null;
    $days = [];
    $totals = ['new' => 0, 'renewed' => 0, 'price' => 0, 'dropped' => 0, 'same' => 0, 'rows' => 0];
    $prevRows = null;
    echo "\n== $site: ", count($files), " rounds\n";
    printf("%-15s %8s %5s %7s %7s %5s %7s %4s %5s %8s\n", 'round (UTC)', 'rows', 'new', 'fresh', 'renewed', 'price', 'dropped', 'same', 'rows=', 'gzip');
    foreach ($files as $file) {
        $body = file_get_contents($file);
        $time = DateTimeImmutable::createFromFormat('Ymd-His', basename($file, ".$ext"), new DateTimeZone('UTC'))->getTimestamp();
        $rows = array_column(list_rows($decoder, $body), null, 'id');
        $new = $fresh = $renewed = $price = 0;
        foreach ($rows as $id => $r) {
            if (!isset($lastSort[$id])) {
                $new++;
                if ($prevTime !== null && $r['first'] !== null && $r['first'] > $prevTime) { $fresh++; }
            } else {
                if ($r['sort'] > $lastSort[$id]) { $renewed++; }
                if ($r['price'] !== $lastPrice[$id]) { $price++; }
            }
            $lastSort[$id] = max($lastSort[$id] ?? 0, $r['sort']);
            $lastPrice[$id] = $r['price'];
        }
        $dropped = $prevIds === null ? null : count(array_diff($prevIds, array_keys($rows)));
        $hash = md5($body);
        $gzip = strlen(gzencode($body, 6));
        $first = $prevIds === null;
        $key = array_map(fn ($r) => [$r['id'], $r['sort'], $r['price']], array_values($rows));
        $sameRows = $key === $prevRows;
        printf("%-15s %4d (%2d) %5s %7s %7s %5s %7s %4s %5s %8d\n", gmdate('m-d H:i:s', $time), count($rows),
            count(array_filter($rows, fn ($r) => $r['promoted'])), $first ? '-' : $new,
            $first || $site !== 'njuskalo' ? '-' : $fresh, $first ? '-' : $renewed, $first ? '-' : $price,
            $first ? '-' : $dropped, $first ? '-' : ($hash === $prevHash ? 'yes' : 'no'), $first ? '-' : ($sameRows ? 'yes' : 'no'), $gzip);
        if (!$first) {
            $totals['new'] += $new;
            $totals['renewed'] += $renewed;
            $totals['price'] += $price;
            $totals['dropped'] += $dropped;
            $totals['same'] += (int) ($hash === $prevHash);
            $totals['rows'] += (int) $sameRows;
        }
        $day = gmdate('Y-m-d', $time);
        $days[$day]['rounds'] = ($days[$day]['rounds'] ?? 0) + 1;
        $days[$day]['raw'] = ($days[$day]['raw'] ?? 0) + strlen($body);
        $days[$day]['gzip'] = ($days[$day]['gzip'] ?? 0) + $gzip;
        $prevIds = array_keys($rows);
        $prevHash = $hash;
        $prevRows = $key;
        $prevTime = $time;
    }
    $span = (int) round(($prevTime - DateTimeImmutable::createFromFormat('Ymd-His', basename($files[0], ".$ext"), new DateTimeZone('UTC'))->getTimestamp()) / 3600);
    echo "after round 1: new {$totals['new']}, renewed {$totals['renewed']}, price changes {$totals['price']}, dropped {$totals['dropped']},",
        " byte-identical {$totals['same']} and same rows {$totals['rows']} of ", count($files) - 1, " ($span h)\n";
    foreach ($days as $day => $d) {
        printf("%s: %d rounds, %.1f MB raw, %.2f MB gzip\n", $day, $d['rounds'], $d['raw'] / 1e6, $d['gzip'] / 1e6);
    }
}
