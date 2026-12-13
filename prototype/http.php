<?php
// Polite requests for the prototype scripts. Every request is logged, and a lock on a stamp file keeps
// requests to one site apart across processes, so a script can run while the hourly series runs.
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

/** @return resource the locked stamp file, after waiting until $gap seconds have passed since the last request */
function gap_lock(string $stamp, float $gap)
{
    $fh = fopen($stamp, 'c+');
    flock($fh, LOCK_EX);
    $wait = $gap - (microtime(true) - (float) stream_get_contents($fh));
    if ($wait > 0) { usleep((int) ($wait * 1e6)); }
    return $fh;
}

/** @param resource $fh */
function gap_unlock($fh): void
{
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, (string) microtime(true));
    flock($fh, LOCK_UN);
    fclose($fh);
}

// Oglasnik and Index: at least 6 s between requests, shared cookie jar. Stops the script on 403, 429 or 503.
function polite_get(string $url, array $headers = []): array
{
    $dir = __DIR__ . '/out';
    $lock = gap_lock("$dir/last_request", 6);
    $ch = curl_init($url);
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING => '',
        CURLOPT_COOKIEJAR => "$dir/cookies.txt",
        CURLOPT_COOKIEFILE => "$dir/cookies.txt",
        CURLOPT_USERAGENT => UA,
        CURLOPT_HTTPHEADER => array_merge(['Accept-Language: hr-HR,hr;q=0.9,en;q=0.5'], $headers),
        CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$respHeaders) { $respHeaders[] = trim($h); return strlen($h); },
        CURLOPT_TIMEOUT => 30,
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch); // writes the cookie jar before the lock is released
    gap_unlock($lock);
    file_put_contents("$dir/requests.log", date('c') . " $status " . strlen((string) $body) . " $url\n", FILE_APPEND);
    if (in_array($status, [403, 429, 503], true) || stripos((string) $body, 'captcha') !== false && $status !== 200) {
        fwrite(STDERR, "Stopped: HTTP $status on $url\n");
        exit(2);
    }
    return [$status, $respHeaders, (string) $body];
}

function save(string $file, array $headers, string $body): void
{
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, $body);
    file_put_contents("$file.headers", implode("\n", $headers));
}

// GET through polite_get, saved once: a response already on disk is not fetched again.
function cached(string $file, string $url, array $headers = []): string
{
    if (!file_exists($file)) {
        [$status, $h, $body] = polite_get($url, $headers);
        save($file, $h, $body);
        fwrite(STDERR, "$status " . strlen($body) . " $url\n");
    }
    return file_get_contents($file);
}

// Njuškalo's Android API (prototype/Njuškalo-apk/NOTES.md): at least 30 s apart, one token until it expires,
// cookies carried over from every response. Stops the script at the first response that is not 200 JSON.
const NJ_API = 'https://iapi.njuskalo.hr/ccapi';
const NJ_DIR = __DIR__ . '/out/njuskalo-app';
const NJ_FINGERPRINT = 'a1b2c3d4e5f60718';
const NJ_UA = 'Dalvik/2.1.0 (Linux; U; Android 14; Pixel 7 Build/UQ1A.240205.004)';
const NJ_GAP = 35;

function nj_send(string $path, array $headers, ?string $post = null): array
{
    $lock = gap_lock(NJ_DIR . '/last_request', NJ_GAP);
    $cookieFile = NJ_DIR . '/cookies.json';
    $cookies = json_decode((string) @file_get_contents($cookieFile), true) ?: [];
    $headers[] = 'X-Fingerprint: ' . NJ_FINGERPRINT;
    if ($cookies) { $headers[] = 'Cookie: ' . implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($cookies), $cookies)); }
    $respHeaders = [];
    $ch = curl_init(NJ_API . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => NJ_UA,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$respHeaders) { $respHeaders[] = trim($h); return strlen($h); },
        CURLOPT_TIMEOUT => 30,
    ] + ($post === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]));
    $body = (string) curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    foreach ($respHeaders as $h) {
        if (preg_match('/^set-cookie: ([^=]+)=([^;]*)/i', $h, $m)) { $cookies[$m[1]] = $m[2]; }
    }
    file_put_contents($cookieFile, json_encode($cookies, JSON_PRETTY_PRINT));
    gap_unlock($lock);
    file_put_contents(NJ_DIR . '/requests.log', date('c') . " $status " . strlen($body) . " $path\n", FILE_APPEND);
    fwrite(STDERR, "$status " . strlen($body) . " $path\n");
    if ($status !== 200 || !str_contains($type, 'json') || preg_match('/captcha|perfdrive/i', $body)) {
        save(NJ_DIR . '/blocked-' . date('Ymd-His') . '.body', $respHeaders, $body);
        fwrite(STDERR, "Stopped: HTTP $status, $type on $path. Not retrying.\n");
        exit(2);
    }
    return [$status, $respHeaders, $body];
}

// The token in token.json, or a new one from the client credentials in NOTES.md when it expires within 10 min.
function nj_token(): string
{
    $file = NJ_DIR . '/token.json';
    $token = json_decode((string) @file_get_contents($file), true);
    if ($token === null) {
        $first = json_decode(file_get_contents(NJ_DIR . '/01-token.body'), true);
        $token = ['access_token' => $first['access_token'],
            'expires_at' => strtotime(parse_ini_file(NJ_DIR . '/01-token.meta')['started_at']) + $first['expires_in']];
    }
    if ($token['expires_at'] - 600 < time()) {
        $notes = file_get_contents(__DIR__ . '/Njuškalo-apk/NOTES.md');
        preg_match('/^client_id=(\S+)$/m', $notes, $id);
        preg_match('/^client_secret=(\S+)$/m', $notes, $secret);
        $started = time();
        [, $h, $body] = nj_send('/v2/token', [
            'Authorization: Basic ' . base64_encode("$id[1]:$secret[1]"),
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded;charset=UTF-8',
        ], 'grant_type=client_credentials');
        save(NJ_DIR . '/token-' . date('Ymd-His', $started) . '.body', $h, $body);
        $new = json_decode($body, true);
        $token = ['access_token' => $new['access_token'], 'expires_at' => $started + $new['expires_in']];
    }
    file_put_contents($file, json_encode($token));
    return $token['access_token'];
}

function nj_request(string $path): array
{
    return nj_send($path, [
        'Authorization: Bearer ' . nj_token(),
        'Accept: application/vnd.api+json',
        'Content-Type: application/vnd.api+json',
        'X-Client-Application-Version: 10005613',
    ]);
}

// nj_request, saved once: a response already on disk is not fetched again.
function nj_get(string $file, string $path): array
{
    if (!file_exists($file)) {
        [, $h, $body] = nj_request($path);
        save($file, $h, $body);
    }
    return json_decode(file_get_contents($file), true);
}
