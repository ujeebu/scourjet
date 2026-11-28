<?php
namespace App\Lib\Harvester\Store;

use App\Lib\Harvester\Row;

interface RowSink
{
    /**
     * @return string inserted|duplicate|excluded, or merged (the owner merged it into a stored row
     *                it changed), or halted (the owner stopped the run: the engine stops at once)
     */
    public function upsert(Row $row, ?int $runId): string;
    public function isExcluded(string $dedupKey): bool;
    /** True if a (kept) row with this dedup key is already stored — used to skip re-judging duplicates. */
    public function exists(string $dedupKey): bool;
    public function countForRun(int $runId): int;
}
