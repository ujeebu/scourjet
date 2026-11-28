<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\CostEntry;

/**
 * Where each dataset's cost lines are, so a dataset's ledger reads its own lines and not the whole install's (every
 * search of every account, hosted): a list of line ids for each dataset, appended as lines are written, and a write
 * token for each dataset and run.
 *
 * Lines a writer put in the folder without listing them are listed by a reconcile: lines from before this index, or
 * from a pass worker still running the release before this one (a reload of PHP-FPM leaves pass workers running), or
 * from a release rolled back. The first read builds the lists from every line once. After that the folder is compared
 * with the lists at most once every RECONCILE seconds, for every process at once, so such a line is listed within a
 * minute.
 *
 *   <index>/all.ids                          every id listed, one per line (what the reconcile compares with)
 *   <index>/.reconciled                      touched at each reconcile (its time is when)
 *   <index>/<sha256 of dataset>/ids          the dataset's line ids, one per line, appended (an id twice is one line)
 *   <index>/<sha256 of dataset>/mark.<sha256 of run>   a fresh token each time a line of that run is written
 */
final class FileCostIndex
{
    public const RECONCILE = 60;

    public function __construct(private readonly string $entriesDir, private readonly string $dir) {}

    /**
     * Lists a line just written (its file first): its dataset's list, the list of all, then its run's write token. Never
     * throws: a line it failed to list is listed by the next reconcile.
     */
    public function add(CostEntry $e): void
    {
        try {
            $this->append($this->datasetDir($e->datasetId) . '/ids', $e->id);
            $this->append($this->dir . '/all.ids', $e->id);
            AtomicFile::write($this->datasetDir($e->datasetId) . '/mark.' . hash('sha256', $e->runId), bin2hex(random_bytes(8)));
        } catch (\RuntimeException $x) {
            error_log('SJ cost ledger: listing line ' . $e->id . ': ' . $x->getMessage());
        }
    }

    /**
     * The dataset's line ids, each once, sorted as the folder is.
     *
     * @param \Closure(string): ?CostEntry $read reads a line's file (null: unreadable), for the lines the reconcile lists
     * @return list<string>
     */
    public function ids(string $datasetId, \Closure $read): array
    {
        $this->reconcileIfDue($read);
        $ids = array_keys(array_flip(self::lines($this->datasetDir($datasetId) . '/ids')));
        sort($ids, SORT_STRING);
        return $ids;
    }

    /**
     * A token that moves each time a line of the dataset is written, leaving out $exceptRun's lines ('' leaves none out):
     * '' before the first line.
     */
    public function writeMark(string $datasetId, string $exceptRun = ''): string
    {
        $skip = $exceptRun !== '' ? 'mark.' . hash('sha256', $exceptRun) : null;
        $tokens = [];
        foreach (glob($this->datasetDir($datasetId) . '/mark.*') ?: [] as $f) {
            if (basename($f) === $skip) { continue; }
            $tokens[basename($f)] = (string) @file_get_contents($f);
        }
        if ($tokens === []) { return ''; }
        ksort($tokens);
        return md5((string) json_encode($tokens));
    }

    /** @param \Closure(string): ?CostEntry $read */
    private function reconcileIfDue(\Closure $read): void
    {
        $stamp = $this->dir . '/.reconciled';
        if ($this->fresh($stamp)) { return; }
        if (!is_dir($this->dir)) { @mkdir($this->dir, 0777, true); }
        $lock = @fopen($this->dir . '/.lock', 'c');
        if ($lock !== false) { flock($lock, LOCK_EX); }
        try {
            if ($this->fresh($stamp)) { return; }   // another process reconciled while this one waited
            $known = array_flip(self::lines($this->dir . '/all.ids'));
            $found = [];   // dataset id => the ids found for it
            foreach (glob($this->entriesDir . '/*.json') ?: [] as $f) {
                $id = basename($f, '.json');
                if (isset($known[$id])) { continue; }
                $e = $read($f);
                if ($e === null) { continue; }   // unreadable now: tried again at the next reconcile
                $found[$e->datasetId][] = $e->id;
            }
            // Each dataset's list first, then the list of all: an id is never taken as listed before its dataset lists it.
            foreach ($found as $datasetId => $ids) { $this->append($this->datasetDir((string) $datasetId) . '/ids', ...$ids); }
            if ($found !== []) { $this->append($this->dir . '/all.ids', ...array_merge(...array_values($found))); }
            @touch($stamp, Clock::now());
        } catch (\RuntimeException $x) {
            error_log('SJ cost ledger: the reconcile of the lists: ' . $x->getMessage());
        } finally {
            if ($lock !== false) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    private function fresh(string $stamp): bool
    {
        clearstatcache(true, $stamp);
        $at = @filemtime($stamp);
        return $at !== false && Clock::now() - $at < self::RECONCILE;
    }

    private function datasetDir(string $datasetId): string
    {
        return $this->dir . '/' . hash('sha256', $datasetId);
    }

    /** Ids at the end of a list, in one locked write, so two writers' appends never interleave. */
    private function append(string $file, string ...$ids): void
    {
        if (!is_dir(dirname($file))) { @mkdir(dirname($file), 0777, true); }
        if (@file_put_contents($file, implode("\n", $ids) . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Could not append to ' . $file);
        }
    }

    /** @return list<string> */
    private static function lines(string $file): array
    {
        $raw = @file_get_contents($file);
        return is_string($raw) && $raw !== '' ? array_values(array_filter(explode("\n", $raw), static fn(string $l): bool => $l !== '')) : [];
    }
}
