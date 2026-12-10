<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\LockOrder;
use App\Lib\Harvester\Repository\RowRepository;

final class FileRowRepository implements RowRepository
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    /**
     * Insert a row, or replace a stored one in place (same id, same file) with an atomic
     * rename, so a reader never sees a half-written row and the dataset's row count is
     * unchanged by an update.
     */
    /** A row saved as it is (no rev), and the change counted, under the row lock (review N3: no count lost). */
    public function save(DatasetRow $r): void
    {
        $this->underRowLock($r->datasetId, function () use ($r): void {
            $this->put($r);
            $this->changed($r->datasetId);
        });
    }

    private function put(DatasetRow $r): void
    {
        $dir = $this->baseDir . '/' . $r->datasetId;
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        AtomicFile::writeJson($dir . '/' . $r->id . '.json', $r->toArray());
    }

    /**
     * A change that takes no row rev (a mark, a delete, a save without rev): {dataset}/.gen counts them, so a stored count
     * (cachedCount) keyed on the rev and this counter is never read after a change. Written after the change, as the rev is,
     * and always under the row lock (its read and write are one step): every caller holds it.
     */
    private function changed(string $datasetId): void
    {
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { return; }
        $raw = @file_get_contents($dir . '/.gen');
        AtomicFile::write($dir . '/.gen', (string) ((is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : 0) + 1));
    }

    /**
     * The rows' change stamp: the rev counter's file and the count of changes that take no rev, as they are on disk (never
     * the rows read: a dataset whose rows came before the counter has no .rev, and its stamp is still two small reads).
     */
    private function stamp(string $datasetId): string
    {
        $dir = $this->baseDir . '/' . $datasetId;
        $rev = @file_get_contents($dir . '/.rev');
        $gen = @file_get_contents($dir . '/.gen');
        return (is_string($rev) ? trim($rev) : '-') . '.' . (is_string($gen) ? trim($gen) : '0');
    }

    /**
     * Stored in {dataset}/.count.json by $what with the stamp read before computing: a change made while counting moves the
     * stamp, so the next read counts again. A dotfile, so the *.json globs never read it as a row.
     */
    public function cachedCount(string $datasetId, string $what, callable $compute): int
    {
        if (!self::safeId($datasetId)) { return (int) $compute(); }
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { return (int) $compute(); }
        $stamp = $this->stamp($datasetId);
        $path = $dir . '/.count.json';
        $stored = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        $entry = is_array($stored) ? ($stored[$what] ?? null) : null;
        if (is_array($entry) && ($entry['stamp'] ?? null) === $stamp && is_int($entry['n'] ?? null)) { return $entry['n']; }
        $n = (int) $compute();
        $all = is_array($stored) ? $stored : [];
        $all[$what] = ['stamp' => $stamp, 'n' => $n];
        try { AtomicFile::writeJson($path, $all); } catch (\Throwable) {}   // a count not stored is counted again next time
        return $n;
    }

    /**
     * Stored in {dataset}/.memo.json by $what with the stamp read before computing and $key: a change to the rows made while
     * computing moves the stamp, a change to what else it reads moves $key, and either is worked out again. A value JSON cannot
     * hold, or one not stored, is computed again next time.
     */
    public function cachedValue(string $datasetId, string $what, string $key, callable $compute): mixed
    {
        if (!self::safeId($datasetId)) { return $compute(); }
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { return $compute(); }
        $stamp = $this->stamp($datasetId);
        $path = $dir . '/.memo.json';
        $stored = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        $entry = is_array($stored) ? ($stored[$what] ?? null) : null;
        if (is_array($entry) && ($entry['stamp'] ?? null) === $stamp && ($entry['key'] ?? null) === $key && array_key_exists('v', $entry)) { return $entry['v']; }
        $v = $compute();
        $all = is_array($stored) ? $stored : [];
        $all[$what] = ['stamp' => $stamp, 'key' => $key, 'v' => $v];
        try { AtomicFile::writeJson($path, $all); } catch (\Throwable) {}
        return $v;
    }

    /**
     * The counter is {dataset}/.rev (a dotfile, so the *.json globs and deleteForDataset
     * never touch it: Clear rows keeps revs growing), written atomically and incremented under
     * an flock on {dataset}/.rev.lock. A missing counter starts from the highest rev on the
     * dataset's rows, so rows saved before the counter existed are never out-numbered.
     */
    public function saveWithNextRev(DatasetRow $r): DatasetRow
    {
        return $this->underRowLock($r->datasetId, fn(): DatasetRow => $this->writeWithNextRev($r));
    }

    /**
     * Under the same lock as saveWithNextRev, the stored row is read fresh, handed to $change,
     * and what it returns is saved; null leaves the row as it is. So two writers changing
     * different parts of one row (a merge and a user mark) never undo each other.
     * $change must not write rows itself (the lock is held).
     */
    public function modify(string $datasetId, string $rowId, callable $change, bool $nextRev = true): ?DatasetRow
    {
        if (!self::safeId($datasetId) || !self::safeId($rowId)) { return null; }
        $path = $this->baseDir . '/' . $datasetId . '/' . $rowId . '.json';
        if (!is_file($path)) { return null; }
        return $this->underRowLock($datasetId, function () use ($path, $datasetId, $rowId, $change, $nextRev): ?DatasetRow {
            if (!is_file($path)) { return null; }   // cleared meanwhile
            $fresh = DatasetRow::fromArray(AtomicFile::readJson($path));
            $changed = $change($fresh);
            if ($changed === null) { return $fresh; }
            $changed = $changed->with(['id' => $rowId, 'datasetId' => $datasetId]);
            if ($nextRev) { return $this->writeWithNextRev($changed); }
            $this->put($changed);
            $this->changed($datasetId);   // the change counted (no rev), under this lock
            return $changed;
        });
    }

    /**
     * The tombstones live in {dataset}/.tombstones.json (a dotfile: the *.json globs never read
     * it as a row).
     */
    public function mergeRows(string $datasetId, string $idA, string $idB, callable $merge): ?array
    {
        if (!self::safeId($datasetId) || !self::safeId($idA) || !self::safeId($idB) || $idA === $idB) { return null; }
        $dir = $this->baseDir . '/' . $datasetId;
        return $this->underRowLock($datasetId, function () use ($dir, $datasetId, $idA, $idB, $merge): ?array {
            $pa = $dir . '/' . $idA . '.json';
            $pb = $dir . '/' . $idB . '.json';
            if (!is_file($pa) || !is_file($pb)) { return null; }
            $a = DatasetRow::fromArray(AtomicFile::readJson($pa));
            $b = DatasetRow::fromArray(AtomicFile::readJson($pb));
            $plan = $merge($a, $b);
            if ($plan === null) { return null; }
            $saved = [];
            foreach ($plan['save'] ?? [] as $row) {
                if ($row->id !== $idA && $row->id !== $idB) { continue; }
                $saved[] = $this->writeWithNextRev($row->with(['datasetId' => $datasetId]));
            }
            $remove = $plan['remove'] ?? null;
            $into = (string) ($plan['into'] ?? '');
            if (($remove === $idA || $remove === $idB) && ($into === $idA || $into === $idB) && $into !== $remove) {
                $gone = $remove === $idA ? $a : $b;
                $rev = $this->readRev($datasetId) + 1;
                $tombs = $this->tombstones($datasetId);
                $tombs[$remove] = ['merged_into' => $into, 'rev' => $rev, 'cycle' => $gone->cycle];
                AtomicFile::writeJson($dir . '/.tombstones.json', $tombs);
                @unlink($dir . '/' . $remove . '.json');
                AtomicFile::write($dir . '/.rev', (string) $rev);
            }
            return $saved;
        });
    }

    public function tombstones(string $datasetId): array
    {
        if (!self::safeId($datasetId)) { return []; }
        $path = $this->baseDir . '/' . $datasetId . '/.tombstones.json';
        if (!is_file($path)) { return []; }
        try {
            $all = AtomicFile::readJson($path);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($all as $id => $t) {
            if (is_array($t) && isset($t['merged_into'])) {
                $out[(string) $id] = ['merged_into' => (string) $t['merged_into'], 'rev' => (int) ($t['rev'] ?? 0), 'cycle' => (int) ($t['cycle'] ?? 0)];
            }
        }
        return $out;
    }

    /** Called with the dataset's row lock ({dataset}/.rev.lock) held. */
    private function writeWithNextRev(DatasetRow $r): DatasetRow
    {
        $rev = $this->readRev($r->datasetId) + 1;
        $r = $r->with(['rev' => $rev]);
        $this->put($r);
        AtomicFile::write($this->baseDir . '/' . $r->datasetId . '/.rev', (string) $rev);
        return $r;
    }

    private function underRowLock(string $datasetId, callable $fn): mixed
    {
        LockOrder::beforeTaking('row');
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        // 'e' = close-on-exec, so a worker spawned meanwhile never inherits the lock.
        $h = fopen($dir . '/.rev.lock', 'ce');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new \RuntimeException("Could not lock the row counter for dataset: {$datasetId}");
        }
        try {
            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    private static function safeId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1;
    }

    public function currentRev(string $datasetId): int
    {
        return $this->readRev($datasetId);
    }

    private function readRev(string $datasetId): int
    {
        $raw = @file_get_contents($this->baseDir . '/' . $datasetId . '/.rev');
        if (is_string($raw) && ctype_digit(trim($raw))) { return (int) trim($raw); }
        // Rows from before the counter: their highest rev, stored until they change (cachedCount), not read again each time.
        return $this->cachedCount($datasetId, 'max_rev', function () use ($datasetId): int {
            $max = 0;
            foreach ($this->forDataset($datasetId) as $row) { $max = max($max, $row->rev); }
            return $max;
        });
    }

    public function find(string $id): ?DatasetRow
    {
        $pattern = $this->baseDir . '/*/' . $id . '.json';
        $files = glob($pattern);
        if (empty($files)) { return null; }
        return DatasetRow::fromArray(AtomicFile::readJson($files[0]));
    }

    /**
     * Under the row lock, so an in-place change (modify) running meanwhile either lands before
     * the delete or finds the row gone: it can never write a cleared row back.
     */
    public function deleteForDataset(string $datasetId): int
    {
        if (!is_dir($this->baseDir . '/' . $datasetId)) { return 0; }
        return $this->underRowLock($datasetId, function () use ($datasetId): int {
            $n = 0;
            foreach (glob($this->baseDir . '/' . $datasetId . '/*.json') ?: [] as $f) { if (@unlink($f)) { $n++; } }
            @unlink($this->baseDir . '/' . $datasetId . '/.tombstones.json');   // nothing left to point at
            $this->changed($datasetId);
            return $n;
        });
    }

    public function delete(string $id): bool
    {
        $ok = false;
        foreach (glob($this->baseDir . '/*/' . $id . '.json') ?: [] as $f) {
            $ds = basename(dirname($f));
            if ($this->underRowLock($ds, function () use ($f, $ds): bool {
                if (!@unlink($f)) { return false; }
                $this->changed($ds);
                return true;
            })) { $ok = true; }
        }
        return $ok;
    }

    public function forDataset(string $datasetId, array $filters = []): array
    {
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { return []; }
        $rows = $this->allRows($datasetId, $dir);
        if ($filters === []) { return $rows; }
        return array_values(array_filter($rows, fn(DatasetRow $row): bool => $this->matchesFilters($row, $filters)));
    }

    /**
     * The last rows read, by folder (READ_KEPT folders at most): a page and its live stream read a search's rows many times
     * while nothing changes, and reading them (one file a row) is most of a page's work on a large search.
     *
     * @var array<string, array{key: string, rows: list<DatasetRow>}>
     */
    private static array $read = [];

    private const READ_KEPT = 2;

    /**
     * Every row of $dir, read from the files only when they may have changed since the last read: the key is the change
     * stamp (read before the files, so a change made while reading moves it and the next read reads again), the folder's
     * row file count and its time (a file written or removed straight in the folder, not through this store).
     *
     * @return list<DatasetRow>
     */
    private function allRows(string $datasetId, string $dir): array
    {
        clearstatcache(true, $dir);
        $files = glob($dir . '/*.json') ?: [];
        $key = $this->stamp($datasetId) . '|' . count($files) . '|' . (string) @filemtime($dir);
        $kept = self::$read[$dir] ?? null;
        if ($kept !== null && $kept['key'] === $key) { return $kept['rows']; }
        $rows = AtomicFile::readAll($dir . '/*.json', static fn(array $a) => DatasetRow::fromArray($a));
        unset(self::$read[$dir]);
        // Kept only when every file listed was read: a record skipped as unreadable is tried again next time.
        if (count($rows) !== count($files)) { return $rows; }
        self::$read[$dir] = ['key' => $key, 'rows' => $rows];
        if (count(self::$read) > self::READ_KEPT) { array_shift(self::$read); }
        return $rows;
    }

    public function dedupKeys(string $datasetId): array
    {
        $dir = $this->baseDir . '/' . $datasetId;
        if (!is_dir($dir)) { return []; }

        $keys = [];
        foreach (AtomicFile::readAll($dir . '/*.json', static fn(array $a) => DatasetRow::fromArray($a)) as $row) {
            $keys[] = $row->dedupKey;
        }

        return array_values(array_unique($keys));
    }

    private function matchesFilters(DatasetRow $row, array $filters): bool
    {
        // minQuality filter: keep rows with qualityScore >= minQuality
        if (array_key_exists('minQuality', $filters)) {
            if ($row->qualityScore < $filters['minQuality']) {
                return false;
            }
        }

        // missingField filter: keep rows where empty($fields[$name])
        if (array_key_exists('missingField', $filters)) {
            $fieldName = $filters['missingField'];
            if (!empty($row->fields[$fieldName])) {
                return false;
            }
        }

        // reviewState filter: exact match on reviewState
        if (array_key_exists('reviewState', $filters)) {
            if ($row->reviewState !== $filters['reviewState']) {
                return false;
            }
        }

        // cycle filter: exact match on cycle
        if (array_key_exists('cycle', $filters)) {
            if ($row->cycle !== $filters['cycle']) {
                return false;
            }
        }

        return true;
    }
}
