<?php
/**
 * Where each search's rows are kept (Repository\RowStores: its SQLite file rows/<search>/rows.db, else one JSON file a row),
 * and the moves between the two ahead of time, for the operator (design 2026-12-10-large-searches, 5.2):
 *
 *   php bin/rows-db.php status                 one line a search: id, store (db|files), rows, rev, leftover files, and
 *                                              "pinned to files" or "conversion failed: <when> <why>" when so
 *   php bin/rows-db.php convert <search>       its rows into its database (RowStoreConversion::toDb), its files kept in
 *                                              .files/; a pin or a noted failed conversion is removed first
 *   php bin/rows-db.php convert --all          every search not pinned to its files, in turn: the big ones at a quiet
 *                                              moment rather than on a write
 *   php bin/rows-db.php back <search>          its rows back on its files, pinned there (.store) whatever the switch says
 *   php bin/rows-db.php back --all             every search in its database back on its files (before linking an older
 *                                              release: deploy/production/README.md, "Rows store")
 *
 * The storage is --storage=DIR, else SCOURJET_STORAGE, else storage/scourjet. Each move is checked before it takes effect and
 * keeps what it replaces (nothing is deleted); convert and back print rows, rev and ms a search. Leftover files are those a
 * stopped conversion left beside a database: reads pass them over, the next write or convert moves them aside.
 *
 * convert refuses (exit 1, naming them) while a pass worker of another release runs over this storage
 * (OtherReleaseWorkers): that code would write a converted search's rows as files beside its database.
 *
 * status changes no row, but it opens a database as the app does (SQLite may make its -wal and -shm, and fold a -wal into
 * it: RowsCopy says when), and convert and back write into the search's folder. So every command runs as the user who owns
 * the storage's rows/ (the storage folder, while there is no rows/): a file made by another user could not be written by
 * the app. A search that could not move is left as it was and named; --all goes on with the others and lists those that
 * could not move at the end. Exit 1 when any could not, 2 on a usage error.
 */

use App\Lib\Harvester\Repository\{OtherReleaseWorkers, RowStoreConversion, RowStoreConversionFailed, RowStores};
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/rows-db.php');   // SCOURJET_ENV_FILE, when set

$usage = "usage: php bin/rows-db.php status|convert <search>|convert --all|back <search>|back --all [--storage=DIR]\n";
$storage = null;
$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--storage=')) { $storage = substr($a, strlen('--storage=')); } else { $args[] = $a; }
}
$storage = rtrim((string) ($storage ?? (getenv('SCOURJET_STORAGE') ?: $root . '/storage/scourjet')), '/');
$command = $args[0] ?? '';
$valid = match ($command) {
    'status' => count($args) === 1,
    'convert', 'back' => count($args) === 2,
    default => false,
};
if (!$valid) { fwrite(STDERR, $usage); exit(2); }
if (!is_dir($storage)) { fwrite(STDERR, "No storage at $storage\n" . $usage); exit(2); }

$rowsDir = $storage . '/rows';
$all = $command === 'status' || $args[1] === '--all';
$searches = [];
foreach (is_dir($rowsDir) ? (scandir($rowsDir) ?: []) : [] as $name) {
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) === 1 && is_dir($rowsDir . '/' . $name)) { $searches[] = $name; }
}
if (!$all) {
    $id = $args[1];
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || (!in_array($id, $searches, true) && !is_file($storage . '/datasets/' . $id . '.json'))) {
        fwrite(STDERR, "No search $id in $storage\n" . $usage);
        exit(2);
    }
    $searches = [$id];
}

$owned = is_dir($rowsDir) ? $rowsDir : $storage;
if (function_exists('posix_geteuid') && fileowner($owned) !== posix_geteuid()) {
    fwrite(STDERR, "Run it as the user who owns $owned (uid " . fileowner($owned) . "): the app could not write what another user makes\n");
    exit(1);
}
if ($searches === []) { exit(0); }   // nothing made where there are no rows

if ($command === 'status') {
    $stores = new RowStores($rowsDir, false);   // reads only: never converts
    $conversion = new RowStoreConversion($rowsDir);
    $failed = false;
    foreach ($searches as $id) {
        try {
            $note = $conversion->failure($id);
            fwrite(STDOUT, sprintf("%s  %-5s  %d rows  rev %d  %d leftover files%s%s\n", $id, $stores->storeOf($id), count($stores->forDataset($id)),
                $stores->currentRev($id), $conversion->leftoverFiles($id), $conversion->pinned($id) ? '  pinned to files' : '',
                $note !== null ? '  conversion failed: ' . $note : ''));
        } catch (\Throwable $e) {
            fwrite(STDERR, "$id: could not be read: " . $e->getMessage() . "\n");
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
}

if (!SqliteRowRepository::available()) { fwrite(STDERR, "SQLite (pdo_sqlite) is not loaded: no search can move\n"); exit(1); }
if ($command === 'convert') {
    $others = OtherReleaseWorkers::find($root, $storage);
    if ($others !== []) {
        fwrite(STDERR, "Not converting: these pass workers run another release's code over this storage, which would write a converted"
            . " search's rows as files beside its database. Run it again once they have ended:\n");
        foreach ($others as $w) { fwrite(STDERR, sprintf("  process %d  release %s  %s\n", $w['pid'], $w['release'], $w['command'])); }
        exit(1);
    }
}
$conversion = new RowStoreConversion($rowsDir);
$db = new SqliteRowRepository($rowsDir);
$failures = [];
foreach ($searches as $id) {
    if ($all && $command === 'convert' && $conversion->pinned($id)) {
        fwrite(STDOUT, "$id  pinned to files: left there (convert $id moves it)\n");
        continue;
    }
    if ($all && $command === 'back' && !$db->has($id)) { continue; }   // on its files: left as it is, not pinned
    try {
        if ($command === 'convert') { $conversion->clearFailed($id); }
        $r = $command === 'convert' ? $conversion->toDb($id) : $conversion->toFiles($id);
    } catch (\Throwable $e) {
        if ($command === 'convert' && $e instanceof RowStoreConversionFailed) {
            try { $conversion->markFailed($id, $e->getMessage()); } catch (\Throwable) {}   // the switch's writes do not try it again
        }
        fwrite(STDERR, "$id: " . $e->getMessage() . "\n");
        $failures[] = $id;
        continue;
    }
    fwrite(STDOUT, sprintf("%s  %-5s  %d rows  rev %d  %d ms\n", $id, $command === 'convert' ? 'db' : 'files', $r['rows'], $r['rev'], $r['ms']));
}
if ($failures !== []) {
    fwrite(STDERR, count($failures) . ' search(es) could not move, left as they were: ' . implode(' ', $failures) . "\n");
    exit(1);
}
exit(0);
