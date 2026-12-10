<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\AtomicFile;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;

/**
 * Moves a search's rows from its JSON files (a file a row, with .rev, .gen and .tombstones.json) into its SQLite file
 * ({search}/rows.db), and back, under the search's row lock. Each way, everything is read strictly (a row that cannot be
 * read stops it, where the stores' own reads skip it), written beside the live store, read back and checked, and only then
 * does one rename make it take effect. Until that rename a failure leaves the search as it was (RowStoreConversionFailed).
 * After it, the files the move takes away go into {search}/.files/<UTC stamp>/: nothing is deleted.
 *
 * A conversion stopped after its rename leaves files beside the database. The database is the search's rows from that
 * rename on, so the router reads it alone, and the next write (or convert) moves those files aside (moveLeftovers).
 */
final class RowStoreConversion
{
    /** Where the files a move takes away are kept, a folder a move: {search}/.files/<UTC stamp>/. */
    public const ARCHIVE = '.files';

    /** Holds "files" in a search put back on its files: the switch never converts it again (convert does, and unpins it). */
    public const PIN = '.store';

    /**
     * Holds when and why a write's conversion of the search failed (markFailed): the router leaves the search on its files
     * while it is there, in every process, rather than trying again on each write; bin/rows-db.php convert removes it and
     * tries again.
     */
    public const FAILED = '.convert-failed';

    private const LOCK = '.rev.lock';

    private readonly FileRowRepository $files;

    private readonly SqliteRowRepository $db;

    /** @param ?\Closure $afterImport a test seam: run with the new database's path after it is written, before it is checked */
    public function __construct(private readonly string $baseDir, private readonly ?\Closure $afterImport = null)
    {
        $this->files = new FileRowRepository($baseDir);
        $this->db = new SqliteRowRepository($baseDir);
    }

    /**
     * The search's rows into its database: read from the files, written whole to rows.db.new, checked, renamed to rows.db,
     * then the files moved into .files/ (a pin with them). A search already in its database only has the files left beside
     * it moved.
     *
     * @return array{rows: int, rev: int, ms: int}
     * @throws RowStoreConversionFailed with nothing changed
     */
    public function toDb(string $datasetId): array
    {
        $t0 = hrtime(true);
        $dir = $this->dir($datasetId);
        return RowLock::under($dir, function () use ($datasetId, $dir, $t0): array {
            if ($this->db->has($datasetId)) {
                $this->moveLeftovers($datasetId);
                return ['rows' => count($this->db->forDataset($datasetId)), 'rev' => $this->db->currentRev($datasetId), 'ms' => self::ms($t0)];
            }
            $live = $dir . '/' . SqliteRowRepository::FILE;
            $new = $live . '.new';
            $archive = null;
            try {
                $from = $this->readFiles($datasetId, $dir);
                $this->db->import($datasetId, $from['rows'], $from['tombstones'], $from['rev'], $from['gen'], $new);
                if ($this->afterImport !== null) { ($this->afterImport)($new); }
                self::same($from, self::readDb($new), $new);
                if (file_exists($new . '-wal')) { throw new \RuntimeException("{$new} still has a write-ahead log"); }
                // A -wal where no database is would be read as part of the new one (SQLite checks it against itself only).
                if ($this->moveInto($dir, self::journals($live), $archive) !== []) { throw new \RuntimeException("Could not move the journal beside {$live} aside"); }
                if (!@rename($new, $live)) { throw new \RuntimeException("Could not rename {$new} to {$live}"); }
            } catch (\Throwable $e) {
                foreach (['', '-wal', '-shm'] as $s) { if (file_exists($new . $s)) { @unlink($new . $s); } }
                throw self::failed($datasetId, 'into its database', $e);
            }
            $this->moveInto($dir, $this->leftovers($dir), $archive);   // those it cannot move, the next write moves
            return ['rows' => count($from['rows']), 'rev' => $from['rev'], 'ms' => self::ms($t0)];
        });
    }

    /**
     * The search's rows back into its files: read from the database, written as row files, .rev, .gen and .tombstones.json,
     * read back and checked, pinned (.store), then the database moved into .files/ with its -wal and -shm. A search already
     * on its files is pinned.
     *
     * @return array{rows: int, rev: int, ms: int}
     * @throws RowStoreConversionFailed with nothing changed
     */
    public function toFiles(string $datasetId): array
    {
        $t0 = hrtime(true);
        $dir = $this->dir($datasetId);
        return RowLock::under($dir, function () use ($datasetId, $dir, $t0): array {
            if (!$this->db->has($datasetId)) {
                try {
                    AtomicFile::write($dir . '/' . self::PIN, 'files');
                } catch (\Throwable $e) {
                    throw self::failed($datasetId, 'back to its files', $e);
                }
                return ['rows' => count($this->files->forDataset($datasetId)), 'rev' => $this->files->currentRev($datasetId), 'ms' => self::ms($t0)];
            }
            $live = $dir . '/' . SqliteRowRepository::FILE;
            $archive = null;
            $written = [];
            try {
                $from = self::readDb($live);
                // Files a stopped conversion left beside the database are older copies: kept aside, never written over.
                if ($this->moveAside($datasetId, $dir, $this->leftovers($dir), $archive) !== []) { throw new \RuntimeException("Could not move the files left beside {$live} aside"); }
                foreach ($from['rows'] as $r) {
                    if (!self::safeId($r->id)) { throw new \RuntimeException("A row id that names no file: {$r->id}"); }
                    $written[] = $dir . '/' . $r->id . '.json';
                    AtomicFile::writeJson(end($written), $r->toArray());
                }
                if ($from['tombstones'] !== []) {
                    $written[] = $dir . '/.tombstones.json';
                    AtomicFile::writeJson(end($written), $from['tombstones']);
                }
                $written[] = $dir . '/.rev';
                AtomicFile::write(end($written), (string) $from['rev']);
                $written[] = $dir . '/.gen';
                AtomicFile::write(end($written), (string) $from['gen']);
                self::same($from, $this->readFiles($datasetId, $dir), $dir);
                $written[] = $dir . '/' . self::PIN;
                AtomicFile::write(end($written), 'files');
                $this->db->forget($datasetId);
                $archive ??= $this->archive($dir);
                if ($archive === null || !@rename($live, $archive . '/' . SqliteRowRepository::FILE)) { throw new \RuntimeException("Could not move {$live} into " . self::ARCHIVE); }
            } catch (\Throwable $e) {
                foreach ($written as $path) { @unlink($path); }
                throw self::failed($datasetId, 'back to its files', $e);
            }
            // Its -wal can hold rows the file does not yet: it goes with it.
            $this->moveInto($dir, self::journals($live), $archive);
            return ['rows' => count($from['rows']), 'rev' => $from['rev'], 'ms' => self::ms($t0)];
        });
    }

    /**
     * Moves the files a stopped conversion left beside the search's database into .files/: reads ignore them (the database
     * holds the search's rows), the next write or convert calls this. Never throws for one it cannot move: it waits for the
     * next. Returns how many went. Row files among them are logged (moveAside): rows written there after the move (a worker
     * of an older release still writing files) would otherwise go aside unseen.
     */
    public function moveLeftovers(string $datasetId): int
    {
        $dir = $this->dir($datasetId);
        return RowLock::under($dir, function () use ($datasetId, $dir): int {
            if (!$this->db->has($datasetId)) { return 0; }
            $names = $this->leftovers($dir);
            $archive = null;
            return count($names) - count($this->moveAside($datasetId, $dir, $names, $archive));
        });
    }

    /** Whether the search was put back on its files (PIN holds "files"): the switch leaves it there, convert --all too. */
    public function pinned(string $datasetId): bool
    {
        if (!self::safeId($datasetId)) { return false; }
        $raw = @file_get_contents($this->baseDir . '/' . $datasetId . '/' . self::PIN);
        return is_string($raw) && trim($raw) === 'files';
    }

    /** When and why a write's conversion of the search failed (the FAILED file's line), null when none is noted. */
    public function failure(string $datasetId): ?string
    {
        if (!self::safeId($datasetId)) { return null; }
        $raw = @file_get_contents($this->baseDir . '/' . $datasetId . '/' . self::FAILED);
        return is_string($raw) ? trim($raw) : null;
    }

    /** Notes that a write's conversion of the search failed, with $why (no row content: the conversion's own message). */
    public function markFailed(string $datasetId, string $why): void
    {
        AtomicFile::write($this->dir($datasetId) . '/' . self::FAILED, gmdate('Y-m-d\TH:i:s\Z', Clock::now()) . ' ' . str_replace("\n", ' ', $why) . "\n");
    }

    /** The note of a failed conversion removed: the next write may convert the search again. @return bool whether there was one */
    public function clearFailed(string $datasetId): bool
    {
        $path = $this->dir($datasetId) . '/' . self::FAILED;
        return file_exists($path) && @unlink($path);
    }

    /** How many files a stopped conversion left beside the search's database (moveLeftovers moves them): 0 on its files. */
    public function leftoverFiles(string $datasetId): int
    {
        return $this->db->has($datasetId) ? count($this->leftovers($this->dir($datasetId))) : 0;
    }

    /**
     * Everything the files hold for the search, read strictly: a row file or tombstones file that cannot be read throws,
     * naming it. The rev is .rev's, else the rows' highest (rows from before the counter), as FileRowRepository reads it.
     *
     * @return array{rows: list<DatasetRow>, tombstones: array<string, array{merged_into: string, rev: int, cycle: int}>, rev: int, gen: int}
     */
    private function readFiles(string $datasetId, string $dir): array
    {
        $rows = [];
        foreach (glob($dir . '/*.json') ?: [] as $f) { $rows[] = DatasetRow::fromArray(AtomicFile::readJson($f)); }
        if (file_exists($dir . '/.tombstones.json')) { AtomicFile::readJson($dir . '/.tombstones.json'); }   // FileRowRepository reads an unreadable one as none
        $highest = 0;
        foreach ($rows as $r) { $highest = max($highest, $r->rev); }
        return ['rows' => $rows, 'tombstones' => $this->files->tombstones($datasetId), 'rev' => self::counter($dir . '/.rev') ?? $highest, 'gen' => self::counter($dir . '/.gen') ?? 0];
    }

    /**
     * Everything a database file holds, read strictly, on a connection of its own closed before it returns (the last one
     * on a new file: SQLite folds its -wal in and removes it).
     *
     * @return array{rows: list<DatasetRow>, tombstones: array<string, array{merged_into: string, rev: int, cycle: int}>, rev: int, gen: int}
     */
    private static function readDb(string $path): array
    {
        $pdo = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READWRITE]);
        $pdo->exec('PRAGMA busy_timeout=5000');
        $rows = [];
        foreach ($pdo->query('SELECT id, data FROM rows ORDER BY id') as $rec) {
            $a = json_decode((string) $rec['data'], true);
            if (!is_array($a)) { throw new CorruptRecordException("Unreadable row {$rec['id']} in {$path}"); }
            $rows[] = DatasetRow::fromArray($a);
        }
        $tombstones = [];
        foreach ($pdo->query('SELECT id, merged_into, rev, cycle FROM tombstones') as $t) {
            $tombstones[(string) $t['id']] = ['merged_into' => (string) $t['merged_into'], 'rev' => (int) $t['rev'], 'cycle' => (int) $t['cycle']];
        }
        $meta = $pdo->query("SELECT k, v FROM meta WHERE k IN ('rev', 'gen')")->fetchAll(\PDO::FETCH_KEY_PAIR);
        return ['rows' => $rows, 'tombstones' => $tombstones, 'rev' => (int) ($meta['rev'] ?? 0), 'gen' => (int) ($meta['gen'] ?? 0)];
    }

    /**
     * The check before a move takes effect: $got, what was written read back, holds exactly $want's rows (each as an array,
     * so their highest rev too), tombstones and counters. Throws naming the first difference, never a row's content.
     */
    private static function same(array $want, array $got, string $where): void
    {
        if (count($got['rows']) !== count($want['rows'])) {
            throw new RowStoreConversionFailed("{$where} holds " . count($got['rows']) . ' rows, not ' . count($want['rows']));
        }
        $byId = [];
        foreach ($got['rows'] as $r) { $byId[$r->id] = $r->toArray(); }
        foreach ($want['rows'] as $r) {
            if (($byId[$r->id] ?? null) !== $r->toArray()) { throw new RowStoreConversionFailed("Row {$r->id} reads back otherwise from {$where}"); }
        }
        $a = $want['tombstones'];
        $b = $got['tombstones'];
        ksort($a);
        ksort($b);
        if ($a !== $b) { throw new RowStoreConversionFailed("{$where} holds other tombstones"); }
        if ($got['rev'] !== $want['rev'] || $got['gen'] !== $want['gen']) {
            throw new RowStoreConversionFailed("{$where} counts rev {$got['rev']} and {$got['gen']} changes, not {$want['rev']} and {$want['gen']}");
        }
    }

    /** @return list<string> the row files and dotfiles in the search's folder (the files store's), never its lock or .files/ */
    private function leftovers(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === self::LOCK || $name === self::ARCHIVE) { continue; }
            if (str_starts_with($name, '.') || str_ends_with($name, '.json')) { $out[] = $name; }
        }
        return $out;
    }

    /** @return list<string> the database's -wal and -shm beside $live, by name */
    private static function journals(string $live): array
    {
        $out = [];
        foreach (['-wal', '-shm'] as $s) { if (file_exists($live . $s)) { $out[] = basename($live) . $s; } }
        return $out;
    }

    /**
     * Files left beside the search's database moved into .files/ (moveInto), and when row files are among those moved, a
     * line in the error log naming the search, how many and where they went. @param list<string> $names @return list<string>
     */
    private function moveAside(string $datasetId, string $dir, array $names, ?string &$archive): array
    {
        $left = $this->moveInto($dir, $names, $archive);
        $rows = count(array_filter(array_diff($names, $left), static fn(string $n): bool => !str_starts_with($n, '.') && str_ends_with($n, '.json')));
        if ($rows > 0) {
            error_log("SJ rows of search {$datasetId}: {$rows} row file(s) found beside its database, moved into {$archive}");
        }
        return $left;
    }

    /**
     * Each of $names moved from the search's folder into $archive, a new folder in .files/ made for the first: the names it
     * could not move (one gone meanwhile is not among them).
     *
     * @param list<string> $names
     * @return list<string>
     */
    private function moveInto(string $dir, array $names, ?string &$archive): array
    {
        $left = [];
        foreach ($names as $name) {
            $archive ??= $this->archive($dir);
            if ($archive !== null && @rename($dir . '/' . $name, $archive . '/' . $name)) { continue; }
            clearstatcache(true, $dir . '/' . $name);
            if (file_exists($dir . '/' . $name)) { $left[] = $name; }
        }
        return $left;
    }

    /** A new folder .files/<UTC stamp>/ (a suffix when one of that second exists), null when none can be made. */
    private function archive(string $dir): ?string
    {
        $base = $dir . '/' . self::ARCHIVE;
        if (!is_dir($base) && !@mkdir($base, 0777) && !is_dir($base)) { return null; }
        $stamp = gmdate('Ymd\THis\Z', Clock::now());
        for ($i = 0; $i < 100; $i++) {
            $path = $base . '/' . $stamp . ($i === 0 ? '' : '-' . $i);
            if (@mkdir($path, 0777)) { return $path; }
        }
        return null;
    }

    /** A counter file's number, null when it is missing or holds none. */
    private static function counter(string $path): ?int
    {
        $raw = @file_get_contents($path);
        return is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : null;
    }

    private function dir(string $datasetId): string
    {
        if (!self::safeId($datasetId)) { throw new RowStoreConversionFailed("Not a search id: {$datasetId}"); }
        return $this->baseDir . '/' . $datasetId;
    }

    private static function failed(string $datasetId, string $way, \Throwable $e): RowStoreConversionFailed
    {
        return new RowStoreConversionFailed("The rows of search {$datasetId} were not moved {$way}: " . $e->getMessage(), 0, $e);
    }

    private static function ms(int $t0): int
    {
        return intdiv(hrtime(true) - $t0, 1_000_000);
    }

    private static function safeId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1;
    }
}
