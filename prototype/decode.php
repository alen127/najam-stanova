<?php
// Decoders for saved responses, shared by the prototype scripts and inventory.php.
require_once __DIR__ . '/turbo.php';

// Oglasnik: the ads of a list page, from the React Server Components "flight" strings in the HTML.
// A long text is a row of its own ("1a7:T<length in bytes, hex>,<text>") and the ad refers to it as "$1a7";
// the description is resolved here.
function oglasnik_ads(string $html): array
{
    $flight = '';
    foreach (array_slice(explode('self.__next_f.push([1,"', $html), 1) as $part) {
        $flight .= json_decode('"' . substr($part, 0, strpos($part, '"])')) . '"');
    }
    $ads = [];
    $off = 0;
    while (($p = strpos($flight, '"ad":{"id":', $off)) !== false) {
        $start = $p + 5;
        $depth = 0;
        $inStr = false;
        for ($i = $start; $i < strlen($flight); $i++) {
            $ch = $flight[$i];
            if ($inStr) {
                if ($ch === '\\') { $i++; } elseif ($ch === '"') { $inStr = false; }
                continue;
            }
            if ($ch === '"') { $inStr = true; } elseif ($ch === '{') { $depth++; } elseif ($ch === '}' && --$depth === 0) { break; }
        }
        $ad = json_decode(substr($flight, $start, $i - $start + 1), true);
        if (is_string($ad['description'] ?? null) && preg_match('/^\$([0-9a-f]+)$/', $ad['description'], $m)
            && preg_match('/(?:^|\n)' . $m[1] . ':T([0-9a-f]+),/', $flight, $row, PREG_OFFSET_CAPTURE)) {
            $ad['description'] = substr($flight, $row[0][1] + strlen($row[0][0]), hexdec($row[1][0]));
        }
        $ads[] = $ad;
        $off = $i;
    }
    return $ads;
}

// Index: the turbo-stream that React Router inlines in a page's HTML (streamController.enqueue("...")).
function index_inline_stream(string $html): mixed
{
    preg_match_all('/streamController\.enqueue\((".*?")\);/s', $html, $m);
    return turbo_decode(implode('', array_map(fn ($s) => json_decode($s), $m[1])));
}

// Njuškalo website: the JSON object that follows window.__INITIAL_STATE__=, found by matching braces.
function njuskalo_state(string $html): array
{
    $p = strpos($html, '__INITIAL_STATE__');
    if ($p === false) { throw new RuntimeException('no __INITIAL_STATE__'); }
    $start = strpos($html, '{', $p);
    $depth = 0;
    $inStr = false;
    $len = strlen($html);
    for ($i = $start; $i < $len; $i++) {
        $c = $html[$i];
        if ($inStr) {
            if ($c === '\\') { $i++; } elseif ($c === '"') { $inStr = false; }
            continue;
        }
        if ($c === '"') { $inStr = true; } elseif ($c === '{') { $depth++; } elseif ($c === '}' && --$depth === 0) { break; }
    }
    $json = substr($html, $start, $i - $start + 1);
    $data = json_decode($json, true);
    if ($data === null) { $data = json_decode(preg_replace('/(?<=[:\[,])undefined(?=[,\]}])/', 'null', $json), true); }
    if ($data === null) { throw new RuntimeException('state is not JSON: ' . json_last_error_msg()); }
    return $data;
}

// The rows of one saved list page, the same shape for each site: id, title, text (description, when the list
// has it), price, sort (unix time of the position in the newest-first order), first (unix time of the first
// publication, only where the list has it, else null) and promoted.
// $site is oglasnik (HTML), index (.data) or njuskalo (app API JSON).
function list_rows(string $site, string $body): array
{
    $rows = [];
    if ($site === 'oglasnik') {
        foreach (oglasnik_ads($body) as $a) {
            $rows[] = ['id' => (string) $a['id'], 'title' => $a['title'], 'text' => strip_tags((string) $a['description']),
                'price' => $a['price']['value'] ?? null, 'sort' => $a['sort_date'], 'first' => null, 'promoted' => $a['product'] !== 'osnovni'];
        }
    } elseif ($site === 'index') {
        foreach (turbo_decode($body)['routes/seo-page']['data']['data']['listing']['ads'] ?? [] as $a) {
            $rows[] = ['id' => (string) $a['code'], 'title' => $a['title'], 'text' => '', 'price' => $a['price'],
                'sort' => strtotime($a['renewalTime'] ?? $a['postedTime']), 'first' => null, 'promoted' => $a['isPromoted']];
        }
    } elseif ($site === 'njuskalo') {
        foreach (json_decode($body, true)['data'] ?? [] as $a) {
            $x = $a['attributes'];
            $rows[] = ['id' => (string) $a['id'], 'title' => $x['title'], 'text' => (string) $x['description'], 'price' => $x['price'],
                'sort' => strtotime($x['createdAt']), 'first' => strtotime($x['firstCreatedAt']), 'promoted' => false];
        }
    }
    return $rows;
}
