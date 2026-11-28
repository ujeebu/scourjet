<?php
namespace App\Lib\Production;

use App\Lib\Harvester\Service\{AssistLog, PlanningLog};

/**
 * One search's files in a storage ($from), copied to another storage as plain files, for an operator's check to run on a
 * copy (bin/assist-answer-check.php). The source is only read: no repository is built over it (their constructors make
 * folders, and the cost ledger's read keeps its index), so not one of its files or folders is written, made or touched.
 *
 * Copied: datasets/ID.json, plans/ID/, rows/ID/, steering/ID.steering.json, the runs whose datasetId is ID, the events of
 * those runs and of the search's planning and messages, and the cost lines (cost/entries/*.json) whose datasetId is ID. The
 * copy's cost index is left to be built where it is read (FileCostIndex lists the lines it finds).
 */
final class SearchFiles
{
    public function __construct(private readonly string $from) {}

    /** Search $id copied into the storage $to. @return int the files copied @throws \InvalidArgumentException no such search */
    public function copyTo(string $to, string $id): int
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || !is_file($this->from . '/datasets/' . $id . '.json')) {
            throw new \InvalidArgumentException('No search ' . $id . ' in ' . $this->from);
        }
        $n = $this->file('datasets/' . $id . '.json', $to) + $this->dir('plans/' . $id, $to) + $this->dir('rows/' . $id, $to)
            + $this->file('steering/' . $id . '.steering.json', $to);
        $logs = [PlanningLog::runId($id), AssistLog::runId($id)];
        foreach ($this->ofSearch('runs/*.json', $id) as $rel => $run) {
            $n += $this->file($rel, $to);
            $logs[] = (string) ($run['id'] ?? '');
        }
        foreach (array_filter($logs, static fn(string $r): bool => preg_match('/^[A-Za-z0-9_-]{1,80}$/', $r) === 1) as $runId) {
            $n += $this->file('events/' . $runId . '.events.jsonl', $to);
        }
        foreach (array_keys($this->ofSearch('cost/entries/*.json', $id)) as $rel) { $n += $this->file($rel, $to); }
        return $n;
    }

    /** The JSON records under $pattern whose datasetId is $id, by their path relative to the source. @return array<string, array<string, mixed>> */
    private function ofSearch(string $pattern, string $id): array
    {
        $out = [];
        foreach (glob($this->from . '/' . $pattern) ?: [] as $f) {
            $r = json_decode((string) @file_get_contents($f), true);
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
        if (!is_dir(dirname($dst))) { mkdir(dirname($dst), 0777, true); }
        if (!copy($src, $dst)) { throw new \RuntimeException('Could not copy ' . $rel); }
        return 1;
    }

    /** Every file under the source's folder $rel copied, folders included. @return int the files copied */
    private function dir(string $rel, string $to): int
    {
        if (!is_dir($this->from . '/' . $rel)) { return 0; }
        $n = 0;
        foreach (scandir($this->from . '/' . $rel) ?: [] as $name) {
            if ($name === '.' || $name === '..') { continue; }
            $n += is_dir($this->from . '/' . $rel . '/' . $name) ? $this->dir($rel . '/' . $name, $to) : $this->file($rel . '/' . $name, $to);
        }
        return $n;
    }
}
