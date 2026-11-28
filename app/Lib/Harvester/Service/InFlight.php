<?php
namespace App\Lib\Harvester\Service;

/**
 * One change to a search at a time, from its page (docs/ui/in-flight-actions.md). A request that changes a search (a message of
 * the command center, a line of the plan card, Proceed, a Setup group, a column...) takes the search's hold for as long as it
 * runs (take); it is refused, with the reason said to the person, while the search is planning (its state, read under the search
 * lock) or while another request holds it. The page holds the same controls back while it waits (sj.js sjHold); this is the
 * rule when the page is bypassed (two tabs, a double request). Reads, marks, Stop, a notice's OK and Share never take it.
 *
 * The hold is a lock file per search beside its search lock (SearchLoop::inFlightFile), held with flock for the request's length:
 * a process that dies frees it, so it is never stuck. It says what holds it (a message or a change), for the reason. Without a
 * search loop (no lock directory: tools, some tests) only the planning is checked.
 */
final class InFlight
{
    public const PLANNING = "The plan is being made. Try again when it's ready.";
    public const MESSAGE = 'Your last message is still being answered. Try again when the answer is in.';
    public const CHANGE = 'Another change to this search is still being saved. Try again in a moment.';

    /** What takes the hold: a message of the command center (its answer may take a while), or any other change. */
    public const KIND_MESSAGE = 'message';
    public const KIND_CHANGE = 'change';

    /** The search page's ?err= code of each reason (DatasetErrors says it back). */
    private const CODES = ['busy_planning' => self::PLANNING, 'busy_message' => self::MESSAGE, 'busy_change' => self::CHANGE];

    public function __construct(private readonly RunService $svc) {}

    /**
     * The hold of $datasetId for a request of $kind, or null when it can't be had, $why then saying why (one of the reasons
     * above). Release it when the request is done (InFlightHold::release; its destructor does too).
     */
    public function take(string $datasetId, string $kind, string &$why = ''): ?InFlightHold
    {
        $loop = $this->svc->searchLoop();
        $hold = InFlightHold::none();
        if ($loop !== null) {
            $held = '';
            $hold = InFlightHold::take($loop->inFlightFile($datasetId), $kind, $held);
            if ($hold === null) {
                $why = $held === self::KIND_MESSAGE ? self::MESSAGE : self::CHANGE;
                return null;
            }
        }
        if ($this->planning($datasetId)) {
            $hold->release();
            $why = self::PLANNING;
            return null;
        }
        return $hold;
    }

    /**
     * Whether $datasetId is planning now: its state says so, read under the search lock (a planner holds the planning until it
     * begins the search or fails, PlanWorkflow). A planning whose worker died is reaped first (RunService::reapStaleRuns), so
     * a dead planner never holds the search's changes back.
     */
    public function planning(string $datasetId): bool
    {
        $status = fn(): string => (string) (SearchLoop::withLockOf($this->svc->searchLoop(), $datasetId,
            fn(): array => (array) $this->svc->getDataset($datasetId)->search)['status'] ?? '');
        if ($status() !== 'planning') { return false; }
        try {
            $this->svc->reapStaleRuns($datasetId);
        } catch (\Throwable $e) {
            error_log('SJ in flight: reaping ' . $datasetId . ': ' . $e->getMessage());
        }
        return $status() === 'planning';
    }

    /** The search page's ?err= code for a reason above ('' for any other). */
    public static function code(string $why): string
    {
        return (string) (array_search($why, self::CODES, true) ?: '');
    }

    /** The reason a ?err= code says, '' when it is not one of these. */
    public static function said(string $code): string
    {
        return self::CODES[$code] ?? '';
    }
}
