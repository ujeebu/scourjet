<?php
namespace App\Lib\Harvester\Store;

final class ArrayRunRecorder implements RunRecorder
{
    /** @var array<string,mixed> */ public array $run = [];
    /** @var list<array<string,mixed>> */ public array $iterations = [];
    private int $nextId = 1;

    public function startRun(string $job, array $plan): int
    {
        $id = $this->nextId++;
        $this->run = ['id' => $id, 'job' => $job, 'plan' => $plan, 'stop_reason' => null];
        return $id;
    }

    public function recordIteration(int $runId, int $n, int $newRows, int $totalRows, int $creditsIter, int $creditsCumulative, string $notes = ''): void
    {
        $this->iterations[] = compact('runId', 'n', 'newRows', 'totalRows', 'creditsIter', 'creditsCumulative', 'notes');
    }

    public function finishRun(int $runId, int $totalRows, int $totalCredits, string $stopReason): void
    {
        $this->run['total_rows'] = $totalRows;
        $this->run['total_credits'] = $totalCredits;
        $this->run['stop_reason'] = $stopReason;
    }
}
