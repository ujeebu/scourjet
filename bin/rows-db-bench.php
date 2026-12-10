<?php
/**
 * The speed check of the rows' SQLite store (design 2026-12-10-large-searches, goal 5: no slowdown at today's sizes). Not in
 * the suite. It never writes in <storage>: the search's rows folder is copied twice into a work folder of its own, one copy
 * left on its files and one converted (RowStoreConversion::toDb), and each measure runs in a fresh PHP process on a copy,
 * through RowStores as the app reads them:
 *
 *   forDataset cold    every row, the OS's cache of the store's files dropped first (GNU dd iflag=nocache; the folder's own
 *                      entries stay cached: dropping those needs root)
 *   forDataset warm    every row again, a new process, the files cached
 *   ... same process   a second read in that process (the store's own read cache)
 *   currentRev         the first call in a new process (the database's open included)
 *   saveWithNextRev    one new row, the first write in a new process (the lock and the open included), then a second
 *
 * And the convert of the search: ms and peak memory (memory_get_peak_usage) against a read of its files.
 *
 *   php bin/rows-db-bench.php <storage> <search> [--runs=5] [--work=DIR]
 *   php bin/rows-db-bench.php <storage> <search> --synthetic=10000 [--work=DIR]   a search of that many rows made from
 *        <search>'s (their content cycled, new ids): its convert's time and peak memory against a read of its files and
 *        a read of its database
 *
 * Medians of --runs; the work folder (default: a new one in the temp folder) is removed at the end.
 */

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\AtomicFile;
use App\Lib\Harvester\Repository\{RowsCopy, RowStoreConversion, RowStores};
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$opt = [];
$pos = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m) === 1) { $opt[$m[1]] = $m[2]; } else { $pos[] = $a; }
}

// A measure in this process, on the rows folder $pos[0], search $pos[1]: one JSON line.
if (isset($opt['child'])) {
    [$base, $id] = $pos;
    $ms = static fn(int $t0): float => round((hrtime(true) - $t0) / 1e6, 1);
    $stores = new RowStores($base, false);
    $out = [];
    switch ($opt['child']) {
        case 'read':
            $t0 = hrtime(true);
            $out['rows'] = count($stores->forDataset($id));
            $out['ms'] = $ms($t0);
            $out['peak'] = memory_get_peak_usage();
            $t0 = hrtime(true);
            $stores->forDataset($id);
            $out['again'] = $ms($t0);
            break;
        case 'rev':
            $t0 = hrtime(true);
            $out['rev'] = $stores->currentRev($id);
            $out['ms'] = $ms($t0);
            break;
        case 'save':
            foreach (['ms', 'again'] as $k) {
                $row = 'bench' . bin2hex(random_bytes(6));
                $t0 = hrtime(true);
                $stores->saveWithNextRev(new DatasetRow($row, $id, 1, ['name' => 'Bench clinic', 'telephone' => '+212522000000'],
                    ['url' => 'https://bench.example/' . $row], [], 80, 'pending', null, $row));
                $out[$k] = $ms($t0);
            }
            break;
        case 'convert':
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $r = (new RowStoreConversion($base))->toDb($id);
            $out = $r + ['peak' => memory_get_peak_usage(), 'before' => $before];
            break;
        default:
            fwrite(STDERR, 'no such measure: ' . $opt['child'] . "\n");
            exit(2);
    }
    fwrite(STDOUT, json_encode($out) . "\n");
    exit(0);
}

$usage = "usage: php bin/rows-db-bench.php <storage> <search> [--runs=5] [--synthetic=ROWS] [--work=DIR]\n";
if (count($pos) !== 2 || array_diff(array_keys($opt), ['runs', 'synthetic', 'work']) !== []) { fwrite(STDERR, $usage); exit(2); }
[$storage, $id] = $pos;
$src = rtrim($storage, '/') . '/rows/' . $id;
if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || !is_dir($src)) { fwrite(STDERR, "No rows of search $id in $storage\n" . $usage); exit(2); }
if (is_file($src . '/' . SqliteRowRepository::FILE)) { fwrite(STDERR, "Search $id is in its database already: give one on its files\n"); exit(2); }
if (!SqliteRowRepository::available()) { fwrite(STDERR, "SQLite (pdo_sqlite) is not loaded\n"); exit(1); }
$runs = max(1, (int) ($opt['runs'] ?? 5));
$work = rtrim((string) ($opt['work'] ?? sys_get_temp_dir()), '/') . '/sj_rowsdb_bench_' . bin2hex(random_bytes(6));
if (!@mkdir($work, 0700, true)) { fwrite(STDERR, "Could not make $work\n"); exit(1); }

/** One measure in a fresh process (memory unlimited, so a large one is measured, not stopped). */
$child = static function (string $op, string $base, string $search): array {
    $p = proc_open([PHP_BINARY, '-d', 'memory_limit=-1', __FILE__, '--child=' . $op, $base, $search], [1 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    if (proc_close($p) !== 0) { throw new \RuntimeException("$op on $base failed"); }
    return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
};
/** The OS's cache of the files the store reads (the folder's own files, not .files/) dropped: written out first, then let go. */
$drop = static function (string $dir): void {
    exec('sync');
    exec('find ' . escapeshellarg($dir) . ' -maxdepth 1 -type f -print0 | xargs -0 -r -I{} dd if={} iflag=nocache count=0 status=none', $o, $code);
    if ($code !== 0) { throw new \RuntimeException('Could not drop the cache of ' . $dir . ' (GNU dd iflag=nocache)'); }
};
$median = static function (array $xs): float { sort($xs); $n = count($xs); return $n % 2 === 1 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2; };
$mb = static fn(int $bytes): string => number_format($bytes / 1048576, 1) . ' MB';
$size = static function (string $dir, string $glob): int { $n = 0; foreach (glob($dir . '/' . $glob) ?: [] as $f) { $n += (int) filesize($f); } return $n; };

$bench = static function () use ($opt, $id, $src, $runs, $work, $child, $drop, $median, $mb, $size): void {
    if (isset($opt['synthetic'])) {
        // A search of N rows made from this one's: each row's content as it is, cycled, with a new id (and dedup key) and rev.
        $n = max(1, (int) $opt['synthetic']);
        $syn = 'synthetic' . $n;
        $base = $work . '/rows';
        $dir = $base . '/' . $syn;
        mkdir($dir, 0777, true);
        $from = glob($src . '/*.json') ?: [];
        if ($from === []) { throw new \RuntimeException("Search $id has no rows to make one from"); }
        for ($i = 1; $i <= $n; $i++) {
            $a = AtomicFile::readJson($from[($i - 1) % count($from)]);
            $rid = sprintf('syn%013d', $i);
            AtomicFile::writeJson($dir . '/' . $rid . '.json', ['id' => $rid, 'datasetId' => $syn, 'dedupKey' => $rid, 'rev' => $i] + $a);
        }
        AtomicFile::write($dir . '/.rev', (string) $n);
        $files = $size($dir, '*.json');
        $drop($dir);
        $read = $child('read', $base, $syn);
        $conv = $child('convert', $base, $syn);
        $drop($dir);
        $readDb = $child('read', $base, $syn);
        printf("synthetic search of %d rows (from %s's %d): %s of row files, rows.db %s\n", $n, $id, count($from), $mb($files), $mb((int) filesize($dir . '/rows.db')));
        printf("  read of its files:    %d rows, %.0f ms cold, peak %s\n", $read['rows'], $read['ms'], $mb($read['peak']));
        printf("  convert:              %d rows, rev %d, %d ms, peak %s (%.1fx the read of its files)\n", $conv['rows'], $conv['rev'], $conv['ms'], $mb($conv['peak']), $conv['peak'] / $read['peak']);
        printf("  read of its database: %d rows, %.0f ms cold, peak %s\n", $readDb['rows'], $readDb['ms'], $mb($readDb['peak']));
        return;   // not exit: the work folder is removed below
    }

    $bases = ['files' => $work . '/files/rows', 'db' => $work . '/db/rows'];
    foreach ($bases as $b) { RowsCopy::folder($src, $b . '/' . $id); }
    $first = $child('read', $bases['files'], $id);
    $conv = $child('convert', $bases['db'], $id);
    $m = ['cold' => [], 'warm' => [], 'again' => [], 'rev' => [], 'save' => [], 'save again' => []];
    $count = [];
    for ($r = 0; $r < $runs; $r++) {
        foreach ($bases as $store => $b) {
            $drop($b . '/' . $id);
            $cold = $child('read', $b, $id);
            $warm = $child('read', $b, $id);
            $rev = $child('rev', $b, $id);
            $m['cold'][$store][] = $cold['ms'];
            $m['warm'][$store][] = $warm['ms'];
            $m['again'][$store][] = $warm['again'];
            $m['rev'][$store][] = $rev['ms'];
            $count[$store] = [$warm['rows'], $rev['rev']];
        }
    }
    for ($r = 0; $r < $runs; $r++) {
        foreach ($bases as $store => $b) {
            $save = $child('save', $b, $id);
            $m['save'][$store][] = $save['ms'];
            $m['save again'][$store][] = $save['again'];
        }
    }
    printf("search %s: %d rows, rev %d; %s of row files, rows.db %s\n", $id, $count['files'][0], $count['files'][1],
        $mb($size($bases['files'] . '/' . $id, '*.json')), $mb((int) filesize($bases['db'] . '/' . $id . '/rows.db')));
    if ($count['files'] !== $count['db']) { printf("  the stores differ: files %d rows rev %d, db %d rows rev %d\n", ...$count['files'], ...$count['db']); }
    printf("convert: %d rows, rev %d, %d ms, peak %s (a read of its files: peak %s, so %.1fx)\n", $conv['rows'], $conv['rev'], $conv['ms'],
        $mb($conv['peak']), $mb($first['peak']), $conv['peak'] / $first['peak']);
    printf("median of %d, ms:              files        db\n", $runs);
    $label = ['cold' => 'forDataset cold', 'warm' => 'forDataset warm', 'again' => '... same process', 'rev' => 'currentRev',
        'save' => 'saveWithNextRev', 'save again' => '... second save'];
    foreach ($m as $k => $by) {
        printf("  %-22s %10.1f %9.1f   (files %s; db %s)\n", $label[$k], $median($by['files']), $median($by['db']),
            implode(' ', $by['files']), implode(' ', $by['db']));
    }
};
try {
    $bench();
} finally {
    exec('rm -rf ' . escapeshellarg($work));
}
