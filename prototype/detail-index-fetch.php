<?php
// Fetches the detail (".data") of every listing in out/details/index/list.json that is not saved yet, with the
// headers that IndexAdapter sends, no cookies and no redirects followed. At least 10 s between requests.
// Saves <code>.data, <code>.data.headers (status line and headers) and <code>.meta.json (bytes on the wire, time).
// list.json is the app's row of each listing, exported read-only from a copy of the database (docs/sources/index.md).
// Usage: php prototype/detail-index-fetch.php
require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\HttpClient\HttpClient;

const DIR = __DIR__ . '/out/details/index';
const GAP = 10;

$client = HttpClient::create();
$last = 0.0;
foreach (json_decode(file_get_contents(DIR . '/list.json'), true, flags: JSON_THROW_ON_ERROR) as $row) {
    $file = DIR . "/{$row['external_id']}.data";
    if (file_exists($file)) {
        continue;
    }
    $wait = GAP - (microtime(true) - $last);
    if ($wait > 0) {
        usleep((int) ($wait * 1e6));
    }
    $last = microtime(true);
    $url = $row['url'] . '.data';
    // The same options as IndexAdapter::get().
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
    file_put_contents(DIR . "/{$row['external_id']}.meta.json", json_encode([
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
    if (in_array($status, [403, 429, 503], true)) {
        fwrite(STDERR, "Stopped: HTTP $status\n");
        exit(2);
    }
}
