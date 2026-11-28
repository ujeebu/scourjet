<?php
namespace App\Lib\Harvester\Service\Pass;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{CostEntry, Run, RunEvent, RunStage, RunStatus};
use App\Lib\Harvester\Repository\{CancellationStore, CostRepository, RunEventRepository, RunRepository};

/**
 * A pass's events as the engine reports them: each is persisted with its credits, and every
 * event that carries credits becomes a cost line. A cancel is seen here, before the next event
 * is persisted, and at each halt check: the run is halted at once (saved as Halted, cancelled)
 * and nothing more is recorded; the engine stops cooperatively (see halted()).
 */
final class PassEventLog
{
    /** Credits the persisted events carried (the pass's spend as it accrued). */
    private float $spent = 0.0;
    private bool $halted = false;

    public function __construct(
        private Run $run,
        private readonly RunRepository $runs,
        private readonly RunEventRepository $runEvents,
        private readonly ?CancellationStore $cancellation = null,
        private readonly ?CostRepository $costs = null,
    ) {}

    /** The engine's event hook. */
    public function record(RunStage $stage, string $type, string $message, float $credits, array $metrics): void
    {
        // A cancel halts the run: onRow then answers 'halted' and the halt probe stops the engine
        // before its next page or chunk; a network call already in flight still finishes.
        if ($this->halted()) {
            return;
        }

        $this->runEvents->append(new RunEvent(
            id: bin2hex(random_bytes(8)),
            runId: $this->run->id,
            seq: $this->runEvents->nextSeq($this->run->id),
            ts: gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            stage: $stage,
            type: $type,
            message: $message,
            credits: $credits,
            metrics: $metrics,
        ));
        $this->spent += $credits;
        if ($credits > 0.0) {
            $this->cost((string) ($metrics['provider'] ?? 'engine'), $stage->value . ':' . $type, $credits);
        }
    }

    /**
     * The executor's final tally is authoritative: credits spent after the last event (e.g. reads
     * with no event after them) become one closing cost line, so the Usage page, the run
     * summary, the search totals and the approval threshold agree.
     */
    public function closeAt(float $tally): void
    {
        if ($tally > $this->spent) {
            $this->cost('engine', 'discover:final', $tally - $this->spent);
            $this->spent = $tally;
        }
    }

    /**
     * True once a cancel halted the run: asked of the cancellation itself each time (the engine's halt probe between pages
     * and chunks, the AI calls' gate), not only at the next event, so nothing new starts after a stop.
     */
    public function halted(): bool
    {
        if (!$this->halted && $this->cancellation !== null && $this->cancellation->isCancelled($this->run->id)) {
            $this->halted = true;
            // The canceller has usually marked the run halted already, and may have written its record since (a stopped
            // pass's bill): that run is kept as it is, never saved over with this worker's older copy.
            $current = $this->runs->find($this->run->id);
            if ($current !== null && $current->status !== RunStatus::Running && $current->status !== RunStatus::Queued) {
                $this->run = $current;
            } else {
                $this->run = $this->run->with(['status' => RunStatus::Halted, 'haltReason' => 'cancelled', 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]);
                $this->runs->save($this->run);
            }
        }
        return $this->halted;
    }

    /** The run as it now stands (halted once a cancel was seen). */
    public function run(): Run { return $this->run; }

    public function spent(): float { return $this->spent; }

    private function cost(string $provider, string $op, float $credits): void
    {
        $this->costs?->record(new CostEntry(
            id:        bin2hex(random_bytes(8)),
            datasetId: $this->run->datasetId,
            runId:     $this->run->id,
            provider:  $provider,
            op:        $op,
            credits:   $credits,
            ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
        ));
    }
}
