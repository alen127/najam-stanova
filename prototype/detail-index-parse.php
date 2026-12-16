<?php
// Runs IndexAdapter::parseDetail() over every saved Index detail response, the samples of detail-index.php and
// details/index/gone/. Prints the outcome of each status, the fill rate of each DetailData column and attribute
// against inventory.out, and the time of one parse. Reads out/ only, no network.
// Usage: php prototype/detail-index-parse.php
use App\Kernel;
use App\Scraper\Index\IndexAdapter;
use App\Scraper\Index\TurboStream;
use App\Scraper\RawResponse;
use App\Scraper\Exception\SourceBlockedException;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__.'/../vendor/autoload.php';
const OUT = __DIR__.'/out';

new Dotenv()->bootEnv(__DIR__.'/../.env', 'test');
$kernel = new Kernel('test', false);
$kernel->boot();
/** @var IndexAdapter $adapter */
$adapter = $kernel->getContainer()->get('test.service_container')->get(IndexAdapter::class);

$files = [...glob(OUT.'/cities/*/index-detail.data'), ...glob(OUT.'/raw/d[0-9].data'), ...glob(OUT.'/details/index/*.data'), ...glob(OUT.'/details/index/gone/*.data')];
$outcomes = $details = $ms = [];
foreach ($files as $file) {
    $body = (string) file_get_contents($file);
    $status = 0;
    $headers = [];
    foreach (explode("\n", (string) @file_get_contents("$file.headers")) as $line) {
        if (preg_match('/^HTTP\S* (\d{3})/', $line, $m)) {
            $status = (int) $m[1];
        } elseif (preg_match('/^([a-z0-9-]+): (.*)$/i', trim($line), $m)) {
            $headers[strtolower($m[1])][] = $m[2];
        }
    }
    $code = is_numeric(basename($file, '.data')) ? basename($file, '.data') : (string) (TurboStream::decode($body)['routes/ad-detail']['data']['ad']['code'] ?? '');
    $start = hrtime(true);
    try {
        $detail = $adapter->parseDetail(new RawResponse('https://www.index.hr/oglasi/x/'.$code.'.data', $status, $headers, $body), $code);
        $outcome = null === $detail ? 'redirect' : ($detail->gone ? 'gone' : 'detail');
        // inventory.out counts the samples of detail-index.php, without gone/.
        if (null !== $detail && !$detail->gone && !str_contains($file, '/gone/')) {
            $details[$code] = $detail;
        }
    } catch (SourceBlockedException $e) {
        $outcome = 'blocked';
    } catch (Throwable $e) {
        $outcome = 'threw '.$e::class.': '.$e->getMessage();
    }
    $ms[] = (hrtime(true) - $start) / 1e6;
    $outcomes["HTTP $status → $outcome"][] = basename(dirname($file)).'/'.basename($file);
}

echo '# Outcomes ('.count($files)." responses)\n\n";
foreach ($outcomes as $outcome => $which) {
    printf("%-30s %2d%s\n", $outcome, count($which), count($which) < 4 ? '  '.implode(', ', $which) : '');
}
sort($ms);
printf("\nOne parse: median %.1f ms, max %.1f ms (%d parses, the kernel already booted)\n", $ms[intdiv(count($ms), 2)], end($ms), count($ms));

$n = count($details);
echo "\n# Columns ($n listings with a detail, the newest response of a code, gone/ left out as in inventory.out)\n\n";
foreach ([
    'description' => static fn ($d) => null !== $d->description,
    'photos' => static fn ($d) => [] !== $d->photos,
    'floor' => static fn ($d) => null !== $d->floor,
    'published_at' => static fn ($d) => null !== $d->publishedAt,
    'rooms' => static fn ($d) => null !== $d->rooms,
    'point' => static fn ($d) => null !== $d->lat,
] as $column => $has) {
    printf("%-13s %2d\n", $column, count(array_filter($details, $has)));
}

// The filled counts of inventory.out: "field | group | title | type | unit | filled | values" and the groups.
$filled = $groups = [];
foreach (file(OUT.'/details/index/inventory.out') as $line) {
    if (preg_match('/^(\w+) \| ([^|]+) \| ([^|]*) \| (\w+) \| [^|]* \| (\d+) \|/u', $line, $m)) {
        $filled[$m[3]] = ['field' => $m[1], 'filled' => (int) $m[5], 'flag' => str_starts_with($m[2], 'Više informacija >')];
    } elseif (preg_match('/^  Više informacija > (.+?)\s+(\d+)$/u', $line, $m)) {
        $groups[$m[1]] = (int) $m[2];
    }
}
$labels = [];
foreach ($details as $d) {
    foreach ($d->attributes as $a) {
        $labels[$a['label']] = ($labels[$a['label']] ?? 0) + 1;
    }
}
echo "\n# Attributes: listings with the attribute, and the listings that fill it in inventory.out\n\n";
foreach ($labels as $label => $count) {
    $docs = $filled[$label]['filled'] ?? $groups[$label] ?? null;
    printf("%-40s %2d  inventory %s%s\n", $label, $count, $docs ?? '-', $docs === $count ? '' : '  DIFFERS');
}
echo "\nFields in inventory.out with a value and no attribute of their own (a flag is a value of its group's attribute): ";
echo implode(', ', array_map(static fn (string $t): string => "$t ({$filled[$t]['field']}, {$filled[$t]['filled']})", array_keys(array_filter($filled, static fn (array $f, string $t): bool => $f['filled'] > 0 && !$f['flag'] && !isset($labels[$t]), ARRAY_FILTER_USE_BOTH)))), "\n";
