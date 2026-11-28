<?php
namespace App\Lib\Harvester\Store;

use App\DataStores\IterationDataStore;
use App\DataStores\RunDataStore;

final class DbRunRecorder implements RunRecorder
{
    public function startRun(string $job, array $plan): int
    {
        return (int) (new RunDataStore())->save([
            'job' => $job, 'plan' => json_encode($plan), 'total_rows' => 0, 'total_credits' => 0,
        ]);
    }

    public function recordIteration(int $runId, int $n, int $newRows, int $totalRows, int $creditsIter, int $creditsCumulative, string $notes = ''): void
    {
        (new IterationDataStore())->save([
            'run_id' => $runId, 'n' => $n, 'new_rows' => $newRows, 'total_rows' => $totalRows,
            'credits_iter' => $creditsIter, 'credits_cumulative' => $creditsCumulative, 'notes' => $notes,
        ]);
    }

    public function finishRun(int $runId, int $totalRows, int $totalCredits, string $stopReason): void
    {
        (new RunDataStore())->save([
            'total_rows' => $totalRows, 'total_credits' => $totalCredits, 'stop_reason' => $stopReason,
        ], 'id = ' . (int) $runId);
    }
}
