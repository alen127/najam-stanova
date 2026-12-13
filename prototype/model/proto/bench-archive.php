<?php

declare(strict_types=1);

// Response bodies as files or as BLOBs in SQLite. Run: php bench-archive.php [rounds=5]
//
// Decision written before the first run: files, unless BLOBs cost nothing in operation. A difference under
// 50 ms per response does not count: the app stores about 100 responses a day. What counts is the size of the
// database file and what thinning does to it.
//
// The load is 90 days of one city: every hour one Oglasnik page, two Index pages and one Njuškalo page,
// with the gzip sizes of the saved responses. This folder is on tmpfs, so the times are CPU and system calls,
// not disk. The app's volume is on ZFS and was not measured.

const OUT = '/home/alen/najam-stanova/prototype/out/';
const DIR = __DIR__.'/var/bench';
const DAYS = 90;

$rounds = (int) ($argv[1] ?? 5);
$pages = [];
foreach (['oglasnik-zagreb.html', 'raw/s2.data', 'raw/s3.data', 'njuskalo-app/02-browse.body'] as $file) {
    $pages[] = gzencode((string) file_get_contents(OUT.$file), 6);
}
printf("gzip -6 sizes of the four pages of one run: %s bytes, %d KB a run\n", implode(', ', array_map(strlen(...), $pages)), array_sum(array_map(strlen(...), $pages)) / 1024);

/** @return Generator<int, string> every body is unique, so nothing is stored once by accident */
function bodies(array $pages): Generator
{
    for ($run = 0; $run < DAYS * 24; ++$run) {
        foreach ($pages as $i => $page) {
            yield $run * 4 + $i => pack('J', $run * 4 + $i).$page;
        }
    }
}

function wipe(): void
{
    exec('rm -rf '.escapeshellarg(DIR).' && mkdir -p '.escapeshellarg(DIR));
}

function median(array $values): float
{
    sort($values);

    return $values[intdiv(count($values), 2)];
}

function files(array $pages): array
{
    $t = hrtime(true);
    $names = [];
    foreach (bodies($pages) as $id => $body) {
        $sha = hash('sha256', $body);
        $dir = DIR.'/files/'.intdiv($id, 96); // one directory a day
        is_dir($dir) || mkdir($dir, recursive: true);
        file_put_contents("$dir/$sha.tmp", $body);
        rename("$dir/$sha.tmp", "$dir/$sha.gz");
        $names[$id] = "$dir/$sha.gz";
    }
    $write = (hrtime(true) - $t) / 1e6;

    mt_srand(1);
    $t = hrtime(true);
    $read = 0;
    for ($i = 0; $i < 1000; ++$i) {
        $read += strlen((string) file_get_contents($names[mt_rand(0, count($names) - 1)]));
    }
    $readMs = (hrtime(true) - $t) / 1e6;

    $before = (int) exec('du -sk '.escapeshellarg(DIR.'/files'));
    $t = hrtime(true);
    for ($day = 0; $day < 30; ++$day) {
        array_map(unlink(...), glob(DIR."/files/$day/*.gz") ?: []);
        rmdir(DIR."/files/$day");
    }
    $thin = (hrtime(true) - $t) / 1e6;

    return ['n' => count($names), 'write' => $write, 'read' => $readMs, 'readBytes' => $read, 'mbBefore' => $before / 1024, 'thin' => $thin, 'mbAfter' => (int) exec('du -sk '.escapeshellarg(DIR.'/files')) / 1024, 'reclaim' => 0.0, 'mbReclaimed' => (int) exec('du -sk '.escapeshellarg(DIR.'/files')) / 1024];
}

function blobsIncremental(array $pages): array
{
    return blobs($pages, true);
}

function blobs(array $pages, bool $incremental = false): array
{
    $db = new PDO('sqlite:'.DIR.'/blobs.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $incremental && $db->exec('PRAGMA auto_vacuum = INCREMENTAL'); // SQLite's way to give pages back without a full VACUUM
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA synchronous = NORMAL');
    $db->exec('CREATE TABLE response_body (id INTEGER PRIMARY KEY, sha256 TEXT NOT NULL, body BLOB NOT NULL)');
    $size = static function () use ($db): float {
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        clearstatcache();

        return filesize(DIR.'/blobs.db') / 1048576;
    };

    $t = hrtime(true);
    $insert = $db->prepare('INSERT INTO response_body (id, sha256, body) VALUES (?, ?, ?)');
    $n = 0;
    foreach (bodies($pages) as $id => $body) {
        $db->beginTransaction(); // one response, one transaction, as the app would do it
        $insert->bindValue(1, $id, PDO::PARAM_INT);
        $insert->bindValue(2, hash('sha256', $body));
        $insert->bindValue(3, $body, PDO::PARAM_LOB);
        $insert->execute();
        $db->commit();
        ++$n;
    }
    $write = (hrtime(true) - $t) / 1e6;

    mt_srand(1);
    $t = hrtime(true);
    $select = $db->prepare('SELECT body FROM response_body WHERE id = ?');
    $read = 0;
    for ($i = 0; $i < 1000; ++$i) {
        $select->execute([mt_rand(0, $n - 1)]);
        $read += strlen((string) $select->fetchColumn());
        $select->closeCursor();
    }
    $readMs = (hrtime(true) - $t) / 1e6;
    unset($select, $insert);

    $before = $size();
    $t = hrtime(true);
    $db->exec('DELETE FROM response_body WHERE id < '.(30 * 96));
    $thin = (hrtime(true) - $t) / 1e6;
    $after = $size();
    $t = hrtime(true);
    $db->exec($incremental ? 'PRAGMA incremental_vacuum' : 'VACUUM');
    $reclaim = (hrtime(true) - $t) / 1e6;

    return ['n' => $n, 'write' => $write, 'read' => $readMs, 'readBytes' => $read, 'mbBefore' => $before, 'thin' => $thin, 'mbAfter' => $after, 'reclaim' => $reclaim, 'mbReclaimed' => $size()];
}

$results = ['files' => [], 'blobs' => [], 'blobsIncremental' => []];
for ($round = 0; $round < $rounds; ++$round) {
    foreach (0 === $round % 2 ? ['files', 'blobs', 'blobsIncremental'] : ['blobsIncremental', 'blobs', 'files'] as $side) { // alternate the order
        wipe();
        $results[$side][] = $side($pages);
    }
}
wipe();

printf("load average %s, %d rounds, %d bodies a round\n\n", implode(' ', array_map(static fn (float $l): string => number_format($l, 2), sys_getloadavg() ?: [])), $rounds, $results['files'][0]['n']);
printf("%-17s %22s %22s %12s %24s %10s %30s %10s\n", '', 'write, ms per body', 'read, ms per body', 'MB stored', 'delete 30 days, ms', 'MB after', 'reclaim, ms', 'MB after');
foreach ($results as $side => $runs) {
    $col = static fn (string $key, float $per = 1.0): string => sprintf('%.3f (%.3f-%.3f)', median(array_column($runs, $key)) / $per, min(array_column($runs, $key)) / $per, max(array_column($runs, $key)) / $per);
    printf("%-17s %22s %22s %12.0f %24s %10.0f %30s %10.0f\n", $side, $col('write', $runs[0]['n']), $col('read', 1000), $runs[0]['mbBefore'], $col('thin'), $runs[0]['mbAfter'], $col('reclaim'), $runs[0]['mbReclaimed']);
    if (1 !== count(array_unique(array_column($runs, 'readBytes'))) || $runs[0]['readBytes'] !== $results['files'][0]['readBytes']) {
        echo "  the two sides did not read the same bytes\n";
    }
}
printf("\nbytes read back in 1,000 reads, the same on both sides: %d\n", $results['files'][0]['readBytes']);
