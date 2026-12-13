<?php
// Polite GET: at least 6 s between requests (across runs), shared cookie jar, every request logged.
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
function polite_get(string $url, array $headers = []): array
{
    $dir = __DIR__ . '/out';
    $stamp = "$dir/last_request";
    $wait = 6 - (microtime(true) - (float) @file_get_contents($stamp));
    if ($wait > 0) { usleep((int) ($wait * 1e6)); }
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
    file_put_contents($stamp, (string) microtime(true));
    file_put_contents("$dir/requests.log", date('c') . " $status " . strlen((string) $body) . " $url\n", FILE_APPEND);
    if (in_array($status, [403, 429, 503], true) || stripos((string) $body, 'captcha') !== false && $status !== 200) {
        fwrite(STDERR, "Stopped: HTTP $status on $url\n");
        exit(2);
    }
    return [$status, $respHeaders, (string) $body];
}
