<?php
namespace App\Lib\Harvester\Service;

/** Production: the pass's end-of-pass filters in a detached bin/scourjet-pass-end.php process. */
final class SpawnPassEndDispatcher implements PassEndDispatcher
{
    /** @param array<string, string> $env */
    public function __construct(
        private readonly string $binPath,
        private readonly string $storageDir,
        private readonly array $env = [],
    ) {}

    public function dispatch(string $runId): void
    {
        DetachedProcess::spawn($this->binPath, [$runId, $this->storageDir], $this->storageDir . '/' . $runId . '.pass-end.log', $this->env);
    }
}
