<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\CostEntry;
use App\Lib\Harvester\Domain\CostLedger;
use App\Lib\Harvester\Repository\CostRepository;

/**
 * The cost lines, one file each (<base>/entries/<id>.json). A dataset's ledger reads that dataset's lines only, found
 * through FileCostIndex, which record keeps; a run's ledger reads the folder, as before.
 */
final class FileCostRepository implements CostRepository
{
    private readonly FileCostIndex $index;

    /** @var \Closure(string): array<string,mixed> reads a line's file (AtomicFile::readJson; tests count the reads) */
    private readonly \Closure $readFile;

    /** @param ?\Closure(string): array<string,mixed> $readFile how a line's file is read; null: AtomicFile::readJson */
    public function __construct(private readonly string $baseDir, ?\Closure $readFile = null)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
        $this->index = new FileCostIndex($this->baseDir . '/entries', $this->baseDir . '/index');
        $this->readFile = $readFile ?? AtomicFile::readJson(...);
    }

    public function record(CostEntry $e): void
    {
        $dir = $this->baseDir . '/entries';
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        AtomicFile::writeJson($dir . '/' . $e->id . '.json', $e->toArray());
        // Then listed under its dataset, and its run's write token moved: a reader that saw the old one reads again.
        $this->index->add($e);
    }

    public function writeMark(string $datasetId, string $exceptRun = ''): string
    {
        return $this->index->writeMark($datasetId, $exceptRun);
    }

    public function ledger(string $scopeType, string $scopeId): CostLedger
    {
        // 'workspace': the dataset's workspaceId is not stored in CostEntry, so it is read as the dataset scope on the ID.
        $scoped = $scopeType === 'run'
            ? array_values(array_filter($this->loadAll(), static fn(CostEntry $e): bool => $e->runId === $scopeId))
            : $this->ofDataset($scopeId);

        $used = 0.0;
        $byProvider = [];
        foreach ($scoped as $e) {
            $used += $e->credits;
            if (!isset($byProvider[$e->provider])) {
                $byProvider[$e->provider] = 0.0;
            }
            $byProvider[$e->provider] += $e->credits;
        }

        return new CostLedger(
            balance:    0.0,   // balance is dataset-budget-relative; not computed here
            used:       $used,
            total:      0.0,
            monthly:    0.0,
            byProvider: $byProvider,
            entries:    $scoped,
        );
    }

    /** @return list<CostEntry> the dataset's lines, in id order as the folder lists them; a line whose file is gone is left out */
    private function ofDataset(string $datasetId): array
    {
        $out = [];
        foreach ($this->index->ids($datasetId, $this->entry(...)) as $id) {
            $e = $this->entry($this->baseDir . '/entries/' . $id . '.json');
            if ($e !== null && $e->datasetId === $datasetId) { $out[] = $e; }
        }
        return $out;
    }

    /** A line's file, or null when it is gone, unreadable or not a line (logged as AtomicFile::readAll logs it). */
    private function entry(string $path): ?CostEntry
    {
        if (!is_file($path)) { return null; }
        try {
            return CostEntry::fromArray(($this->readFile)($path));
        } catch (\Throwable $e) {
            error_log('SJ skipped unreadable record ' . $path . ': ' . $e->getMessage());
            return null;
        }
    }

    /** @return CostEntry[] */
    private function loadAll(): array
    {
        $dir = $this->baseDir . '/entries';
        if (!is_dir($dir)) { return []; }

        return AtomicFile::readAll($dir . '/*.json', static fn(array $a) => CostEntry::fromArray($a));
    }
}
