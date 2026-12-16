<?php
// Njuškalo's app API detail (GET /ccapi/v2/classified-page/<id>?include=360View): what it holds, how full, and how
// it compares with the list that the app stores. docs/sources/njuskalo.md, section "Detail", has the findings.
//
// php prototype/detail-njuskalo.php
//     Reads the saved details and their list ads, no network. Prints the inventory as Markdown and writes it to
//     out/details/njuskalo/inventory.json. It prints no personal data and no free text, only counts and shapes.
// php prototype/detail-njuskalo.php list <responses dir> <id>...
//     Copies the newest ad of each id from the app's stored ad-browse responses (var/data/responses/njuskalo of the
//     data volume, copied out with `docker compose cp`) to out/details/njuskalo/<id>.list.json, as a page of one ad.
// php prototype/detail-njuskalo.php fetch <id>...
//     Fetches the details that are not on disk yet, through NjuskaloAdapter's own token and headers, one every 65 s,
//     and never while the worker runs a Njuškalo fetch. Needs NJUSKALO_CLIENT_ID and NJUSKALO_CLIENT_SECRET, and
//     KERNEL_SECRET (the app's kernel.secret, which gives the worker's fingerprint) in the environment.
//     Stops at the first answer that is neither 200 JSON nor a JSON 404 or 410.
// php prototype/detail-njuskalo.php parse
//     Reads every saved detail through NjuskaloAdapter::parseDetail(), no network, and prints how each sample was
//     classed and how many samples fill each column and attribute, beside the count of docs/sources/njuskalo.md.
require __DIR__ . '/../vendor/autoload.php';

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Scraper\LabelParser;
use App\Scraper\ListingData;
use App\Scraper\Njuskalo\NjuskaloAdapter;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\JsonStreamer\JsonStreamReader;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

const OUT = __DIR__ . '/out';
const DETAILS = OUT . '/details/njuskalo';
const APP = '/home/alen/najam-stanova';

function adapter(bool $network = false): NjuskaloAdapter
{
    $limiter = new RateLimiterFactory($network
        ? ['id' => 'detail', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '65 seconds']]
        : ['id' => 'detail', 'policy' => 'no_limit'], new InMemoryStorage());

    return new NjuskaloAdapter(
        HttpClient::create(),
        JsonStreamReader::create(),
        // The token and the cookies outlive one run of the script, outside the repository.
        $network ? new FilesystemAdapter('detail-njuskalo', 0, sys_get_temp_dir() . '/detail-njuskalo-cache') : new ArrayAdapter(),
        $limiter,
        getenv('NJUSKALO_CLIENT_ID') ?: '',
        getenv('NJUSKALO_CLIENT_SECRET') ?: '',
        getenv('KERNEL_SECRET') ?: 'prototype',
        new Clock(),
    );
}

/** The number of Njuškalo runs of the worker that have not ended, from its database. */
function runningFetches(): int
{
    $sql = "SELECT COUNT(*) FROM fetch_run r JOIN source_place p ON p.id=r.place_id WHERE r.outcome IS NULL AND p.source='njuskalo'";
    $out = shell_exec('cd ' . escapeshellarg(APP) . ' && docker compose exec -T app bin/console dbal:run-sql --force-fetch ' . escapeshellarg($sql) . ' 2>&1');
    if (!is_string($out) || 1 !== preg_match('/^\s*(\d+)\s*$/m', $out, $m)) {
        throw new RuntimeException("The worker's runs could not be read: $out");
    }

    return (int) $m[1];
}

function fetch(array $ids): void
{
    $adapter = adapter(true);
    // The private accessToken() and send() make the request of fetchDetail(), and give the response with its info.
    $get = function (string $url): Symfony\Contracts\HttpClient\ResponseInterface {
        return $this->send('GET', $url, [
            'Authorization' => 'Bearer ' . $this->accessToken(null),
            'Accept' => 'application/vnd.api+json',
            'Content-Type' => 'application/vnd.api+json',
            'X-Client-Application-Version' => self::APP_VERSION,
        ]);
    };
    @mkdir(DETAILS, 0777, true);
    foreach ($ids as $id) {
        $file = DETAILS . "/$id.json";
        if (file_exists($file)) {
            continue;
        }
        for ($waited = 0; runningFetches() > 0; $waited += 30) {
            if ($waited > 1200) {
                throw new RuntimeException('The worker has been in a Njuškalo run for 20 minutes.');
            }
            fwrite(STDERR, "The worker is in a Njuškalo run, waiting.\n");
            sleep(30);
        }
        $url = "https://iapi.njuskalo.hr/ccapi/v2/classified-page/$id?include=360View";
        $response = $get->call($adapter, $url);
        $status = $response->getStatusCode();
        $headers = $response->getHeaders(false);
        $body = $response->getContent(false);
        $info = $response->getInfo();
        $lines = [$info['response_headers'][0] ?? "HTTP $status"];
        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $lines[] = "$name: $value";
            }
        }
        file_put_contents($file, $body);
        file_put_contents("$file.headers", implode("\n", $lines) . "\n");
        file_put_contents("$file.meta", json_encode([
            'url' => $url,
            'status' => $status,
            'fetched_at' => gmdate('c', strtotime($headers['date'][0] ?? 'now')),
            'body_bytes' => strlen($body),
            'download_bytes' => $info['size_download'] ?? null,
            'redirect_url' => $info['redirect_url'] ?? null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $type = $headers['content-type'][0] ?? '';
        fwrite(STDERR, sprintf("%s %d %s %d bytes\n", $id, $status, $type, strlen($body)));
        $gone = in_array($status, [404, 410], true) && str_contains($type, 'json');
        if (200 !== $status && !$gone || !str_contains($type, 'json') || 1 === preg_match('/captcha|perfdrive/i', $body)) {
            fwrite(STDERR, "Stopped at $id: HTTP $status, $type. No more requests.\n");
            exit(2);
        }
    }
}

function listAds(string $dir, array $ids): void
{
    $wanted = array_flip($ids);
    $newest = [];
    foreach (glob("$dir/*/*.gz") as $gz) {
        $page = json_decode(gzdecode(file_get_contents($gz)), true);
        $included = [];
        foreach ($page['included'] ?? [] as $r) {
            $included[$r['type'] . ' ' . $r['id']] = $r;
        }
        foreach ($page['data'] ?? [] as $ad) {
            if (!isset($wanted[$ad['id']]) || ($newest[$ad['id']]['data'][0]['attributes']['createdAt'] ?? '') > $ad['attributes']['createdAt']) {
                continue;
            }
            // The ad and what NjuskaloAdapter follows from it: the user, the main image and its browse variation.
            $keep = [];
            $follow = static function (?array $ref) use (&$follow, &$keep, $included): void {
                $r = null === $ref ? null : $included[$ref['type'] . ' ' . $ref['id']] ?? null;
                if (null !== $r && !isset($keep[$r['type'] . ' ' . $r['id']])) {
                    $keep[$r['type'] . ' ' . $r['id']] = $r;
                    foreach ($r['relationships'] ?? [] as $rel) {
                        if (isset($rel['data']['type'])) {
                            $follow($rel['data']);
                        }
                    }
                }
            };
            foreach (['user', 'mainImage'] as $rel) {
                $follow($ad['relationships'][$rel]['data'] ?? null);
            }
            $newest[$ad['id']] = ['data' => [$ad], 'included' => array_values($keep), 'links' => ['next' => null], 'source' => basename($gz)];
        }
    }
    @mkdir(DETAILS, 0777, true);
    foreach ($ids as $id) {
        if (!isset($newest[$id])) {
            fwrite(STDERR, "$id is in no stored response.\n");
            continue;
        }
        file_put_contents(DETAILS . "/$id.list.json", json_encode($newest[$id], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
}

// Paths whose values are personal data or free text: the inventory gives their shape, never a value.
const PRIVATE_PATHS = '/^(contact-info-display-element|dial-phone-number-action|internal-url-action|user-classifieds-action|public-profile-page-action|callback-action)\.'
    . '|^text-display-element\.label|^map-classified-list-item\.|^mediaItem\.|^imageVariation\.|\.title$|Url$|url$|^data\.attributes\.ownerId|seller_id|listing_title|listing_deep_link|listing_image_url|xtpage|keyvalue\.Ulica|keyvalue\.Šifra objekta/u';

/** @return list<array{id: string, file: string, place: ?string}> the saved details: one per city in out/cities/, the first app sample, the fetched ones */
function samples(): array
{
    $samples = [];
    foreach ([...glob(OUT . '/cities/*/njuskalo-detail.json'), OUT . '/njuskalo-app/03-detail.body', ...glob(DETAILS . '/*[0-9].json')] as $file) {
        $id = preg_match('~/(\d+)\.json$~', $file, $m) ? $m[1] : (string) json_decode(file_get_contents($file), true)['data']['id'];
        $samples[] = ['id' => $id, 'file' => $file, 'place' => preg_match('~/cities/([^/]+)/~', $file, $m) ? $m[1] : null];
    }

    return $samples;
}

/** A value's shape: digits become N, so "65 m²" and "70 m²" are one shape. */
function shape(mixed $v, bool $private = false): string
{
    return match (true) {
        $private && is_string($v) => 'string',
        null === $v => 'null',
        is_bool($v) => 'bool',
        is_int($v) => 'int',
        is_float($v) => 'float',
        is_array($v) => array_is_list($v) ? 'list' : 'object',
        default => 'string "' . preg_replace('/\d+/', 'N', mb_strimwidth($v, 0, 40, '…')) . '"',
    };
}

function flatten(mixed $v, string $path, array &$into): void
{
    if (is_array($v) && [] !== $v) {
        foreach ($v as $k => $item) {
            flatten($item, $path . (array_is_list($v) ? '[]' : ".$k"), $into);
        }

        return;
    }
    $into[$path][] = $v;
}

/**
 * One detail, read: its paths, its key-value attributes, the bullets of its additional information, and what the
 * app would take from it.
 *
 * @return array<string, mixed> paths, kv (the basic attributes by label), bullets ("group > name" => value, or null for a
 *                              flag), types and bytes (by included type), and the values read for the normalized fields
 */
function readDetail(array $doc): array
{
    $paths = [];
    flatten($doc['data']['attributes'] ?? [], 'data.attributes', $paths);
    flatten($doc['data']['meta'] ?? [], 'data.meta', $paths);
    $byKey = $types = $bytes = [];
    foreach ($doc['included'] ?? [] as $r) {
        $byKey[$r['type'] . ' ' . $r['id']] = $r;
        $types[$r['type']] = ($types[$r['type']] ?? 0) + 1;
        $bytes[$r['type']] = ($bytes[$r['type']] ?? 0) + strlen(json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        flatten($r['attributes'] ?? [], $r['type'], $paths);
    }
    $text = static fn (?array $ref): ?string => null === $ref ? null : $byKey['text-display-element ' . $ref['id']]['attributes']['label'] ?? null;
    $kv = $bullets = [];
    foreach ($doc['included'] ?? [] as $r) {
        if ('key-value-display-element' !== $r['type']) {
            continue;
        }
        $key = rtrim((string) $text($r['relationships']['key']['data'] ?? null), ':');
        $value = (string) $text($r['relationships']['value']['data'] ?? null);
        if ('vertical' !== ($r['attributes']['contentMode'] ?? null)) {
            $kv[$key] = $value;
            continue;
        }
        // "• Name: value" lines, or "• Name" for a property the flat has. The group's key is not unique: Njuškalo
        // labels both the heating group and the bathroom group "Grijanje:".
        foreach (explode("\n", $value) as $line) {
            $line = trim(ltrim(trim($line), '•'));
            if ('' === $line) {
                continue;
            }
            [$name, $v] = str_contains($line, ': ') ? explode(': ', $line, 2) : [$line, null];
            $bullets["$key > $name"] = $v;
        }
    }
    foreach ($kv as $k => $v) {
        $paths["keyvalue.$k"][] = $v;
    }
    foreach ($bullets as $k => $v) {
        $paths["bullet.$k"][] = $v ?? true;
    }
    $gallery = current(array_filter($doc['included'] ?? [], static fn ($r) => 'media-gallery-display-element' === $r['type']));
    $current = $byKey['map-classified-list-item ' . ($doc['data']['id'] ?? '')]['attributes'] ?? null;
    $map = current(array_filter($doc['included'] ?? [], static fn ($r) => 'map-display-element' === $r['type']));
    $description = $byKey['text-display-element expandable-text-1']['attributes']['label'] ?? null;

    return ['paths' => $paths, 'kv' => $kv, 'bullets' => $bullets, 'types' => $types, 'bytes' => $bytes,
        'photos' => false === $gallery ? 0 : count($gallery['relationships']['mediaItems']['data'] ?? []),
        'point' => $current['coordinates'] ?? null, 'approximate' => $current['isApproximateLocationOnMap'] ?? null,
        'radius' => false === $map ? null : $map['attributes']['approximateLocationRadius'] ?? null,
        'description' => null === $description ? null : mb_strlen($description),
        'descriptionPhone' => null !== $description && 1 === preg_match('/(?:\+385|\b0)\s?\d{1,2}[\s\/-]?\d{3}[\s-]?\d{3,4}\b/', $description),
        'descriptionEmail' => null !== $description && 1 === preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $description),
        'price' => $byKey['price-display-element price']['attributes']['primary'] ?? null,
        'state' => $doc['data']['attributes']['state'] ?? null,
        'userType' => $doc['data']['attributes']['userType'] ?? null,
        'residential' => current(array_filter($doc['included'] ?? [], static fn ($r) => 'contact-info-display-element' === $r['type']))['attributes']['adOwnerIsResidentialSeller']['isAdOwnerResidentialSeller'] ?? null,
    ];
}

/** The page of one ad that NjuskaloAdapter::parse() reads: from details/, or from a saved list that holds the ad. */
function listPage(string $id): ?string
{
    if (file_exists($file = DETAILS . "/$id.list.json")) {
        return file_get_contents($file);
    }
    foreach ([...glob(OUT . '/cities/*/njuskalo-list*.json'), OUT . '/njuskalo-app/02-browse.body'] as $file) {
        $page = json_decode(file_get_contents($file), true);
        foreach ($page['data'] ?? [] as $ad) {
            if ($ad['id'] === $id) {
                return json_encode(['data' => [$ad], 'included' => $page['included'], 'links' => ['next' => null]]);
            }
        }
    }

    return null;
}

/** @return array{0: ?ListingData, 1: array} what the app stores from the list, and the raw abstract and highlights */
function listed(string $id, ?string $city): array
{
    $page = listPage($id);
    if (null === $page) {
        return [null, []];
    }
    $ad = json_decode($page, true)['data'][0];
    $county = new Location(LocationKind::County, 'County', 'osm:r1');
    $names = array_reverse(explode(' - ', $ad['attributes']['location'], 2));
    $place = null === $city
        ? new SourcePlace(Source::Njuskalo, '1153', 'Grad Zagreb', null, $county, watched: true)
        : new SourcePlace(Source::Njuskalo, '1', $names[0], new SourcePlace(Source::Njuskalo, '2', 'County', null, $county), $county, watched: true);
    $parsed = adapter()->parse(new RawResponse('https://iapi.njuskalo.hr/', 200, ['content-type' => ['application/vnd.api+json']], $page), $place);

    return [$parsed->listings[0] ?? null, $ad['attributes']];
}

/** "13.12.2026." or "13.12.2026. u 21:02", Zagreb time. */
function siteDate(?string $text): ?DateTimeImmutable
{
    if (null === $text || 1 !== preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})\.(?: u (\d{1,2}):(\d{2}))?$/', $text, $m)) {
        return null;
    }

    return new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d', $m[3], $m[2], $m[1], $m[4] ?? 0, $m[5] ?? 0), new DateTimeZone('Europe/Zagreb'));
}

/** "700 EUR", "1.199 €", "50 EUR": whole euros. */
function euros(?string $text): ?int
{
    return null !== $text && 1 === preg_match('/^([\d.]+)(?:,\d+)?\s*(?:EUR|€)$/u', trim($text), $m) ? (int) str_replace('.', '', $m[1]) : null;
}

function inventory(): void
{
    $rows = [];
    foreach (samples() as $s) {
        $raw = file_get_contents($s['file']);
        $doc = json_decode($raw, true);
        $d = readDetail($doc);
        [$list, $listRaw] = listed($s['id'], $s['place']);
        $rows[] = ['sample' => $s, 'bytes' => strlen($raw), 'gzip' => strlen(gzencode($raw, 6)), 'detail' => $d, 'list' => $list, 'listRaw' => $listRaw,
            'status' => json_decode((string) @file_get_contents($s['file'] . '.meta'), true)['status'] ?? 200];
    }
    $n = count($rows);
    $report = ['samples' => $n];

    // 1. Every path, with its fill and its shapes.
    $paths = [];
    foreach ($rows as $r) {
        foreach ($r['detail']['paths'] as $path => $values) {
            $filled = array_filter($values, static fn ($v) => null !== $v && '' !== $v && [] !== $v);
            $p = &$paths[$path];
            $p['in'] = ($p['in'] ?? 0) + 1;
            $p['filled'] = ($p['filled'] ?? 0) + ([] === $filled ? 0 : 1);
            foreach ($values as $v) {
                $p['shapes'][shape($v, 1 === preg_match(PRIVATE_PATHS, $path))] = true;
                if (is_int($v) || is_float($v)) {
                    $p['min'] = min($p['min'] ?? $v, $v);
                    $p['max'] = max($p['max'] ?? $v, $v);
                }
                if (is_scalar($v) && 1 !== preg_match(PRIVATE_PATHS, $path)) {
                    $p['values'][(string) (is_bool($v) ? var_export($v, true) : $v)] = true;
                }
            }
            unset($p);
        }
    }
    ksort($paths);
    echo "## Paths ($n samples)\n\n| Path | Has it | Filled | Shape | Values |\n| --- | ---: | ---: | --- | --- |\n";
    foreach ($paths as $path => $p) {
        $values = array_keys($p['values'] ?? []);
        $enum = match (true) {
            1 === preg_match(PRIVATE_PATHS, $path) => 'private or free text',
            isset($p['min']) && count($values) > 6 => "{$p['min']} to {$p['max']}",
            count($values) <= 6 => implode(', ', array_map(static fn ($v) => '`' . str_replace(["\n", '|'], [' / ', '\|'], mb_strimwidth((string) $v, 0, 50, '…')) . '`', $values)),
            default => count($values) . ' values',
        };
        $shapes = implode(', ', array_keys($p['shapes']));
        echo "| `$path` | {$p['in']} | {$p['filled']} | " . str_replace('|', '\|', mb_strimwidth($shapes, 0, 120, '…')) . " | $enum |\n";
        $report['paths'][$path] = ['in' => $p['in'], 'filled' => $p['filled'], 'shapes' => array_keys($p['shapes'])] + (1 === preg_match(PRIVATE_PATHS, $path) ? [] : ['values' => array_slice($values, 0, 20)]);
    }

    // 3. The attributes a renter asks about, normalized.
    $rooms = static fn (array $d) => null === ($v = $d['kv']['Broj soba'] ?? null) ? null : LabelParser::parseRooms($v);
    $floor = static fn (array $d) => null === ($v = $d['kv']['Kat'] ?? null) ? null : LabelParser::parseFloor($v);
    $bullet = static function (array $d, string $pattern): mixed {
        foreach ($d['bullets'] as $k => $v) {
            if (1 === preg_match($pattern, $k)) {
                return $v ?? true;
            }
        }

        return null;
    };
    // The flags of a group, such as the heating systems: the bullets without a value.
    $group = static function (array $d, string $name): ?string {
        $flags = [];
        foreach ($d['bullets'] as $k => $v) {
            if (null === $v && str_starts_with($k, "$name > ")) {
                $flags[] = substr($k, strlen("$name > "));
            }
        }

        return implode(', ', $flags) ?: null;
    };
    $fields = [
        'description (characters)' => static fn ($d) => $d['description'],
        'description with a phone number' => static fn ($d) => $d['descriptionPhone'] ?: null,
        'description with an email address' => static fn ($d) => $d['descriptionEmail'] ?: null,
        'photos' => static fn ($d) => $d['photos'] ?: null,
        'deposit (EUR)' => static fn ($d) => euros($bullet($d, '/^Troškovi > Iznos pologa$/')),
        'utilities (EUR a month)' => static fn ($d) => euros($bullet($d, '/^Troškovi > Prosječni iznos režija$/')),
        'agency fee for the tenant (EUR)' => static fn ($d) => null !== $bullet($d, '/^Troškovi > Najmoprimac ne plaća agencijsku proviziju$/u') ? 0 : euros($bullet($d, '/^Troškovi > Iznos provizije koju plaća najmoprimac$/u')),
        'utilities included in the rent' => static fn ($d) => $bullet($d, '/^Troškovi > Režije uključene u cijenu najma$/u'),
        'furnished' => static fn ($d) => $d['kv']['Namještenost i stanje'] ?? null,
        'pets allowed' => static fn ($d) => $d['kv']['Kućni ljubimci dozvoljeni'] ?? $bullet($d, '/ljubim/iu'),
        'rooms' => $rooms,
        'floor' => static fn ($d) => $floor($d)[0] ?? null,
        'total floors' => static fn ($d) => isset($d['kv']['Ukupni broj katova']) ? (int) $d['kv']['Ukupni broj katova'] : null,
        'area (m²)' => static fn ($d) => isset($d['kv']['Stambena površina']) ? LabelParser::parseArea($d['kv']['Stambena površina']) : null,
        'net area (m²)' => static fn ($d) => isset($d['kv']['Netto površina']) ? LabelParser::parseArea($d['kv']['Netto površina']) : null,
        'point' => static fn ($d) => null === $d['point'] ? null : sprintf('%s, radius %s m', $d['approximate'] ? 'approximate' : 'exact', $d['radius']),
        'point decimals' => static fn ($d) => null === $d['point'] ? null : min(array_map(static fn ($c) => strlen(substr(strrchr((string) $c, '.') ?: '.', 1)), $d['point'])),
        'published' => static fn ($d) => siteDate($d['kv']['Oglas objavljen'] ?? null)?->format('Y-m-d H:i'),
        'available from' => static fn ($d) => siteDate($d['kv']['Dostupno od'] ?? null)?->format('Y-m-d'),
        'yearly availability' => static fn ($d) => $d['kv']['Dostupnost kroz godinu'] ?? null,
        'heating' => static fn ($d) => $group($d, 'Grijanje') ?: null,
        'air conditioning' => static fn ($d) => $bullet($d, '/Klima/u'),
        'parking' => static fn ($d) => $group($d, 'Vrsta parkinga') ?: ($d['kv']['Broj parkirnih mjesta'] ?? null),
        'parking spots' => static fn ($d) => $d['kv']['Broj parkirnih mjesta'] ?? null,
        'balcony, loggia, terrace' => static fn ($d) => $d['kv']['Balkon/Lođa/Terasa'] ?? null,
        'elevator' => static fn ($d) => $bullet($d, '/> Lift$/u'),
        'energy class' => static fn ($d) => $d['kv']['Energetski razred'] ?? null,
        'year built' => static fn ($d) => isset($d['kv']['Godina izgradnje']) ? (int) $d['kv']['Godina izgradnje'] : null,
        'year renovated' => static fn ($d) => isset($d['kv']['Godina zadnje renovacije']) ? (int) $d['kv']['Godina zadnje renovacije'] : null,
        'bathrooms with WC' => static fn ($d) => $bullet($d, '/Broj kupaonica s WC-om$/u'),
        'flat type' => static fn ($d) => $d['kv']['Tip stana'] ?? null,
        'levels in the flat' => static fn ($d) => $d['kv']['Broj etaža'] ?? null,
        'orientation' => static fn ($d) => $group($d, 'Orijentacija stana') ?: null,
        'street' => static fn ($d) => isset($d['kv']['Ulica']) ? 'private' : null,
        'views' => static fn ($d) => isset($d['kv']['Oglas prikazan']) ? (int) $d['kv']['Oglas prikazan'] : null,
        'expires in' => static fn ($d) => $d['kv']['Do isteka još'] ?? null,
    ];
    echo "\n## Normalized ($n samples)\n\n| Field | Filled | Values |\n| --- | ---: | --- |\n";
    foreach ($fields as $name => $get) {
        $values = array_values(array_filter(array_map(static fn ($r) => $get($r['detail']), $rows), static fn ($v) => null !== $v));
        $shown = array_count_values(array_map(static fn ($v) => is_bool($v) ? 'yes' : str_replace("\n", ' / ', mb_strimwidth((string) $v, 0, 60, '…')), $values));
        arsort($shown);
        $text = in_array($name, ['published', 'description (characters)', 'views', 'expires in'], true) && $values
            ? (is_numeric($values[0]) ? min($values) . ' to ' . max($values) : 'from ' . min($values) . ' to ' . max($values))
            : implode('; ', array_map(static fn ($v, $c) => $c > 1 ? "$v ($c)" : (string) $v, array_keys($shown), $shown));
        echo "| $name | " . count($values) . " | $text |\n";
        $report['normalized'][$name] = ['filled' => count($values), 'values' => $shown];
    }

    // 2. The detail against what the app stores from the list.
    echo "\n## Detail against the list\n\n| Id | Rooms | Floor | Area | Price | Published | Renewed | Private (userType) | Private (contact) |\n| --- | --- | --- | --- | --- | --- | --- | --- | --- |\n";
    $differ = $expiries = [];
    foreach ($rows as $r) {
        $l = $r['list'];
        $d = $r['detail'];
        if (null === $l) {
            echo "| {$r['sample']['id']} | no list ad |||||\n";
            continue;
        }
        $pairs = [
            'rooms' => [$l->rooms, $rooms($d)],
            'floor' => [$l->floor, $floor($d)[0] ?? null],
            'area' => [$l->areaM2, isset($d['kv']['Stambena površina']) ? LabelParser::parseArea($d['kv']['Stambena površina']) : null],
            'price' => [$l->priceEur, euros($d['kv']['Iznos mjesečnog najma'] ?? null)],
            'published' => [$l->publishedAt?->setTimezone(new DateTimeZone('Europe/Zagreb'))->format('Y-m-d H:i'), siteDate($d['kv']['Oglas objavljen'] ?? null)?->format('Y-m-d H:i')],
            'renewed' => [$l->bumpedAt->setTimezone(new DateTimeZone('Europe/Zagreb'))->format('Y-m-d H:i'), siteDate($d['kv']['Oglas objavljen'] ?? null)?->format('Y-m-d H:i')],
            'private' => [$l->privateSeller, 'c2c' === $d['userType']],
            'private (contact)' => [$l->privateSeller, $d['residential']],
        ];
        $cells = [];
        foreach ($pairs as $field => [$a, $b]) {
            $same = $a === $b || is_numeric($a) && is_numeric($b) && (float) $a === (float) $b;
            $differ[$field][$same ? 'same' : (null === $a ? 'list empty' : (null === $b ? 'detail empty' : 'differ'))][] = $r['sample']['id'];
            $show = static fn ($v) => null === $v ? '-' : (is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v);
            $cells[] = $show($a) . ', ' . $show($b) . ($same ? '' : ' **≠**');
        }
        echo "| {$r['sample']['id']} | " . implode(' | ', $cells) . " |\n";
        $report['against_list'][$r['sample']['id']] = $pairs + ['list expiresAt' => $r['listRaw']['expiresAt'] ?? null, 'detail Do isteka još' => $d['kv']['Do isteka još'] ?? null];
        $expiries[] = sprintf('%s: list expiresAt %s, detail "%s"', $r['sample']['id'], $r['listRaw']['expiresAt'] ?? '-', $d['kv']['Do isteka još'] ?? '-');
    }
    echo "\n| Field | Same | List empty | Detail empty | Differ |\n| --- | ---: | ---: | ---: | ---: |\n";
    foreach ($differ as $field => $c) {
        printf("| %s | %d | %d | %d | %d |\n", $field, count($c['same'] ?? []), count($c['list empty'] ?? []), count($c['detail empty'] ?? []), count($c['differ'] ?? []));
    }
    $report['against_list_counts'] = array_map(static fn ($c) => array_map('count', $c), $differ);
    echo "\nExpiry, list against detail:\n\n- " . implode("\n- ", $expiries) . "\n";

    // The map of every detail lists the listings around it, each with a point.
    // A listing on two maps shows whether an approximate point moves from one response to the next.
    $points = $approximate = [];
    foreach ($rows as $r) {
        foreach (json_decode(file_get_contents($r['sample']['file']), true)['included'] ?? [] as $res) {
            if ('map-classified-list-item' === $res['type']) {
                $points[$res['id']][$r['sample']['id']] = json_encode($res['attributes']['coordinates']);
                $approximate[$res['id']] = $res['attributes']['isApproximateLocationOnMap'];
            }
        }
    }
    $repeated = array_filter($points, static fn ($p) => count($p) > 1);
    $stable = array_filter($repeated, static fn ($p) => 1 === count(array_unique($p)));
    $repeatedApproximate = array_filter($repeated, static fn ($p, $id) => $approximate[$id], ARRAY_FILTER_USE_BOTH);
    printf("\nListings on the maps: %d distinct, %d of them approximate. On two maps or more: %d (%d approximate), %d with the same point on each.\n",
        count($points), count(array_filter($approximate)), count($repeated), count($repeatedApproximate), count($stable));
    $report['map_listings'] = ['distinct' => count($points), 'approximate' => count(array_filter($approximate)), 'on_several_maps' => count($repeated),
        'on_several_maps_approximate' => count($repeatedApproximate), 'same_point_each_time' => count($stable)];

    // The list's own lines, which the app parses today, against the detail's attributes.
    // Each highlight against the detail's attribute of the same fact: "same" when the detail says the same.
    $sameAs = [
        'livingArea' => static fn ($h, $d) => LabelParser::parseArea($h) === (isset($d['kv']['Stambena površina']) ? LabelParser::parseArea($d['kv']['Stambena površina']) : null),
        'roomCount' => static fn ($h, $d) => LabelParser::parseRooms($h) === $rooms($d),
        'furnishing' => static fn ($h, $d) => $h === ($d['kv']['Namještenost i stanje'] ?? null),
        'elevator' => static fn ($h, $d) => array_key_exists('Podaci o objektu > Lift', $d['bullets']),
        'newBuilding' => static fn ($h, $d) => array_key_exists('Podaci o objektu > Novogradnja', $d['bullets']),
        'yearOfConstruction' => static fn ($h, $d) => (int) preg_replace('/\D/', '', $h) === (int) ($d['kv']['Godina izgradnje'] ?? 0),
    ];
    $highlights = $abstracts = [];
    foreach ($rows as $r) {
        foreach ($r['listRaw']['highlights'] ?? [] as $h) {
            $same = isset($sameAs[$h['id']]) ? ($sameAs[$h['id']]($h['label'], $r['detail']) ? 'same' : 'differ') : 'not compared';
            $highlights[$h['id']][$same] = ($highlights[$h['id']][$same] ?? 0) + 1;
        }
        $floorLines = array_values(array_filter(array_map(static fn ($a) => LabelParser::parseFloor($a['value']), $r['listRaw']['abstract'] ?? [])));
        $same = ($floorLines[0] ?? null) === $floor($r['detail']) ? 'same' : 'differ';
        $highlights['abstract floor line'][$same] = ($highlights['abstract floor line'][$same] ?? 0) + 1;
        foreach ($r['listRaw']['abstract'] ?? [] as $a) {
            $abstracts[shape($a['value'])] = ($abstracts[shape($a['value'])] ?? 0) + 1;
        }
    }
    echo "\n## List lines of the same ads\n\nhighlights: " . json_encode($highlights, JSON_UNESCAPED_UNICODE) . "\n\nabstract: " . json_encode($abstracts, JSON_UNESCAPED_UNICODE) . "\n";
    $report['list_highlights'] = $highlights;
    $report['list_abstract_shapes'] = $abstracts;

    // 4 and 6. State and cost.
    echo "\n## State and size\n\n| Id | HTTP | State | Body bytes | Gzip bytes | Included | Nearby map items, bytes | Photos |\n| --- | --- | --- | ---: | ---: | ---: | --- | ---: |\n";
    foreach ($rows as $r) {
        $d = $r['detail'];
        printf("| %s | %d | %s | %d | %d | %d | %d, %d | %d |\n", $r['sample']['id'], $r['status'], $d['state'] ?? '-', $r['bytes'], $r['gzip'], array_sum($d['types']),
            $d['types']['map-classified-list-item'] ?? 0, $d['bytes']['map-classified-list-item'] ?? 0, $d['photos']);
        $report['size'][$r['sample']['id']] = ['status' => $r['status'], 'state' => $d['state'], 'bytes' => $r['bytes'], 'gzip' => $r['gzip'], 'types' => $d['types'], 'type_bytes' => $d['bytes']];
    }
    file_put_contents(DETAILS . '/inventory.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
}

/** Every saved detail through parseDetail(): the class of each answer and the fill of each column, against the docs. */
function parse(): void
{
    $adapter = adapter();
    // The number of samples that fill each, from docs/sources/njuskalo.md ("Fields"), and 0 where the design says so.
    $expected = ['description' => 18, 'photos' => 18, 'rooms' => 18, 'point' => 18, 'point approximate' => 13, 'floor' => 0, 'published_at' => 0, 'gone' => 1,
        'Tip stana' => 18, 'Broj etaža' => 18, 'Ukupni broj katova' => 10, 'Netto površina' => 5, 'Namještenost i stanje' => 12,
        'Kućni ljubimci dozvoljeni' => 1, 'Dostupno od' => 7, 'Dostupnost kroz godinu' => 9, 'Energetski razred' => 6, 'Godina izgradnje' => 9,
        'Godina zadnje renovacije' => 8, 'Balkon/Lođa/Terasa' => 7, 'Broj parkirnih mjesta' => 4, 'Grijanje' => 12, 'Klima uređaj' => 9,
        'Dodatni izvor grijanja' => 3, 'Broj kupaonica s WC-om' => 14, 'Broj WC-a' => 7, 'Broj kupaonica bez WC-a' => 2, 'Iznos pologa' => 8,
        'Prosječni iznos režija' => 6, 'Režije uključene u cijenu najma' => 2, 'Iznos provizije koju plaća najmoprimac' => 1, 'Vrsta parkinga' => 9,
        'Orijentacija stana' => 10, 'Ostali objekti i površine' => 7, 'Dozvole i potvrde' => 6, 'Funkcionalnosti i karakteristike stana' => 6,
        'Ulica' => 0, 'Lokacija' => 0, 'Broj soba' => 0, 'Kat' => 0, 'Stambena površina' => 0, 'Iznos mjesečnog najma' => 0, 'Šifra oglasa' => 0,
        'Šifra objekta' => 0, 'Oglas objavljen' => 0, 'Do isteka još' => 0, 'Oglas prikazan' => 0, 'Oglas spremljen' => 0];
    $classes = $filled = [];
    $photos = [];
    foreach (samples() as $s) {
        $meta = json_decode((string) @file_get_contents($s['file'] . '.meta'), true);
        $raw = new RawResponse('https://iapi.njuskalo.hr/', $meta['status'] ?? 200, ['content-type' => ['application/vnd.api+json']], file_get_contents($s['file']));
        try {
            $d = $adapter->parseDetail($raw, $s['id']);
        } catch (App\Scraper\Exception\SourceBlockedException) {
            $classes['blocked'][] = $s['id'];
            continue;
        } catch (UnexpectedValueException) {
            $classes['unknown'][] = $s['id'];
            continue;
        } catch (Throwable $e) {
            $classes['threw ' . $e::class . ': ' . $e->getMessage()][] = $s['id'];
            continue;
        }
        $classes[$d->gone ? 'gone' : 'detail'][] = $s['id'];
        $photos[] = count($d->photos);
        $has = ['description' => null !== $d->description, 'photos' => [] !== $d->photos, 'rooms' => null !== $d->rooms, 'point' => null !== $d->lat,
            'point approximate' => App\Entity\LocationPrecision::Approximate === $d->precision, 'floor' => null !== $d->floor,
            'published_at' => null !== $d->publishedAt, 'gone' => $d->gone];
        foreach ($d->attributes as $a) {
            $has[$a['label']] = true;
        }
        foreach (array_keys(array_filter($has)) as $key) {
            $filled[$key] = ($filled[$key] ?? 0) + 1;
        }
    }
    echo "## Classes\n\n";
    foreach ($classes as $class => $ids) {
        printf("- %s: %d (%s)\n", $class, count($ids), implode(', ', $ids));
    }
    printf("\nPhotos per sample: %d to %d.\n\n| Column or attribute | Docs | Parsed | |\n| --- | ---: | ---: | --- |\n", min($photos), max($photos));
    $mismatches = 0;
    foreach ($expected + $filled as $key => $_) {
        $docs = $expected[$key] ?? null;
        $got = $filled[$key] ?? 0;
        $mismatches += (int) (null !== $docs && $docs !== $got);
        printf("| %s | %s | %d | %s |\n", $key, $docs ?? '-', $got, null === $docs ? 'not in the docs' : ($docs === $got ? 'same' : '**differs**'));
    }
    printf("\n%d of %d counts differ from the docs.\n", $mismatches, count($expected));
}

match ($argv[1] ?? 'inventory') {
    'parse' => parse(),
    'fetch' => fetch(array_slice($argv, 2)),
    'list' => listAds($argv[2], array_slice($argv, 3)),
    'inventory' => inventory(),
};
