<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, Run, RunStatus};
use App\Lib\Harvester\Repository\RunRepository;

/**
 * Writes a change to a search's plan that was read and checked already (PlanChange, through RunService::applyChange): the
 * search's fields and a new version of its plan, kept for the plan card (AppliedChange). Never while a run of the search goes
 * on (goingOn(): queued or running, or still in its pass end, whose cuts and self-check read the search): such a change is
 * not offered until that run has ended, and then it is read against the plan as it is (PlanChange's basis).
 */
final class PlanChangeWriter
{
    public function __construct(
        private readonly DatasetRecords $records,
        private readonly PlanWorkflow $plans,
        private readonly RunRepository $runs,
        /** Whose liveness says a pass is still in its pass end (RunCoordinator::passEndFoldable, the injected one). */
        private readonly RunCoordinator $coordinator,
    ) {}

    /**
     * The run of the search that goes on, or null: one queued or running, one whose end's filters have not run yet (a Pause or
     * Stop hands them to a process of their own), or one whose own process is still in its pass end.
     */
    public function goingOn(string $datasetId): ?Run
    {
        foreach ($this->runs->forDataset($datasetId) as $r) {
            if (in_array($r->status, [RunStatus::Running, RunStatus::Queued], true) || RunCoordinator::pendingFilters($r) || !$this->coordinator->passEndFoldable($r)) {
                return $r;
            }
        }
        return null;
    }

    /**
     * $patch on the search and $body as a new version of its approved plan (none when neither changes anything), the change
     * kept for the plan card with $changes from plan $fromPlan for the next run. Refused while a run goes on (RunGoesOn, nothing
     * written: one may have started since the caller asked).
     * @param array<string, mixed> $body @param array<string, mixed> $patch @param list<array<string, mixed>> $changes
     */
    public function make(string $datasetId, array $body, array $patch, array $changes, string $fromPlan): PlanVersion
    {
        if (($run = $this->goingOn($datasetId)) !== null) { throw new RunGoesOn($run->cycle); }
        $plan = $this->plans->approvedPlan($datasetId) ?? throw new \RuntimeException("No approved plan to change for {$datasetId}");
        if ($patch !== []) { $this->records->update($datasetId, $patch); }
        $new = $patch !== [] || $body !== $plan->body ? $this->plans->reviseForChange($datasetId, $body, 'change') : $plan;
        $run = AppliedChange::nextRun($this->runs->forDataset($datasetId));
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => AppliedChange::kept($d->stats, $fromPlan, $new->id, $run, $changes)]);
        return $new;
    }
}
