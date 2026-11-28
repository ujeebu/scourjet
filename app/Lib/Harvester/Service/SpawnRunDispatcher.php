<?php
namespace App\Lib\Harvester\Service;

/**
 * Starts a pass as its own background process, `php bin/scourjet-run.php <run id> <storage>`, then (PassScope, when
 * SCOURJET_PASS_SCOPE=1) moves it into a systemd scope of its own, so a restart of PHP-FPM does not stop it.
 */
final class SpawnRunDispatcher implements RunDispatcher
{
    /** @param ?PassScope $scope null: this process's (PassScope::shared, from the environment) */
    public function __construct(
        private readonly string $binPath,
        private readonly string $storageDir,
        private readonly array $env = [],
        private readonly ?PassScope $scope = null,
    ) {}

    public function dispatch(string $runId): void
    {
        $pid = DetachedProcess::spawn($this->binPath, [$runId, $this->storageDir], $this->storageDir . '/' . $runId . '.run.log', $this->env);
        ($this->scope ?? PassScope::shared())->adopt($runId, $pid);
    }
}
