<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;

/**
 * Each search's rows where they are kept: its SQLite file when it has one ({search}/rows.db), else its JSON files. With the
 * parked switch row_db on (and SQLite loaded: an install without it stays on its files quietly), a search's first write
 * moves its rows into its database (RowStoreConversion) and a new search starts there; a search put back on its files
 * (pinned, {search}/.store) stays there. Reads never convert.
 *
 * A write decides under the search's row lock, so a conversion or a move back by another process is seen before it writes.
 * The conversion runs inside that lock (the lock is entered again, not waited on), and the store's write after it, never
 * inside another write's transaction. A conversion that fails leaves the search on its files: the write goes there, the
 * error is logged once, and it is noted in the search's folder (RowStoreConversion::FAILED), so no process tries that
 * search again until bin/rows-db.php convert does.
 *
 * Only a process running as the owner of the rows folder (the app's user) converts: one run as another user (a script run
 * as root) would leave a database the app cannot write. It leaves the search on its files and logs that once a search.
 */
final class RowStores implements RowRepository
{
    /** @var array<string, true> the searches whose conversion failed in this process, by folder */
    private static array $failed = [];

    /** @var array<string, true> the searches this process left on files because it does not run as the folder's owner: said once */
    private static array $notOwner = [];

    private readonly FileRowRepository $files;

    private readonly SqliteRowRepository $db;

    private readonly RowStoreConversion $conversion;

    private readonly bool $dbOn;

    private readonly ?int $euid;

    /**
     * @param ?bool $dbOn whether a write converts a search on files; null: the parked switch row_db
     * @param ?int $euid the user this process writes as (a test's seam); null: posix_geteuid(), where posix is loaded
     */
    public function __construct(private readonly string $baseDir, ?bool $dbOn = null, ?int $euid = null)
    {
        $this->files = new FileRowRepository($baseDir);
        $this->db = new SqliteRowRepository($baseDir);
        $this->conversion = new RowStoreConversion($baseDir);
        $this->dbOn = ($dbOn ?? Parked::on('row_db')) && SqliteRowRepository::available();
        $this->euid = $euid ?? (function_exists('posix_geteuid') ? posix_geteuid() : null);
    }

    /** Where the search's rows are now: 'db' or 'files'. */
    public function storeOf(string $datasetId): string
    {
        return $this->db->has($datasetId) ? 'db' : 'files';
    }

    public function save(DatasetRow $r): void
    {
        $this->writing($r->datasetId, true, static fn(RowRepository $s) => $s->save($r));
    }

    public function saveWithNextRev(DatasetRow $r): DatasetRow
    {
        return $this->writing($r->datasetId, true, static fn(RowRepository $s): DatasetRow => $s->saveWithNextRev($r));
    }

    public function modify(string $datasetId, string $rowId, callable $change, bool $nextRev = true): ?DatasetRow
    {
        return $this->writing($datasetId, false, static fn(RowRepository $s): ?DatasetRow => $s->modify($datasetId, $rowId, $change, $nextRev));
    }

    public function mergeRows(string $datasetId, string $idA, string $idB, callable $merge): ?array
    {
        return $this->writing($datasetId, false, static fn(RowRepository $s): ?array => $s->mergeRows($datasetId, $idA, $idB, $merge));
    }

    /** Rows and tombstones go; a database stays (its counters with it, as .rev stays with the files), so revs keep growing. */
    public function deleteForDataset(string $datasetId): int
    {
        return $this->writing($datasetId, false, static fn(RowRepository $s): int => $s->deleteForDataset($datasetId));
    }

    /**
     * A row deleted by its id alone, from the searches holding it in either store; it converts nothing. A file a stopped
     * conversion left beside a database is moved aside first, never taken for the row.
     */
    public function delete(string $id): bool
    {
        if (!self::safeId($id)) { return false; }
        foreach (glob($this->baseDir . '/*/' . $id . '.json') ?: [] as $f) {
            $datasetId = basename(dirname($f));
            if ($this->db->has($datasetId)) { $this->conversion->moveLeftovers($datasetId); }
        }
        $inFiles = $this->files->delete($id);
        return $this->db->delete($id) || $inFiles;
    }

    public function forDataset(string $datasetId, array $filters = []): array
    {
        return $this->reading($datasetId, static fn(RowRepository $s): array => $s->forDataset($datasetId, $filters));
    }

    /** The searches on files first (a file left beside a database is not its search's row), then the databases. */
    public function find(string $id): ?DatasetRow
    {
        if (!self::safeId($id)) { return null; }
        foreach (glob($this->baseDir . '/*/' . $id . '.json') ?: [] as $f) {
            $datasetId = basename(dirname($f));
            $row = $this->db->has($datasetId) ? null : $this->files->findIn($datasetId, $id);
            if ($row !== null) { return $row; }
        }
        return $this->db->find($id);
    }

    public function findIn(string $datasetId, string $id): ?DatasetRow
    {
        return $this->reading($datasetId, static fn(RowRepository $s): ?DatasetRow => $s->findIn($datasetId, $id));
    }

    public function tombstones(string $datasetId): array
    {
        return $this->reading($datasetId, static fn(RowRepository $s): array => $s->tombstones($datasetId));
    }

    public function currentRev(string $datasetId): int
    {
        return $this->reading($datasetId, static fn(RowRepository $s): int => $s->currentRev($datasetId));
    }

    public function cachedCount(string $datasetId, string $what, callable $compute): int
    {
        return $this->reading($datasetId, static fn(RowRepository $s): int => $s->cachedCount($datasetId, $what, $compute));
    }

    public function cachedValue(string $datasetId, string $what, string $key, callable $compute): mixed
    {
        return $this->reading($datasetId, static fn(RowRepository $s): mixed => $s->cachedValue($datasetId, $what, $key, $compute));
    }

    public function dedupKeys(string $datasetId): array
    {
        return $this->reading($datasetId, static fn(RowRepository $s): array => $s->dedupKeys($datasetId));
    }

    /**
     * $read on the store holding the search's rows, and on the other when they moved while it read (another process
     * converted the search, or put it back): a conversion puts the new store in place before it moves the old one's files,
     * so a read that may have seen them half moved is read again where they went.
     */
    private function reading(string $datasetId, callable $read): mixed
    {
        $onDb = $this->db->has($datasetId);
        $out = $read($onDb ? $this->db : $this->files);
        return $this->db->has($datasetId) === $onDb ? $out : $read($onDb ? $this->files : $this->db);
    }

    /**
     * $write on the store the search's rows are in, decided under its row lock. A write that makes no rows ($creates false)
     * on a search with no folder answers as the files do today (nothing there), making nothing.
     */
    private function writing(string $datasetId, bool $creates, callable $write): mixed
    {
        $dir = $this->baseDir . '/' . $datasetId;
        if (!self::safeId($datasetId) || (!$creates && !is_dir($dir))) { return $write($this->files); }
        return RowLock::under($dir, fn(): mixed => $write($this->storeToWrite($datasetId)));
    }

    /** Called under the search's row lock. */
    private function storeToWrite(string $datasetId): RowRepository
    {
        if ($this->db->has($datasetId)) {
            $this->conversion->moveLeftovers($datasetId);
            return $this->db;
        }
        $key = $this->baseDir . '/' . $datasetId;
        if (!$this->dbOn || isset(self::$failed[$key]) || $this->conversion->pinned($datasetId) || $this->conversion->failure($datasetId) !== null) {
            return $this->files;
        }
        $owner = @fileowner(is_dir($this->baseDir) ? $this->baseDir : dirname($this->baseDir));   // the storage's, before rows/ is made
        if ($this->euid !== null && $owner !== false && $owner !== $this->euid) {
            if (isset(self::$notOwner[$key])) { return $this->files; }
            self::$notOwner[$key] = true;
            error_log("SJ rows of search {$datasetId} stay on files: this process runs as uid {$this->euid}, not as the owner of {$this->baseDir} (uid {$owner})");
            return $this->files;
        }
        try {
            $this->conversion->toDb($datasetId);
            return $this->db;
        } catch (RowStoreConversionFailed $e) {
            self::$failed[$key] = true;
            try {
                $this->conversion->markFailed($datasetId, $e->getMessage());
            } catch (\Throwable) {}   // not noted: this process still leaves it, the next one tries again
            error_log('SJ rows of search ' . $datasetId . ' stay on files: ' . $e->getMessage());
            return $this->files;
        }
    }


    private static function safeId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1;
    }
}
