<?php
namespace App\Lib\Production;

use App\Lib\Harvester\Repository\RowsCopy;
use App\Lib\Harvester\Service\{AssistLog, PlanningLog};

/**
 * One search's files in a storage ($from), copied to another storage as plain files, for an operator's check to run on a
 * copy (bin/assist-answer-check.php), and for the copy Start over keeps of what it deletes (Retention\StartOverCopies). No
 * repository is built over the source (their constructors make folders, and the cost ledger's read keeps its index), so
 * not one of its files or folders is written, made or touched, but a search's database (rows/ID/rows.db): SQLite may make
 * and remove its -wal and -shm, and fold into it a -wal a stopped writer left (the same rows; RowsCopy says when).
 *
 * Copied: datasets/ID.json, plans/ID/, rows/ID/, steering/ID.steering.json, frontier/ID.json (where its searches stand,
 * when it has one), the runs whose datasetId is ID, the events of
 * those runs and of the search's planning and messages, and the cost lines (cost/entries/*.json) whose datasetId is ID. The
 * copy's cost index is left to be built where it is read (FileCostIndex lists the lines it finds). A file or folder that
 * cannot be read or copied stops the copy (an exception): a copy kept to be restored from must not be missing a part, and an
 * unreadable folder is not an empty one. Two things are passed over because the search is live while it is copied: the temp
 * files the repositories write before renaming them (dot names ending in .tmp, AtomicFile), and a file that was there when
 * listed and is gone when copied (renamed or deleted meanwhile, so nothing of it is lost).
 *
 * The rows folder is copied by RowsCopy, by the same rules: a search whose rows are in its database (rows/ID/rows.db) has it
 * copied by SQLite, whole as of one moment while it may be written, and the files its rows were kept in before
 * (rows/ID/.files/) are left out.
 */
final class SearchFiles
{
    public function __construct(private readonly string $from) {}

    /**
     * Search $id copied into the storage $to. $costLines false leaves its cost lines out: finding them reads every line of
     * the storage, and Start over, which keeps them, has no need of them. @return int the files copied
     * @throws \InvalidArgumentException no such search @throws \RuntimeException a file could not be copied
     */
    public function copyTo(string $to, string $id, bool $costLines = true): int
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || !is_file($this->from . '/datasets/' . $id . '.json')) {
            throw new \InvalidArgumentException('No search ' . $id . ' in ' . $this->from);
        }
        $n = $this->file('datasets/' . $id . '.json', $to) + $this->dir('plans/' . $id, $to)
            + RowsCopy::folder($this->from . '/rows/' . $id, $to . '/rows/' . $id)
            + $this->file('steering/' . $id . '.steering.json', $to) + $this->file('frontier/' . $id . '.json', $to);
        $logs = [PlanningLog::runId($id), AssistLog::runId($id)];
        foreach ($this->ofSearch('runs/*.json', $id) as $rel => $run) {
            $n += $this->file($rel, $to);
            $logs[] = (string) ($run['id'] ?? '');
        }
        foreach (array_filter($logs, static fn(string $r): bool => preg_match('/^[A-Za-z0-9_-]{1,80}$/', $r) === 1) as $runId) {
            $n += $this->file('events/' . $runId . '.events.jsonl', $to);
        }
        foreach ($costLines ? array_keys($this->ofSearch('cost/entries/*.json', $id)) : [] as $rel) { $n += $this->file($rel, $to); }
        return $n;
    }

    /** The JSON records under $pattern whose datasetId is $id, by their path relative to the source. @return array<string, array<string, mixed>> */
    private function ofSearch(string $pattern, string $id): array
    {
        $out = [];
        $found = glob($this->from . '/' . $pattern, GLOB_ERR);
        if ($found === false) {
            // GLOB_ERR: false for a folder that can't be read, and for one that is not there (nothing to copy).
            if (is_dir(dirname($this->from . '/' . $pattern))) { throw new \RuntimeException('Could not list ' . dirname($pattern)); }
            return [];
        }
        foreach ($found as $f) {
            $raw = @file_get_contents($f);
            if ($raw === false && is_file($f)) { throw new \RuntimeException('Could not read ' . substr($f, strlen($this->from) + 1)); }
            $r = json_decode((string) $raw, true);
            if (is_array($r) && ($r['datasetId'] ?? null) === $id) { $out[substr($f, strlen($this->from) + 1)] = $r; }
        }
        return $out;
    }

    /** The source's file $rel copied to the same place under $to: 1, or 0 when the source has none. */
    private function file(string $rel, string $to): int
    {
        $src = $this->from . '/' . $rel;
        if (!is_file($src)) { return 0; }
        $dst = $to . '/' . $rel;
        if (!is_dir(dirname($dst)) && !@mkdir(dirname($dst), 0777, true) && !is_dir(dirname($dst))) {
            throw new \RuntimeException('Could not make the folder of ' . $rel);
        }
        if (!@copy($src, $dst)) {
            if (!file_exists($src)) { @unlink($dst); return 0; }   // renamed or deleted since it was listed
            throw new \RuntimeException('Could not copy ' . $rel);
        }
        return 1;
    }

    /** Every file under the source's folder $rel copied, folders included. @return int the files copied */
    private function dir(string $rel, string $to): int
    {
        if (!is_dir($this->from . '/' . $rel)) { return 0; }
        $names = @scandir($this->from . '/' . $rel);
        if ($names === false) { throw new \RuntimeException('Could not list ' . $rel); }
        $n = 0;
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || ($name[0] === '.' && str_ends_with($name, '.tmp'))) { continue; }
            $n += is_dir($this->from . '/' . $rel . '/' . $name) ? $this->dir($rel . '/' . $name, $to) : $this->file($rel . '/' . $name, $to);
        }
        return $n;
    }
}
