<?php
namespace App\Lib\Harvester\Store;

use App\DataStores\RowDataStore;
use App\Lib\Harvester\Row;

final class RowStore implements RowSink
{
    public function __construct(private readonly string $job) {}

    /** Returns one of: inserted | duplicate | excluded */
    public function upsert(Row $row, ?int $runId): string
    {
        if ($this->isExcluded($row->dedupKey)) {
            return 'excluded';
        }
        $ds = new RowDataStore();
        $existing = $ds->find(['job' => $this->job, 'dedup_key' => $row->dedupKey], 1);
        if (count($existing) > 0) {
            return $row->status === 'excluded' ? 'excluded' : 'duplicate';
        }
        $ds->save([
            'job' => $this->job,
            'run_id' => $runId,
            'dedup_key' => $row->dedupKey,
            'data' => json_encode($row->data),
            'provenance' => json_encode($row->provenance),
            'score' => $row->score,
            'status' => $row->status,
            'missing_fields' => json_encode($row->missingFields),
            'credits_cost' => $row->creditsCost,
        ]);
        return 'inserted';
    }

    public function isExcluded(string $dedupKey): bool
    {
        $ds = new RowDataStore();
        $hits = $ds->find(['job' => $this->job, 'dedup_key' => $dedupKey, 'status' => 'excluded'], 1);
        return count($hits) > 0;
    }

    public function exists(string $dedupKey): bool
    {
        $hits = (new RowDataStore())->find(['job' => $this->job, 'dedup_key' => $dedupKey], 1);
        return count($hits) > 0;
    }

    public function countForRun(int $runId): int
    {
        return count((new RowDataStore())->find(['job' => $this->job, 'run_id' => $runId]));
    }
}
