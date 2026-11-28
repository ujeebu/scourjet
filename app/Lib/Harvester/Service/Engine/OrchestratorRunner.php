<?php
namespace App\Lib\Harvester\Service\Engine;

use App\Lib\Harvester\Plan;
use App\Lib\Harvester\RunSummary;

/**
 * Structural interface satisfied by CampaignOrchestrator.
 * Extracted so the buildOrchestrator seam in EngineRunExecutor can be overridden
 * in tests with a lightweight fake (CampaignOrchestrator is final and cannot be subclassed).
 */
interface OrchestratorRunner
{
    public function onActivity(callable $cb): void;

    public function onIteration(callable $cb): void;

    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary;
}
