<?php
namespace App\Lib\Harvester\Store;

use App\DataStores\FeedbackDataStore;

final class FeedbackStore
{
    public function __construct(private readonly string $job) {}

    /** @param list<array{row_id:?string,verdict:string,reason:string}> $items */
    public function recordMany(array $items, ?int $runId = null): int
    {
        $ds = new FeedbackDataStore();
        $n = 0;
        foreach ($items as $it) {
            $ds->save([
                'job' => $this->job, 'run_id' => $runId,
                'row_id' => isset($it['row_id']) ? (int) $it['row_id'] : null,
                'verdict' => $it['verdict'], 'reason' => $it['reason'] ?? '',
            ]);
            $n++;
        }
        return $n;
    }
}
