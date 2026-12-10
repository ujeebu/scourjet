<?php
namespace App\Lib\Harvester\Repository\Sqlite;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\CorruptRecordException;
use App\Lib\Harvester\Repository\RowFilters;
use App\Lib\Harvester\Repository\RowLock;
use App\Lib\Harvester\Repository\RowRepository;

/**
 * A search's rows in one SQLite file, {baseDir}/{search}/rows.db, with the promises FileRowRepository keeps. Every write
 * takes the same row lock as the files ({search}/.rev.lock, so the two stores never write one search at once) and runs in
 * one BEGIN IMMEDIATE transaction: a row and the rev counter move together, so a reader that sees currentRev() = R sees
 * every row with rev <= R. WAL mode, so readers never wait for a writer.
 *
 * Tables: rows (the row as JSON in `data`, the other columns copies for indexes), meta (`rev`, the counter, and `gen`,
 * the count of changes that take no rev: today's .rev and .gen), tombstones, and memo (cachedCount and cachedValue).
 * Reads never make a file: a search without one has no rows.
 */
final class SqliteRowRepository implements RowRepository
{
    public const FILE = 'rows.db';

    /** The row's JSON with text and URLs as written: the file reads plainly and stays small. */
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private const SCHEMA = [
        'CREATE TABLE rows (id TEXT PRIMARY KEY, cycle INTEGER, rev INTEGER, dedup_key TEXT, review_state TEXT, quality INTEGER, data TEXT)',
        'CREATE INDEX rows_cycle_id ON rows (cycle, id)',
        'CREATE INDEX rows_rev ON rows (rev)',
        'CREATE INDEX rows_dedup_key ON rows (dedup_key)',
        'CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT)',
        'CREATE TABLE tombstones (id TEXT PRIMARY KEY, merged_into TEXT, rev INTEGER, cycle INTEGER)',
        'CREATE TABLE memo (what TEXT PRIMARY KEY, stamp TEXT, key TEXT, v TEXT)',
    ];

    private const UPSERT = 'INSERT INTO rows (id, cycle, rev, dedup_key, review_state, quality, data) VALUES (?, ?, ?, ?, ?, ?, ?)'
        . ' ON CONFLICT(id) DO UPDATE SET cycle = excluded.cycle, rev = excluded.rev, dedup_key = excluded.dedup_key,'
        . ' review_state = excluded.review_state, quality = excluded.quality, data = excluded.data';

    /**
     * This process's open databases, by file, with the inode each was opened on: a file replaced underneath (put back on
     * files, then converted again, by another process) is opened again, never read or written through the old one.
     * OPEN_KEPT at most, so a process that walks every search (find, delete, a script) never holds one open per search.
     *
     * @var array<string, array{pdo: \PDO, ino: int}>
     */
    private static array $open = [];

    private const OPEN_KEPT = 4;

    /**
     * The last rows read, by file (READ_KEPT at most), as FileRowRepository keeps them: a page and its live stream read a
     * search's rows many times while nothing changes.
     *
     * @var array<string, array{key: string, rows: list<DatasetRow>}>
     */
    private static array $read = [];

    private const READ_KEPT = 2;

    /** @param ?\Closure $beforeOpen a test seam: run with the file's path between the check that it exists and the open */
    public function __construct(private readonly string $baseDir, private readonly ?\Closure $beforeOpen = null)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    public static function available(): bool
    {
        return extension_loaded('pdo_sqlite');
    }

    /** Whether the search's rows are in a database here. */
    public function has(string $datasetId): bool
    {
        if (!self::safeId($datasetId)) { return false; }
        $path = $this->path($datasetId);
        clearstatcache(true, $path);
        return is_file($path);
    }

    /** Close this process's connection to the search's database and drop its rows read: the file is about to move. */
    public function forget(string $datasetId): void
    {
        if (!self::safeId($datasetId)) { return; }
        $path = $this->path($datasetId);
        unset(self::$open[$path], self::$read[$path]);
    }

    /**
     * A complete new database at $path (not the search's live file: the conversion checks it, then renames it into place),
     * holding $rows as given, $tombstones (as tombstones() returns them) and the counters $rev and $gen. Whatever was at
     * $path is replaced, and so refused when it is the search's live database, however it is spelled. Closed before it
     * returns, which leaves no -wal or -shm beside it, so one rename moves it whole. Takes no lock: the conversion holds the
     * row lock while it calls this.
     *
     * @param list<DatasetRow> $rows
     * @param array<string, array{merged_into: string, rev: int, cycle: int}> $tombstones
     */
    public function import(string $datasetId, array $rows, array $tombstones, int $rev, int $gen, string $path): void
    {
        if (!self::safeId($datasetId)) { throw new \InvalidArgumentException("Not a search id: {$datasetId}"); }
        $live = $this->path($datasetId);
        $folder = realpath(dirname($path));
        if ($path === $live || (basename($path) === self::FILE && $folder !== false && $folder === realpath(dirname($live)))) {
            throw new \InvalidArgumentException("An import never writes over the search's live database: {$path}");
        }
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($path . $suffix) && !unlink($path . $suffix)) { throw new \RuntimeException("Could not replace {$path}{$suffix}"); }
        }
        $pdo = self::connect($path, true);
        self::transaction($pdo, static function (\PDO $pdo) use ($rows, $tombstones, $rev, $gen): void {
            foreach (self::SCHEMA as $sql) { $pdo->exec($sql); }
            self::putAll($pdo, $rows);
            $t = $pdo->prepare('INSERT INTO tombstones (id, merged_into, rev, cycle) VALUES (?, ?, ?, ?)');
            foreach ($tombstones as $id => $tomb) { $t->execute([(string) $id, $tomb['merged_into'], $tomb['rev'], $tomb['cycle']]); }
            self::setMeta($pdo, 'rev', $rev);
            self::setMeta($pdo, 'gen', $gen);
        });
        $pdo = null;   // the last connection: SQLite folds the WAL into the file and removes -wal and -shm
    }

    /** A row saved as it is (no rev), the change counted in the same transaction. */
    public function save(DatasetRow $r): void
    {
        $this->write($r->datasetId, true, static function (\PDO $pdo) use ($r): void {
            self::putAll($pdo, [$r]);
            self::changed($pdo);
        });
    }

    public function saveWithNextRev(DatasetRow $r): DatasetRow
    {
        return $this->write($r->datasetId, true, static fn(\PDO $pdo): DatasetRow => self::putWithNextRev($pdo, $r));
    }

    /** The stored row is read in the write's transaction, so no other writer's change can land between the read and the save. */
    public function modify(string $datasetId, string $rowId, callable $change, bool $nextRev = true): ?DatasetRow
    {
        if (!self::safeId($datasetId) || !self::safeId($rowId)) { return null; }
        return $this->write($datasetId, false, static function (\PDO $pdo) use ($datasetId, $rowId, $change, $nextRev): ?DatasetRow {
            $fresh = self::read($pdo, $rowId);
            if ($fresh === null) { return null; }
            $changed = $change($fresh);
            if ($changed === null) { return $fresh; }
            $changed = $changed->with(['id' => $rowId, 'datasetId' => $datasetId]);
            if ($nextRev) { return self::putWithNextRev($pdo, $changed); }
            self::putAll($pdo, [$changed]);
            self::changed($pdo);
            return $changed;
        });
    }

    public function mergeRows(string $datasetId, string $idA, string $idB, callable $merge): ?array
    {
        if (!self::safeId($datasetId) || !self::safeId($idA) || !self::safeId($idB) || $idA === $idB) { return null; }
        return $this->write($datasetId, false, static function (\PDO $pdo) use ($datasetId, $idA, $idB, $merge): ?array {
            $a = self::read($pdo, $idA);
            $b = self::read($pdo, $idB);
            if ($a === null || $b === null) { return null; }
            $plan = $merge($a, $b);
            if ($plan === null) { return null; }
            $saved = [];
            foreach ($plan['save'] ?? [] as $row) {
                if ($row->id !== $idA && $row->id !== $idB) { continue; }
                $saved[] = self::putWithNextRev($pdo, $row->with(['datasetId' => $datasetId]));
            }
            $remove = $plan['remove'] ?? null;
            $into = (string) ($plan['into'] ?? '');
            if (($remove === $idA || $remove === $idB) && ($into === $idA || $into === $idB) && $into !== $remove) {
                $gone = $remove === $idA ? $a : $b;
                $rev = self::meta($pdo, 'rev') + 1;
                $pdo->prepare('INSERT OR REPLACE INTO tombstones (id, merged_into, rev, cycle) VALUES (?, ?, ?, ?)')->execute([$remove, $into, $rev, $gone->cycle]);
                $pdo->prepare('DELETE FROM rows WHERE id = ?')->execute([$remove]);
                self::setMeta($pdo, 'rev', $rev);
            }
            return $saved;
        });
    }

    public function tombstones(string $datasetId): array
    {
        $pdo = $this->db($datasetId);
        if ($pdo === null) { return []; }
        $out = [];
        foreach ($pdo->query('SELECT id, merged_into, rev, cycle FROM tombstones ORDER BY rev, id') as $t) {
            $out[(string) $t['id']] = ['merged_into' => (string) $t['merged_into'], 'rev' => (int) $t['rev'], 'cycle' => (int) $t['cycle']];
        }
        return $out;
    }

    public function currentRev(string $datasetId): int
    {
        $pdo = $this->db($datasetId);
        return $pdo === null ? 0 : self::meta($pdo, 'rev');
    }

    /** Stored in `memo` with the stamp read before computing: a change made while counting moves it, and the next read counts again. */
    public function cachedCount(string $datasetId, string $what, callable $compute): int
    {
        return $this->memo($datasetId, 'count:' . $what, '', static fn(): int => (int) $compute(), static fn(mixed $v): bool => is_int($v));
    }

    /** As cachedCount, with $key: a change to what else $compute reads moves it. A value JSON cannot hold is computed again next time. */
    public function cachedValue(string $datasetId, string $what, string $key, callable $compute): mixed
    {
        return $this->memo($datasetId, 'value:' . $what, $key, $compute, static fn(): bool => true);
    }

    /**
     * Stored without the row lock, as the files store theirs: it changes no row, and cachedCount is called where the lock
     * may not be taken. A value not stored (the database busy past the timeout) is computed again next time.
     */
    private function memo(string $datasetId, string $what, string $key, callable $compute, callable $usable): mixed
    {
        $pdo = $this->db($datasetId);
        if ($pdo === null) { return $compute(); }
        $stamp = self::stamp($pdo);
        $q = $pdo->prepare('SELECT stamp, key, v FROM memo WHERE what = ?');
        $q->execute([$what]);
        $entry = $q->fetch(\PDO::FETCH_ASSOC);
        $q = null;
        if (is_array($entry) && $entry['stamp'] === $stamp && $entry['key'] === $key) {
            $v = json_decode((string) $entry['v'], true);
            if (json_last_error() === JSON_ERROR_NONE && $usable($v)) { return $v; }
        }
        $v = $compute();
        try {
            $pdo->prepare('INSERT OR REPLACE INTO memo (what, stamp, key, v) VALUES (?, ?, ?, ?)')
                ->execute([$what, $stamp, $key, json_encode($v, self::JSON | JSON_THROW_ON_ERROR)]);
        } catch (\Throwable) {}
        return $v;
    }

    /** Asks every search's database: correct and slow, only for the callers that do not name the search yet. */
    public function find(string $id): ?DatasetRow
    {
        if (!self::safeId($id)) { return null; }
        foreach ($this->searches() as $datasetId) {
            $row = $this->findIn($datasetId, $id);
            if ($row !== null) { return $row; }
        }
        return null;
    }

    public function findIn(string $datasetId, string $id): ?DatasetRow
    {
        if (!self::safeId($id)) { return null; }
        $pdo = $this->db($datasetId);
        return $pdo === null ? null : self::read($pdo, $id);
    }

    /** Rows and tombstones go; the counters stay, so revs keep growing after Clear rows. */
    public function deleteForDataset(string $datasetId): int
    {
        if (!self::safeId($datasetId)) { return 0; }
        return $this->write($datasetId, false, static function (\PDO $pdo): int {
            $n = $pdo->exec('DELETE FROM rows');
            $pdo->exec('DELETE FROM tombstones');
            self::changed($pdo);
            return (int) $n;
        }) ?? 0;
    }

    /** Only the searches holding the row are locked and written. */
    public function delete(string $id): bool
    {
        if (!self::safeId($id)) { return false; }
        $ok = false;
        foreach ($this->searches() as $datasetId) {
            $q = $this->db($datasetId)?->prepare('SELECT 1 FROM rows WHERE id = ?');
            if ($q === null || !$q->execute([$id]) || $q->fetchColumn() === false) { continue; }
            $q = null;
            $gone = $this->write($datasetId, false, static function (\PDO $pdo) use ($id): bool {
                $del = $pdo->prepare('DELETE FROM rows WHERE id = ?');
                $del->execute([$id]);
                if ($del->rowCount() === 0) { return false; }
                self::changed($pdo);
                return true;
            });
            if ($gone === true) { $ok = true; }
        }
        return $ok;
    }

    public function forDataset(string $datasetId, array $filters = []): array
    {
        $rows = $this->allRows($datasetId);
        if ($filters === []) { return $rows; }
        return array_values(array_filter($rows, fn(DatasetRow $row): bool => RowFilters::matches($row, $filters)));
    }

    public function dedupKeys(string $datasetId): array
    {
        $pdo = $this->db($datasetId);
        if ($pdo === null) { return []; }
        return array_map('strval', $pdo->query('SELECT DISTINCT dedup_key FROM rows ORDER BY dedup_key')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Every row, read from the database only when it may have changed since the last read: the key is the change stamp
     * (read before the rows, so a change made while reading moves it and the next read reads again) and the file's inode.
     * Filtered after decoding (RowFilters), as the files are: a row's review state as read can differ from the one stored.
     *
     * @return list<DatasetRow>
     */
    private function allRows(string $datasetId): array
    {
        $pdo = $this->db($datasetId);
        if ($pdo === null) { return []; }
        $path = $this->path($datasetId);
        $key = self::stamp($pdo) . '|' . self::$open[$path]['ino'];
        $kept = self::$read[$path] ?? null;
        if ($kept !== null && $kept['key'] === $key) { return $kept['rows']; }
        unset(self::$read[$path]);
        $rows = [];
        $skipped = false;
        foreach ($pdo->query('SELECT id, data FROM rows ORDER BY id') as $rec) {
            try {
                $rows[] = self::decode((string) $rec['data'], $path . '#' . $rec['id']);
            } catch (\Throwable $e) {
                $skipped = true;
                error_log('SJ skipped unreadable row ' . $path . '#' . $rec['id'] . ': ' . $e->getMessage());
            }
        }
        // Kept only when every row was read: one skipped as unreadable is tried again next time.
        if ($skipped) { return $rows; }
        self::$read[$path] = ['key' => $key, 'rows' => $rows];
        if (count(self::$read) > self::READ_KEPT) { array_shift(self::$read); }
        return $rows;
    }

    /**
     * Under the row lock, $fn's changes in one BEGIN IMMEDIATE transaction on the search's database. $create makes the
     * database when there is none (a save); otherwise there is nothing to change and $fn is not run (null), checked under
     * the lock, so a write never makes an empty database where another process just took one away.
     */
    private function write(string $datasetId, bool $create, callable $fn): mixed
    {
        if (!self::safeId($datasetId)) { throw new \InvalidArgumentException("Not a search id: {$datasetId}"); }
        if (!$create && !$this->has($datasetId)) { return null; }   // no lock taken, no folder made, for a search not here
        return RowLock::under($this->baseDir . '/' . $datasetId, function () use ($datasetId, $create, $fn): mixed {
            $path = $this->path($datasetId);
            if ($create) {
                clearstatcache(true, $path);
                if (!is_file($path)) { $this->create($datasetId, $path); }
            }
            $pdo = $this->db($datasetId);
            return $pdo === null ? null : self::transaction($pdo, $fn);
        });
    }

    /**
     * A new search's database, made whole beside its place and renamed into it, so a reader never opens a file without its
     * tables. A -wal left where no database is would be read as the new one's (SQLite checks a WAL against itself, never
     * against the file beside it), so it and its -shm go first, under the row lock.
     */
    private function create(string $datasetId, string $path): void
    {
        $tmp = dirname($path) . '/.' . self::FILE . '.' . bin2hex(random_bytes(4)) . '.tmp';
        try {
            $this->import($datasetId, [], [], 0, 0, $tmp);
            foreach (['-wal', '-shm'] as $suffix) { if (file_exists($path . $suffix)) { unlink($path . $suffix); } }
            if (!rename($tmp, $path)) { throw new \RuntimeException("Could not create {$path}"); }
        } finally {
            if (file_exists($tmp)) { @unlink($tmp); }
        }
    }

    /** @template T @param callable(\PDO): T $fn @return T */
    private static function transaction(\PDO $pdo, callable $fn): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $out = $fn($pdo);
            $pdo->exec('COMMIT');
            return $out;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->exec('ROLLBACK'); }
            throw $e;
        }
    }

    /**
     * This process's connection to the search's database, null when there is none (never made by a read: the open never
     * creates, so a file moved away between the stat and the open is an absent search, not a new empty one). One stat a
     * call: a file whose inode moved is a new database, and the old connection is dropped.
     */
    private function db(string $datasetId): ?\PDO
    {
        if (!self::safeId($datasetId)) { return null; }
        $path = $this->path($datasetId);
        clearstatcache(true, $path);
        $ino = @fileinode($path);
        $open = self::$open[$path] ?? null;
        if ($open !== null && $open['ino'] === $ino) { return $open['pdo']; }
        unset(self::$open[$path]);   // the rows read are keyed on the inode too: never given for another file
        if ($ino === false) { return null; }
        if ($this->beforeOpen !== null) { ($this->beforeOpen)($path); }
        try {
            $pdo = self::connect($path, false);
        } catch (\PDOException $e) {
            clearstatcache(true, $path);
            if (!file_exists($path)) { return null; }   // moved away meanwhile
            throw $e;
        }
        self::$open[$path] = ['pdo' => $pdo, 'ino' => $ino];
        if (count(self::$open) > self::OPEN_KEPT) { array_shift(self::$open); }
        return self::$open[$path]['pdo'];
    }

    /**
     * $create only for a database being written whole (import): any other open would leave an empty file where the search's
     * database was moved away, and the search would read as a database with no tables. busy_timeout first, so the switch to
     * WAL waits for another connection as every statement does.
     */
    private static function connect(string $path, bool $create): \PDO
    {
        $flags = \PDO::SQLITE_OPEN_READWRITE | ($create ? \PDO::SQLITE_OPEN_CREATE : 0);
        $pdo = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => $flags]);
        $pdo->exec('PRAGMA busy_timeout=5000');
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA synchronous=NORMAL');
        return $pdo;
    }

    /**
     * Text that is not UTF-8 (a page's bytes cut mid-character) is stored with U+FFFD in its place, as the files store it
     * and as the labels, planning events and model calls are written: the row is kept, never a write that fails.
     *
     * @param iterable<DatasetRow> $rows
     */
    private static function putAll(\PDO $pdo, iterable $rows): void
    {
        $put = $pdo->prepare(self::UPSERT);
        foreach ($rows as $r) {
            $put->execute([$r->id, $r->cycle, $r->rev, $r->dedupKey, $r->reviewState, $r->qualityScore, json_encode($r->toArray(), self::JSON | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
        }
    }

    /** In the write's transaction: the row and the counter move together. */
    private static function putWithNextRev(\PDO $pdo, DatasetRow $r): DatasetRow
    {
        $r = $r->with(['rev' => self::meta($pdo, 'rev') + 1]);
        self::putAll($pdo, [$r]);
        self::setMeta($pdo, 'rev', $r->rev);
        return $r;
    }

    /** A change that takes no rev (a save as is, a change in place without one, a delete): counted, so the stamp moves. */
    private static function changed(\PDO $pdo): void
    {
        $pdo->exec("INSERT INTO meta (k, v) VALUES ('gen', '1') ON CONFLICT(k) DO UPDATE SET v = CAST(v AS INTEGER) + 1");
    }

    private static function meta(\PDO $pdo, string $k): int
    {
        $q = $pdo->prepare('SELECT v FROM meta WHERE k = ?');
        $q->execute([$k]);
        return (int) $q->fetchColumn();
    }

    private static function setMeta(\PDO $pdo, string $k, int $v): void
    {
        $pdo->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, (string) $v]);
    }

    /** The rows' change stamp: the rev counter and the count of changes that take no rev. */
    private static function stamp(\PDO $pdo): string
    {
        $m = $pdo->query("SELECT k, v FROM meta WHERE k IN ('rev', 'gen')")->fetchAll(\PDO::FETCH_KEY_PAIR);
        return ($m['rev'] ?? '0') . '.' . ($m['gen'] ?? '0');
    }

    private static function read(\PDO $pdo, string $id): ?DatasetRow
    {
        $q = $pdo->prepare('SELECT data FROM rows WHERE id = ?');
        $q->execute([$id]);
        $data = $q->fetchColumn();
        return $data === false ? null : self::decode((string) $data, $id);
    }

    private static function decode(string $json, string $where): DatasetRow
    {
        $a = json_decode($json, true);
        if (!is_array($a)) { throw new CorruptRecordException("Unreadable or corrupt row: {$where}"); }
        return DatasetRow::fromArray($a);
    }

    /** The searches with a database here. @return list<string> */
    private function searches(): array
    {
        $out = [];
        foreach (glob($this->baseDir . '/*/' . self::FILE) ?: [] as $f) {
            $id = basename(dirname($f));
            if (self::safeId($id)) { $out[] = $id; }
        }
        return $out;
    }

    /** Only called with an id safeId accepted. */
    private function path(string $datasetId): string
    {
        return $this->baseDir . '/' . $datasetId . '/' . self::FILE;
    }

    private static function safeId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1;
    }
}
