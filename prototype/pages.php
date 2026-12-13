<?php
// Checks the newest-first order across the saved list pages of a city (out/cities/<city>/<site>-list[-pN].<ext>):
// where the promoted listings are, whether the sort time never increases down the pages, and ids on two pages.
// Usage: php prototype/pages.php [city=zagreb]
require __DIR__ . '/decode.php';

$city = $argv[1] ?? 'zagreb';
foreach (['oglasnik' => 'html', 'index' => 'data', 'njuskalo' => 'json'] as $site => $ext) {
    $files = glob(__DIR__ . "/out/cities/$city/$site-list{,-p[0-9]}.$ext", GLOB_BRACE);
    $rows = [];
    $seen = [];
    $repeated = [];
    foreach ($files as $page => $file) {
        foreach (list_rows($site, file_get_contents($file)) as $pos => $r) {
            if (isset($seen[$r['id']])) { $repeated[] = "{$r['id']} (p{$seen[$r['id']]} and p" . ($page + 1) . ')'; }
            $seen[$r['id']] = $page + 1;
            $rows[] = $r + ['page' => $page + 1, 'pos' => $pos + 1];
        }
    }
    $promoted = array_filter($rows, fn ($r) => $r['promoted']);
    $regular = array_values(array_filter($rows, fn ($r) => !$r['promoted']));
    $breaks = [];
    for ($i = 1; $i < count($regular); $i++) {
        if ($regular[$i]['sort'] > $regular[$i - 1]['sort']) {
            $breaks[] = sprintf('p%d#%d %s after p%d#%d %s', $regular[$i]['page'], $regular[$i]['pos'], gmdate('m-d H:i:s', $regular[$i]['sort']),
                $regular[$i - 1]['page'], $regular[$i - 1]['pos'], gmdate('m-d H:i:s', $regular[$i - 1]['sort']));
        }
    }
    $where = fn (array $list) => implode(' ', array_map(fn ($r) => "p{$r['page']}#{$r['pos']}", $list));
    printf("== %s: %d pages, %d rows, %d promoted%s\n", $site, count($files), count($rows), count($promoted),
        $promoted ? ' at ' . $where([reset($promoted)]) . ' .. ' . $where([end($promoted)]) : '');
    foreach ($files as $page => $file) {
        $p = array_values(array_filter($rows, fn ($r) => $r['page'] === $page + 1 && !$r['promoted']));
        printf("   p%d: %d regular, sort %s .. %s\n", $page + 1, count($p),
            $p ? gmdate('m-d H:i:s', $p[0]['sort']) : '-', $p ? gmdate('m-d H:i:s', end($p)['sort']) : '-');
    }
    $promotedSorted = array_map(fn ($r) => $r['sort'], $promoted);
    printf("   promoted sort times: %s\n", $promoted ? gmdate('m-d H:i', min($promotedSorted)) . ' .. ' . gmdate('m-d H:i', max($promotedSorted)) : '-');
    echo '   order breaks among regular rows: ', count($breaks), $breaks ? ': ' . implode('; ', array_slice($breaks, 0, 5)) : '', "\n";
    echo '   ids on more than one page: ', count($repeated), $repeated ? ': ' . implode(', ', $repeated) : '', "\n";
}
