<?php
// Fetches the detail of every listing in a list.json that is not saved yet, with the headers that
// the site's adapter sends for list pages, no cookies and no redirects followed. At least 10 s between requests.
// Index: the ad URL with ".data" (turbo-stream). Oglasnik: the ad page as the app stores its URL (HTML).
// Saves <id>.<ext>, <id>.<ext>.headers (status line and headers) and <id>.meta.json (bytes on the wire, time) beside
// the list. Stops at the first 403, 429 or 503 and at the first Cloudflare challenge.
// list.json holds the app's row of each listing, exported read-only from a copy of the database: the pick.sql
// beside it, or gone candidates from prototype/detail-gone.php (docs/sources/index.md, docs/sources/oglasnik.md).
// Usage: php prototype/detail-fetch.php index|oglasnik [list.json, default out/details/<site>/list.json] [max requests]
require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\HttpClient\HttpClient;

const GAP = 10;

[, $site, $list, $max] = $argv + [null, null, null, PHP_INT_MAX];
$ext = ['index' => 'data', 'oglasnik' => 'html'][$site] ?? exit("Usage: php prototype/detail-fetch.php index|oglasnik [list.json] [max requests]\n");
$list ??= __DIR__ . "/out/details/$site/list.json";
$dir = dirname($list);

$client = HttpClient::create();
$last = 0.0;
$done = 0;
foreach (json_decode(file_get_contents($list), true, flags: JSON_THROW_ON_ERROR) as $row) {
    $file = "$dir/{$row['external_id']}.$ext";
    if (file_exists($file)) {
        continue;
    }
    if ($done++ >= (int) $max) {
        break;
    }
    $wait = GAP - (microtime(true) - $last);
    if ($wait > 0) {
        usleep((int) ($wait * 1e6));
    }
    $last = microtime(true);
    $url = 'index' === $site ? $row['url'] . '.data' : $row['url'];
    // The same options as IndexAdapter::get() and OglasnikAdapter::fetchPage().
    $response = $client->request('GET', $url, [
        'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
            'Accept-Language' => 'hr-HR,hr;q=0.9,en;q=0.5',
        ],
        'max_redirects' => 0,
        'timeout' => 30,
    ]);
    $status = $response->getStatusCode();
    $body = $response->getContent(false);
    $headers = ['HTTP ' . $status];
    foreach ($response->getHeaders(false) as $name => $values) {
        foreach ($values as $value) {
            $headers[] = "$name: $value";
        }
    }
    file_put_contents($file, $body);
    file_put_contents("$file.headers", implode("\n", $headers) . "\n");
    file_put_contents("$dir/{$row['external_id']}.meta.json", json_encode([
        'url' => $url,
        'status' => $status,
        'bytes_body' => strlen($body),
        'bytes_on_wire' => $response->getInfo('size_download'),
        // What curl sent: the block of its debug log that starts with "> ".
        'request' => preg_match('/^> (.+?)\R\R/ms', (string) $response->getInfo('debug'), $sent) ? preg_split('/\R/', $sent[1]) : null,
        'seconds' => round($response->getInfo('total_time'), 3),
        'fetched_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    fwrite(STDERR, sprintf("%d %d %s\n", $status, strlen($body), $row['external_id']));
    // Index sends the site key of its own Turnstile in every response, so the word alone is no challenge.
    $challenge = isset($response->getHeaders(false)['cf-mitigated']) || str_contains($body, '<title>Just a moment');
    if (in_array($status, [403, 429, 503], true) || $challenge) {
        fwrite(STDERR, "Stopped: HTTP $status" . ($challenge ? ', a Cloudflare challenge' : '') . "\n");
        exit(2);
    }
}
