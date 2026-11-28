<?php
namespace App\Lib\Harvester\Repository;

interface CancellationStore
{
    public function isCancelled(string $runId): bool;
    public function cancel(string $runId): void;
    public function clear(string $runId): void;
}
