<?php
// Throwaway prototype. Usage:
//   php prototype/njuskalo.php list            fetch the list page once (skipped if out/njuskalo-list.html exists)
//   php prototype/njuskalo.php detail [url]    fetch one detail page once (default: first regular listing)
//   php prototype/njuskalo.php decode          decode saved HTML into out/njuskalo.json (no network)
// Njuškalo's Radware blocks after 2-3 requests a minute: keep at least 60 s between requests, never retry.

const LIST_URL = 'https://www.njuskalo.hr/iznajmljivanje-stanova/zagreb?sort=new';
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0';

$out = __DIR__ . '/out';
@mkdir($out, 0700, true);
$cmd = $argv[1] ?? 'decode';

function fetch(string $url, ?string $referer, string $out, string $name): void
{
    $file = "$out/njuskalo-$name.html";
    if (file_exists($file)) { fwrite(STDERR, "$file exists, not fetching\n"); return; }
    $headers = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: hr,en-US;q=0.7,en;q=0.3',
        'Upgrade-Insecure-Requests: 1',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: ' . ($referer ? 'same-origin' : 'none'),
        'Sec-Fetch-User: ?1',
        'Priority: u=0, i',
    ];
    if ($referer) $headers[] = "Referer: $referer";
    $respHeaders = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => UA,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
        CURLOPT_COOKIEFILE => "$out/njuskalo-cookies.txt",
        CURLOPT_COOKIEJAR => "$out/njuskalo-cookies.txt",
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$respHeaders) { $respHeaders .= $h; return strlen($h); },
    ]);
    $t = microtime(true);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $log = sprintf("%s GET %s -> %d, %d bytes, %.2f s, redirect=%s\n%s\n",
        date('c'), $url, $status, strlen((string) $body), microtime(true) - $t,
        curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '-', $respHeaders);
    file_put_contents("$out/njuskalo-requests.log", $log, FILE_APPEND);
    echo $log;
    if ($status !== 200 || !str_contains((string) $body, '__INITIAL_STATE__')) {
        file_put_contents("$out/njuskalo-$name.blocked.html", (string) $body);
        fwrite(STDERR, "Not a usable page (status $status). Stop here, do not retry.\n");
        exit(1);
    }
    file_put_contents($file, $body);
}

// Pull the JSON object that follows window.__INITIAL_STATE__= by matching braces.
function initialState(string $html): array
{
    $p = strpos($html, '__INITIAL_STATE__');
    if ($p === false) throw new RuntimeException('no __INITIAL_STATE__');
    $start = strpos($html, '{', $p);
    $depth = 0; $inStr = false; $len = strlen($html);
    for ($i = $start; $i < $len; $i++) {
        $c = $html[$i];
        if ($inStr) { if ($c === '\\') $i++; elseif ($c === '"') $inStr = false; continue; }
        if ($c === '"') $inStr = true;
        elseif ($c === '{') $depth++;
        elseif ($c === '}' && --$depth === 0) break;
    }
    $json = substr($html, $start, $i - $start + 1);
    $data = json_decode($json, true);
    if ($data === null) $data = json_decode(preg_replace('/(?<=[:\[,])undefined(?=[,\]}])/', 'null', $json), true);
    if ($data === null) throw new RuntimeException('state is not JSON: ' . json_last_error_msg());
    return $data;
}

function jsonLd(string $html): array
{
    preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#s', $html, $m);
    return array_map(fn($s) => json_decode($s, true), $m[1]);
}

if ($cmd === 'list') {
    fetch(LIST_URL, null, $out, 'list');
} elseif ($cmd === 'detail') {
    $url = $argv[2] ?? null;
    if (!$url) {
        $s = initialState(file_get_contents("$out/njuskalo-list.html"));
        $l = $s['browseListings']['pageData']['regularListings'][0];
        $url = "https://www.njuskalo.hr" . $l["url"];
    }
    fetch($url, LIST_URL, $out, 'detail');
} elseif ($cmd === 'decode') {
    $result = ['source' => 'njuskalo', 'listUrl' => LIST_URL];
    if (file_exists("$out/njuskalo-list.html")) {
        $html = file_get_contents("$out/njuskalo-list.html");
        $s = initialState($html);
        file_put_contents("$out/njuskalo-list-state.json", json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $pd = $s['browseListings']['pageData'] ?? [];
        $result['list'] = [
            'stateKeys' => array_keys($s),
            'pageDataKeys' => array_keys($pd),
            'listingsCount' => $pd['listingsCount'] ?? null,
            'totalPageCount' => $pd['totalPageCount'] ?? null,
            'regular' => $pd['regularListings'] ?? [],
            'promoted' => $pd['promotedListings'] ?? [],
            'jsonLd' => jsonLd($html),
        ];
    }
    if (file_exists("$out/njuskalo-detail.html")) {
        $html = file_get_contents("$out/njuskalo-detail.html");
        $s = initialState($html);
        file_put_contents("$out/njuskalo-detail-state.json", json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $result['detail'] = ['pageData' => $s['listingDetailStore']['pageData'] ?? $s, 'jsonLd' => jsonLd($html)];
    }
    file_put_contents("$out/njuskalo.json", json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo "wrote $out/njuskalo.json: ", count($result['list']['regular'] ?? []), " regular, ",
        count($result['list']['promoted'] ?? []), " promoted, detail ", isset($result['detail']) ? 'yes' : 'no', "\n";
}
