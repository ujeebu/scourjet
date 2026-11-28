<?php
namespace App\Lib\Harvester\Store;

interface RunRecorder
{
    /** @param array<string,mixed> $plan */
    public function startRun(string $job, array $plan): int;
    public function recordIteration(int $runId, int $n, int $newRows, int $totalRows, int $creditsIter, int $creditsCumulative, string $notes = ''): void;
    public function finishRun(int $runId, int $totalRows, int $totalCredits, string $stopReason): void;
}
