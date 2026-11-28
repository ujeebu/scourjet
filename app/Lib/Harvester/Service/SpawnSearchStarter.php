<?php
namespace App\Lib\Harvester\Service;

/** Runs planning in a detached `bin/scourjet-plan.php <datasetId> <storageDir>` worker. */
final class SpawnSearchStarter implements SearchStarter
{
    public function __construct(
        private readonly string $binPath,
        private readonly string $storageDir,
        private readonly array $env = [],
    ) {}

    public function dispatch(string $datasetId): void
    {
        DetachedProcess::spawn($this->binPath, [$datasetId, $this->storageDir], $this->storageDir . '/' . $datasetId . '.plan.log', $this->env);
    }
}
