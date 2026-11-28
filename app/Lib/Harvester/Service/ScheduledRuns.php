<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\RunStatus;

/**
 * The scheduler's per-dataset step (bin/scourjet-scheduler.php): start the dataset's search if
 * its schedule is due. The pass runs inside the search state machine (SearchLoop::start: Find
 * more on a finished search, else a fresh one), so caps, pause, continuation and the workbook
 * stream all apply. A search that is planning, running, paused or waiting for the user is left
 * alone — the schedule never overrides the user's decision or stacks a second pass.
 *
 * With the parked refresh_core on, the repeat is a refresh session (Refresh\RefreshSessions), and the Go scheduler fires
 * the schedules (go/internal/schedule): it decides when a slot is due and calls startNow() through
 * bin/scourjet-refresh.php with its occurrence id (Refresh\RefreshScheduling::start, once per occurrence).
 */
final class ScheduledRuns
{
    public function __construct(
        private readonly RunService $svc,
        private readonly ScheduleEvaluator $evaluator = new ScheduleEvaluator(),
    ) {}

    /** @return 'started'|'disabled'|'not_due'|'active'|'busy'|'llm_budget' */
    public function startIfDue(string $datasetId, \DateTimeImmutable $now): string
    {
        return $this->startWhen($datasetId, $now, null);
    }

    /**
     * Start the dataset's scheduled repeat now, its slot due as the caller (the Go scheduler) decided: everything but the
     * slot is checked as startIfDue checks it (the schedule on, no search active or waiting for the person, the AI budget).
     *
     * @return 'started'|'disabled'|'active'|'busy'|'llm_budget'
     */
    public function startNow(string $datasetId, ?string $occurrence = null): string
    {
        return $this->startWhen($datasetId, null, $occurrence);
    }

    /** @return 'started'|'disabled'|'not_due'|'active'|'busy'|'llm_budget' */
    private function startWhen(string $datasetId, ?\DateTimeImmutable $now, ?string $occurrence): string
    {
        $ds = $this->svc->getDataset($datasetId);
        $schedule = $ds->schedule ?? [];
        if (empty($schedule['enabled'])) {
            return 'disabled';
        }

        $this->svc->reapStaleRuns($datasetId);
        $runs = $this->svc->runs($datasetId);   // newest first
        foreach ($runs as $r) {
            if (in_array($r->status, [RunStatus::Running, RunStatus::Queued], true)) {
                return 'active';
            }
        }
        $status = $this->svc->getDataset($datasetId)->search['status'] ?? null;
        if (in_array($status, ['planning', 'running', 'paused', 'waiting'], true)) {
            return 'busy';
        }
        if ($now !== null) {
            // Latest run's start time = the "last fired" signal (manual OR scheduled).
            usort($runs, static fn($a, $b) => strcmp($b->startedAt ?? '', $a->startedAt ?? ''));
            if (!$this->evaluator->isDue($schedule, ($runs[0] ?? null)?->startedAt, $now)) {
                return 'not_due';
            }
        }
        if ($this->svc->llmBudget()?->reason($datasetId) !== null) {
            return 'llm_budget';
        }

        $loop = $this->svc->searchLoop();
        // A scheduled repeat exists to find changes: it reads pages fresh (SearchState::$freshReads).
        $loop !== null ? $loop->start($datasetId, true, $occurrence) : $this->svc->startRun($datasetId);
        return 'started';
    }
}
