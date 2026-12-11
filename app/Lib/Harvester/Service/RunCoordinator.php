<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Attribution\WebsiteHosts;
use App\Lib\Harvester\Domain\{Dataset, Run, RunStage, RunStatus, SearchState};
use App\Lib\Harvester\Entity\EntityIndex;
use App\Lib\Harvester\Knowledge\{HostKnowledge, KnowledgeScope};
use App\Lib\Harvester\Domain\RunEvent;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmLog};
use App\Lib\Harvester\Port\{Scorer, SourceClassifier};
use App\Lib\Harvester\Repository\{CancellationStore, CostRepository, RunEventRepository, RunRepository};
use App\Lib\Harvester\Service\Engine\DatasetFillStore;
use App\Lib\Harvester\Service\Pass\{GenericKeys, PassEnd, PassEventLog, PassFinalizer, PassRowWriter};
use App\Lib\Harvester\Service\Spend\LimitCredits;

/**
 * Runs and their workers: starting a pass (queued for a worker, or executed inline), executing
 * it (events, cost lines, rows merged or inserted, the finalize), failing, cancelling and
 * reaping it, and folding an orphaned pass into its search. Together with SearchLoop it owns the
 * search lock; dataset writes go through DatasetRecords inside it (search, then record), and row
 * writes through Rows, never inside the record lock.
 */
final class RunCoordinator
{
    /** A pass with no sign of life for this long is presumed dead (reapStaleRuns' default idle limit). */
    public const STALE_SECONDS = 600;

    /** Test seam: whether this process is a web request (null: as its SAPI says). */
    private static ?bool $webRequest = null;

    /** Test seam: run as a web request (true), as a worker or a script (false), or as the SAPI says (null). */
    public static function asWebRequest(?bool $web): void { self::$webRequest = $web; }

    /**
     * Whether this process answers a web request (any SAPI but the command line): it never does a pass's end work, its
     * cuts and its fold (the duplicate check over every row, the decision: seconds on a large search), but hands it to a
     * process of its own (the pass-end worker) when it has one, and answers at once (prod 2026-12-10: a Details tab took
     * 15 s folding a pass). A worker, the scheduler and the scripts fold inline.
     */
    public static function inWebRequest(): bool
    {
        return self::$webRequest ?? PHP_SAPI !== 'cli';
    }

    /** True when a pass's end work found by this process goes to a process of its own (a web request that can start one). */
    private function handsOff(): bool
    {
        return $this->passEnds !== null && self::inWebRequest();
    }

    private readonly PassFinalizer $finalizer;

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly PlanWorkflow $plans,
        private readonly ReviewWorkflow $review,
        private readonly RunJournal $journal,
        private readonly BudgetLedger $ledger,
        private readonly FrontierService $frontiers,
        private readonly PageCacheService $pageCaches,
        HostKnowledge|KnowledgeScope $hostKnowledge,
        private readonly RunRepository $runs,
        private readonly RunEventRepository $runEvents,
        private readonly ?RunExecutor $executor = null,
        private readonly ?RunDispatcher $dispatcher = null,
        private readonly ?CancellationStore $cancellation = null,
        private readonly ?CostRepository $costRepo = null,
        private readonly ?Scorer $scorer = null,
        private readonly ?SourceClassifier $classifier = null,
        private readonly ?\App\Lib\Notify\NotificationService $notifier = null,
        private readonly ?SearchLoop $searchLoop = null,
        private readonly ?RelevanceCuts $relevance = null,
        private readonly ?SelfCheck $selfCheck = null,
        /** The runs' recordings (llm.record); null: none */
        private readonly ?LlmLog $llmLog = null,
        /** The marks of each workspace: their examples go to the reading and judging prompts. */
        private readonly ?\App\Lib\Harvester\Feedback\LabelStore $labels = null,
        /** The spend guards of searches with an allowance (a pass of one runs under its guard); null: none. */
        private readonly ?\App\Lib\Harvester\Money\SearchMoney $money = null,
        /** Each pass's AI dollars after each call, for a stop from another process to bill from; null: its events only. */
        private readonly ?\App\Lib\Harvester\Service\Pass\PassAiTally $aiTally = null,
        /** Runs a pass's end-of-pass filters in a process of their own (after a Stop or Pause, or an orphan fold); null: in this one. */
        private readonly ?PassEndDispatcher $passEnds = null,
        /** Refresh sessions (the parked refresh_core): a pass of one keeps its tape; null: none. */
        private readonly ?\App\Lib\Harvester\Refresh\RefreshSessions $refresh = null,
        /** Every file of a deleted search on the storage (file-backed); null: only what the repositories delete. */
        private readonly ?Retention\SearchPurge $purge = null,
        /** Called with a search about to be deleted and its runs, once it is stopped (its usage kept: Usage\DeletedSearches). */
        private readonly ?\Closure $beforeDelete = null,
        /** Where Start over keeps a copy of what it deletes before it deletes it (file-backed); null: no copy (in-memory tests). */
        private readonly ?Retention\StartOverCopies $startOverCopies = null,
    ) {
        $this->finalizer = new PassFinalizer($runs, $records, $notifier);
        $this->knowledge = $hostKnowledge instanceof KnowledgeScope ? $hostKnowledge : KnowledgeScope::single($hostKnowledge);
    }

    /** Whose host knowledge a dataset's passes read and write: its workspace's (KnowledgeScope). */
    private readonly KnowledgeScope $knowledge;

    /**
     * Delete a dataset and everything that holds its content, as the privacy notice says ("until you delete the search").
     * Under its search lock: no pass starts meanwhile, and a stopped pass's end-of-pass job, started once the lock is let go,
     * finds its run gone and does nothing. First its search is stopped (the active pass cancelled and its worker killed, its
     * AI billed as any stopped pass's) so nothing keeps spending on a search that no longer exists; then its usage is kept as
     * numbers (beforeDelete) and, hosted, its name is taken out of its charges; then its runs with their logs, rows, marks,
     * steering, frontier, saved pages, recordings, share links and record go, and every other file of it (SearchPurge),
     * its locks once let go. Kept: the workspace knowledge it fed, the content-free planning log, and what billing needs (its
     * cost lines, its spend guards).
     */
    public function deleteDataset(string $id): void
    {
        // Every path below is built from the id: one that could name another folder is no search's.
        if (!Retention\SearchPurge::safeId($id)) { throw new \InvalidArgumentException('Not a search id.'); }
        // What the search waited on (a plan to approve, a go-ahead) ends as deleted, not as the stop below.
        $this->records->deleting($id);
        SearchLoop::withLockOf($this->searchLoop, $id, function () use ($id): void {
            $stopped = [];   // the runs active when it was deleted: their stop flags stay (a worker that outlives its kill sees them)
            try {
                if ($this->searchLoop !== null && $this->records->searchState($id) !== null) {
                    $this->searchLoop->stop($id);
                }
                foreach ($this->runs->forDataset($id) as $r) {
                    if (in_array($r->status, [RunStatus::Running, RunStatus::Queued], true)) {
                        $this->cancelRun($r->id);   // a legacy run, or one the stop didn't reach
                    }
                }
            } catch (\Throwable $e) {
                error_log('SJ stop before delete failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
            }
            $ds = null;
            try { $ds = $this->records->get($id); } catch (\Throwable) {}
            $runs = $this->runs->forDataset($id);
            foreach ($runs as $r) {
                if ($this->cancellation?->isCancelled($r->id)) { $stopped[] = $r->id; }
            }
            $runIds = array_map(static fn(Run $r): string => $r->id, $runs);
            if ($ds !== null && $this->beforeDelete !== null) {
                try { ($this->beforeDelete)($ds, $runs); } catch (\Throwable $e) {
                    error_log('SJ keeping the usage of deleted search ' . $id . ' failed: ' . $e::class . ': ' . $e->getMessage());
                }
            }
            \App\Lib\Edition\Extensions::billing()->searchDeleted($id, $runIds);   // hosted: its charges lose its name
            foreach ($runs as $r) {
                $this->runEvents->deleteForRun($r->id);
                if (!in_array($r->id, $stopped, true)) { $this->cancellation?->clear($r->id); }
                $this->runs->delete($r->id);
            }
            $this->runEvents->deleteForRun(PlanningLog::runId($id));
            $this->runEvents->deleteForRun(AssistLog::runId($id));
            $this->rows->deleteAll($id);
            try { $this->labels?->forgetDatasets($ds?->workspaceId, [$id]); } catch (\Throwable $e) {
                error_log('SJ the marks of deleted search ' . $id . ' could not be removed: ' . $e->getMessage());
            }
            $this->frontiers->delete($id);
            $this->pageCaches->clearPageCache($id);
            $this->llmLog?->clear($id);   // its recorded runs go with it
            $this->records->delete($id);
            $this->purge?->purge($id, false, $runIds, $ds?->workspaceId, true, true, $stopped);
        });
        // Its locks, now that they are let go.
        $this->purge?->deleteLocks($id);
    }

    /**
     * True when Start over may be offered for this search state: it has a search, and no pass is
     * running or being planned (finished, stopped, paused, waiting for an OK). The active-pass check
     * on the runs themselves is startOver's.
     */
    /** No search running or planning: also none at all (a Start over that died between its wipe and its begin). */
    public static function canStartOver(?SearchState $state): bool
    {
        return $state === null || !in_array($state->status, ['running', 'planning'], true);
    }

    /**
     * Start a search over: what it found and learned is deleted, then its first pass starts as a
     * new search's does (SearchLoop::begin: the saved limits, the approved plan, the hosted checks
     * in launch). Deleted: its rows, its marks (cleared in the workspace's labels) and the steering
     * learned from them, its runs with their events, the messages sent from the command center's
     * prompt (AssistLog), the pass log and totals on the search, its frontier, saved pages and LLM
     * recordings. Kept: the search itself (name, request, columns,
     * plan, limits, schedule, delivery), the cost records already charged, and what later searches
     * share (host knowledge, site recipes and rules: the install's, hosted its workspace's, KnowledgeScope).
     *
     * Under the search lock, so no pass can start in between. Refused (StartOverRefused, nothing
     * deleted) while a pass is running or planning, or when there is no approved plan.
     *
     * What it deletes is kept first (Retention\StartOverCopies: the search's files with its rows, runs
     * and their events, notes and messages, and its lines of the workspace's marks), so a wrong click
     * can be put back by hand: a copy that cannot be made refuses it (no_copy), with nothing deleted.
     */
    public function startOver(string $datasetId, string $user = 'local'): SearchState
    {
        $loop = $this->searchLoop ?? throw new \RuntimeException('Start over needs a search loop.');
        return $loop->withLock($datasetId, function () use ($datasetId, $user, $loop): SearchState {
            $runs = $this->runs->forDataset($datasetId);
            foreach ($runs as $r) {
                if (in_array($r->status, [RunStatus::Running, RunStatus::Queued], true)) {
                    throw new StartOverRefused('running');
                }
            }
            if (!self::canStartOver($this->records->searchState($datasetId))) {
                throw new StartOverRefused('running');
            }
            if ($this->plans->approvedPlan($datasetId) === null) {
                throw new StartOverRefused('no_plan');
            }
            $this->keepCopy($datasetId, 'Start over');

            // A search made over the API keeps its money limits across the start over (its hold, a paid run's no_approvals, and
            // what its spend ceiling leaves after what was spent): read before its state is wiped.
            $carried = $loop->moneyLimitsForNewSession($datasetId);
            foreach ($runs as $r) {
                $this->runEvents->deleteForRun($r->id);
                $this->cancellation?->clear($r->id);
                $this->runs->delete($r->id);
            }
            $this->runEvents->deleteForRun(AssistLog::PREFIX . $datasetId);   // the messages sent from the prompt go with the history
            $this->rows->deleteAll($datasetId);
            $this->review->forgetMarks($datasetId, $user);
            $this->frontiers->resetFrontier($datasetId);
            $this->pageCaches->clearPageCache($datasetId);
            $this->llmLog?->clear($datasetId);
            // The totals start from nothing; the row rev stays (it only ever goes up: the stream's cursor). The planning charged
            // stays on record (stats.planning_ai: its cost lines stay too), and an old record's drafting AI not charged yet stays:
            // the next pass is charged it.
            $rev = $this->rows->rowRev($datasetId);
            $stats = $this->records->get($datasetId)->stats;
            $p = $stats['planning'] ?? null;
            $this->records->update($datasetId, ['search' => [], 'stats' => ['rows' => 0, 'avgQuality' => 0, 'credits' => 0, 'rev' => $rev]
                + (is_array($p) && !isset($p['pass']) ? ['planning' => $p] : [])
                + (is_array($stats['planning_ai'] ?? null) ? ['planning_ai' => $stats['planning_ai']] : [])]);
            return $loop->begin($datasetId, $carried, false, true);   // the person's start: the plan-ready card first (a held one: its decision)
        });
    }

    /**
     * What a wipe is about to delete (Start over, Approve and run with clear_data), kept first in Retention\StartOverCopies,
     * under the search lock as Start over's other steps are; $by names the action in the copy's README. Returns the copy's
     * folder, null when this service keeps none (in-memory tests).
     * @throws StartOverRefused no_copy: the copy could not be made, so the wipe must not run
     */
    public function keepCopy(string $datasetId, string $by): ?string
    {
        if ($this->startOverCopies === null) { return null; }
        return SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $by): string {
            try {
                return $this->startOverCopies->keep($datasetId, $this->records->get($datasetId)->workspaceId, $by);
            } catch (\Throwable $e) {
                error_log('SJ ' . $by . ' of ' . $datasetId . ' refused, its copy could not be kept: ' . $e::class . ': ' . $e->getMessage());
                throw new StartOverRefused('no_copy');
            }
        });
    }

    /**
     * Setup's "Stop and start over with it" for a change saved while a pass runs: under the search's
     * lock, Stop (the pass running now is cancelled and marked halted at once, the search is done),
     * then Start over as the button does (its plan-ready card first). One lock for both, so no pass
     * starts between them; a pass that finished just before is no matter (Stop is a no-op on a done
     * search, and it cancels a next pass already launched). Refused as Start over is (no plan).
     */
    public function stopAndStartOver(string $datasetId, string $user = 'local'): SearchState
    {
        $loop = $this->searchLoop ?? throw new \RuntimeException('Start over needs a search loop.');
        return $loop->withLock($datasetId, function () use ($datasetId, $user, $loop): SearchState {
            if ($this->records->searchState($datasetId) !== null) {
                $loop->stop($datasetId);
            }
            return $this->startOver($datasetId, $user);
        });
    }

    /** The number the dataset's next run takes: one more than its runs' highest (a first look's, 0, aside: the first run is 1). */
    private function nextCycle(string $datasetId): int
    {
        $prior = array_map(static fn(Run $r): int => $r->cycle, $this->runs->forDataset($datasetId));
        return ($prior !== [] ? max($prior) : 0) + 1;
    }

    /**
     * @param string|null $searchId  The SearchState this run is a pass of (stored as summary.search_id);
     *                               null for runs started outside a search (legacy, scheduler).
     * @param list<string>|null $fill A fill-only pass for these fields (stored as summary.fill): the
     *                               rows' own pages are read for them, nothing is discovered.
     */
    public function startRun(string $datasetId, ?string $searchId = null, ?array $fill = null): Run
    {
        if ($this->executor === null) {
            throw new \RuntimeException('RunService: startRun requires a RunExecutor.');
        }
        // Hosted: a pass that cannot run (no AI key, no php for its worker) is refused here, before
        // a run or a worker exists, and logged (HostedReadiness). Self-hosted: nothing changes.
        if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('a pass of search ' . $datasetId)) {
            throw new \App\Lib\Account\SearchesUnavailable();
        }

        // Require an Approved plan
        $plan = $this->plans->approvedPlan($datasetId);
        if ($plan === null) {
            throw new \RuntimeException("No approved plan found for dataset: {$datasetId}");
        }

        // Advance the cycle each run — a cycle is one execution pass over the dataset
        // (first run = cycle 1; each subsequent run is the next cycle, applying any
        // feedback steering accumulated since the last one). A first look comes before the run: its pass is
        // FirstLook::CYCLE (0), never a run's number of its own ("First look", the run after it run 1).
        $nextCycle = FirstLook::passNow($this->records->get($datasetId), $fill !== null) ? FirstLook::CYCLE : $this->nextCycle($datasetId);

        // A pass of a search with an allowance runs under the search's spend guard, booked to its pass number
        // (the run records it as guard_phase): its AI from the marks' interpretation on, every read and call.
        [$guardPhase, $guardId] = $this->guardPhaseFor($datasetId, $searchId);

        // Keep/cut marks saved since the last pass become steering now, in one interpreter call,
        // recorded with the run it is made for (llm.record). An action of its own, debited apart (AiActions): under the search's
        // guard, in the actions' phase, never in the pass's record (a stopped or reaped pass is billed from that record).
        $runId = bin2hex(random_bytes(8));
        $incomplete = $this->recorded($datasetId, $runId, fn() => $this->underGuard($datasetId, $guardId, $guardPhase !== null ? AiActions::GUARD_PHASE : null,
            fn() => [$this->review->interpretMarksIfChanged($datasetId, $runId), $this->review->noteToSearches($datasetId, $runId)]));

        // Create the Run in Queued state
        $run = new Run(
            id: $runId,
            datasetId: $datasetId,
            planVersionId: $plan->id,
            cycle: $nextCycle,
            status: RunStatus::Queued,
            startedAt: gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            finishedAt: null,
            summary: ($searchId !== null ? ['search_id' => $searchId] : []) + ($fill !== null ? ['fill' => array_values($fill)] : [])
                + ($incomplete ? ['recording_incomplete' => true] : []) + ($guardPhase !== null ? ['guard_phase' => $guardPhase, 'guard_id' => $guardId] : [])
                + $this->keyOfPass($datasetId, $searchId, $guardPhase),
            haltReason: null,
        );
        $this->runs->save($run);
        // What the person's note did to the searches (relation_direction), said in this pass's Activity.
        try {
            $noted = (array) ($this->records->get($datasetId)->stats['note_searches'] ?? []);
            if (($noted['run'] ?? null) === $runId && trim((string) ($noted['said'] ?? '')) !== '') { $this->lateNotice($run, (string) $noted['said']); }
        } catch (\Throwable) {
        }

        // Hosted: the spawned worker inherits no account key (it reads its own run's from the vault).
        if (\App\Lib\Account\Edition::isHosted()) {
            \App\Lib\Edition\ProcessEnv::apply(\App\Lib\Edition\Extensions::keys()->serverEnvironment());
        }

        if ($this->dispatcher !== null) {
            // Async path: hand off to the dispatcher and return the Queued run
            $this->dispatcher->dispatch($run->id);
            return $run;
        }

        // Inline path (Plan-A default): execute synchronously and return the completed run
        $this->executeRun($run->id);
        return $this->journal->getRun($run->id);
    }

    public function executeRun(string $runId): Run
    {
        if ($this->executor === null) {
            throw new \RuntimeException('RunService: executeRun requires a RunExecutor.');
        }
        $executor = $this->executor;

        $run = $this->journal->getRun($runId);
        $datasetId = $run->datasetId;
        $ds = $this->records->get($datasetId);

        // Hosted production: the provider's answer about ScourJet's AI key (one free check an hour,
        // AiKeyCheck). A refused key ends the pass before it reads or spends anything.
        if (($refused = $this->aiKeyRefused()) !== null) {
            \App\Lib\Account\AiRefusal::note($refused);
            $run = $run->with(['status' => RunStatus::Halted, 'haltReason' => 'ai_refused', 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
                'summary' => $run->summary + ['aiRefused' => true]]);
            $this->runs->save($run);
            $this->searchLoop?->afterPass($run);
            return $this->journal->getRun($runId);
        }

        // Load the Approved plan for this dataset
        $plan = $this->plans->approvedPlan($datasetId);
        if ($plan === null) {
            throw new \RuntimeException("No approved plan found for dataset: {$datasetId}");
        }

        // Transition to Running, recording the executing process's PID. The worker runs
        // detached, so cancelRun() needs this to actually signal it — without it, a cancel
        // only flips the status while the process churns on, spending credits unseen.
        $summary = $run->summary;
        $summary['worker_pid'] = function_exists('getmypid') ? (int) getmypid() : 0;
        // The search's first look (FirstLook), as it stands when the pass starts (a look skipped before it started is none): its
        // pass is marked so, its limits the look's (EngineRunExecutor::passBudget), its rows the look's (PassRowWriter).
        $look = FirstLook::passNow($ds, is_array($run->summary['fill'] ?? null));
        if ($look) { $summary[FirstLook::RUN_KEY] = true; }
        // A look skipped before its pass started: its pass is the run's first, numbered as one.
        if (!$look && $run->cycle === FirstLook::CYCLE) { $run = $run->with(['cycle' => $this->nextCycle($run->datasetId)]); }
        // This worker ends the pass and folds it: until it says done, no other process folds it (PassEnd).
        $summary = PassEnd::begin($summary);
        $run = $run->with(['status' => RunStatus::Running, 'summary' => $summary]);
        $this->runs->save($run);

        // The monthly cap is enforced at the engine's meter: the pass may spend only what the
        // month-to-date provider spend leaves, on every paid read (discovery, merges, gap fill,
        // a fill-only pass).
        $monthlyCap = (int) ($ds->budget['max_credits_monthly'] ?? 0);
        $monthLeft = $monthlyCap > 0 ? max(0, (int) floor($monthlyCap - $this->ledger->creditsSpentThisMonth($datasetId))) : null;

        // Every stored row, cut ones included (a cut row still blocks rediscovery), is an entity
        // a new listing may be. A duplicate key the user set merges on its own; a synthesized
        // default one is an ordinary strong key (or ignored when it is just the identity field).
        // First, the stored rows that turned out to be one entity since they were saved are merged
        // (cheap and local; a failure never stops the pass).
        $generic = RunQueries::loadConfig()->entityGenericTokens();
        $rematched = 0;
        $rematchNotice = '';
        try {
            $rematch = (new Rematch($this->rows, $this->records, $generic))->run($datasetId, false);
            $rematched = count($rematch['merges']);
            $rematchNotice = (string) ($rematch['notice'] ?? '');   // the local models did not answer (model_dedupe)
        } catch (\Throwable $e) {
            error_log('SJ rematch failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }
        // The stored values whose data API's terms let them expire (the parked data_api_terms): cleared before the pass reads the
        // rows, unless a later read gave them again (Engine\DataApi\ValueExpiry; a failure never stops the pass).
        if (\App\Lib\Engine\DataApi\ValueExpiry::on()) {
            try {
                \App\Lib\Engine\DataApi\ValueExpiry::sweep($this->rows, $datasetId, Clock::now());
            } catch (\Throwable $e) {
                error_log('SJ value expiry failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
            }
        }
        $stored = $this->rows->rows($datasetId, ['includeCut' => true]);
        $index = EntityIndex::fromRows($stored, $ds->schema, $ds->sources['serp_location'] ?? null, $ds->dedupKey, $ds->dedupKeyUserSet,
            \App\Lib\Harvester\Entity\SearchContext::with($generic, $ds->sources));
        // What the stored websites and the hosts learned to list entries say about each host (Attribution\OwnWebsite's evidence).
        $websites = WebsiteHosts::of($stored, $ds->schema, $this->knowledge->forDataset($ds)->detailHosts());
        $log = new PassEventLog($run, $this->runs, $this->runEvents, $this->cancellation, $this->costRepo);
        $this->startNotes($run, $log);
        $this->droppedReasons($run, $log);
        if ($rematched > 0) {
            $log->record(RunStage::Score, 'progress', $rematched === 1 ? 'Merged 1 duplicate row found among the stored rows' : "Merged {$rematched} duplicate rows found among the stored rows", 0.0, ['rematched' => $rematched]);
        }
        if ($rematchNotice !== '') { $log->record(RunStage::Score, 'notice', $rematchNotice, 0.0, ['models' => 'dedupe']); }
        $writer = new PassRowWriter($this->rows, $ds, $run->cycle, $index, new GenericKeys($this->records, $ds, $index), $log, $this->classifier, $this->scorer, $websites);
        if ($look) { $writer->fromFirstLook($run->id); }
        // The evidence gate (parked evidence_gate): each value checked on the pages this search saved and the records it kept.
        if (\App\Lib\Engine\Evidence\EvidenceGate::on()) {
            $gate = new \App\Lib\Engine\Evidence\EvidenceGate(\App\Lib\Engine\Evidence\EvidencePages::ofCache($this->pageCaches->pageCache($ds)), $ds->schema);
            // Whose each value is, read by a local model where the rules leave it open (parked model_entity_check).
            if (\App\Lib\Engine\Evidence\EntityCheck::on()) { $gate->useEntityCheck(\App\Lib\Engine\Evidence\EntityCheck::forSearch($ds->sources)); }
            $writer->useEvidence($gate);
        }
        // A pass of a search with an allowance: its spend guard (null: none, the pass as it always ran).
        $guardPhase = is_string($run->summary['guard_phase'] ?? null) ? (string) $run->summary['guard_phase'] : null;
        $searchOf = is_string($run->summary['guard_id'] ?? null) ? (string) $run->summary['guard_id'] : null;
        $guard = $guardPhase !== null && $searchOf !== null && $this->money !== null ? $this->money->guard($datasetId, $searchOf) : null;
        if ($executor instanceof EngineRunExecutor) {
            $this->prepareEngine($executor, $run, $ds, $index, $log, $writer, $monthLeft);
            // Its backstop caps from what the guard leaves (never 0); none without a guard.
            $executor->useAllowance($guard?->left(), $guard?->rate());
        }

        // Every LLM call and search answer from here to the self-check, and the state the pass
        // starts from, are recorded for this run (llm.record). Under the pass's spend guard, when it has one:
        // its reads and AI calls, the pass end's AI and the self-check's.
        $incompleteAtStart = !empty($run->summary['recording_incomplete']);
        // (The pass's work is a closure of this scope, so it changes this $run: an arrow function would capture a copy.)
        $takenOver = false;
        $work = function () use (&$run, &$takenOver, $executor, $ds, $plan, $log, $writer, $datasetId, $monthLeft): void {
            // Execute synchronously. LLM spend is a cost however the run ends: a failed run records
            // what it spent before the failure propagates; a cancelled one records it below.
            // Once the pass is stopped or paused, none of its AI calls starts (ActiveHalt): only one in flight finishes.
            $halt = \App\Lib\Harvester\Llm\ActiveHalt::swap(fn(): bool => $log->halted());
            try {
                $result = $executor->execute($ds, $plan, $log->record(...), $writer->write(...));
            } catch (\Throwable $e) {
                if ($executor instanceof ReportsLlmSpend) {
                    // Under the search lock, as the line below: a reaper that took the pass over has billed its AI already.
                    try {
                        SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($executor, $datasetId, $run): void {
                            if (!$this->billedElsewhere($run->id)) { $this->ledger->recordLlmSpend($datasetId, $run->id, $executor->llmCreditsSoFar()); }
                        });
                    } catch (\Throwable $x) {
                        error_log('SJ the AI line of failed pass ' . $run->id . ' was not written: ' . $x::class . ': ' . $x->getMessage());
                    }
                }
                throw $e;
            } finally {
                \App\Lib\Harvester\Llm\ActiveHalt::swap($halt);
            }
            // A pass the person stopped or paused was billed then (billStoppedPass), and one the reaper took over from a worker
            // it presumed dead was billed by it (takeOver): a worker that was not killed and ran on writes nothing of its own
            // over that (no second AI line, no finalize over that record). One step under the search lock, which the stop and
            // the reaper hold while they bill: they come wholly before it or wholly after it.
            $stopped = false;
            SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use (&$run, &$stopped, &$takenOver, $result, $log, $ds, $writer, $monthLeft, $datasetId): void {
                $stopped = $this->billedElsewhere($run->id);
                $takenOver = $stopped && !empty($this->runs->find($run->id)?->summary['deadBilled']);
                if (!$stopped) {
                    $this->ledger->recordLlmSpend($datasetId, $run->id, (float) ($result['llmCredits'] ?? 0.0), (array) ($result['llmParts'] ?? []));
                }
                // Finalize, unless the run was cancelled mid-flight, which already set its state.
                if (!$log->halted() && !$stopped) {
                    $run = $this->finalizer->finish($log->run(), $ds, $result, $log, $writer, $monthLeft);
                } else {
                    $run = $stopped ? $this->journal->getRun($run->id) : $log->run();
                    $this->recordHaltShortfall($datasetId, $run->id, $log->spent(), (float) ($result['credits'] ?? 0.0), $writer->merged, $writer->filled);
                }
            });
            if ($stopped) {
                return;   // stopped and billed: its pass end (which asks the AI) is not run by a worker that outlived its stop
            }

            // The rows a local model reads as one entity (the parked model_dedupe) are merged at the pass end too, before the
            // cuts: the pass's own duplicates never wait for the next pass's start. Local and free; a failure never stops it.
            if (\App\Lib\Harvester\Entity\ModelDuplicates::on()) {
                try {
                    $merged = (new Rematch($this->rows, $this->records, RunQueries::loadConfig()->entityGenericTokens()))->run($datasetId, false);
                    $n = count($merged['merges']);
                    if ($n > 0) { $this->lateNotice($run, $n === 1 ? 'Merged 1 duplicate row at the pass end' : "Merged {$n} duplicate rows at the pass end"); }
                    if (($merged['notice'] ?? '') !== '') { $this->lateNotice($run, (string) $merged['notice']); }
                } catch (\Throwable $e) {
                    error_log('SJ pass-end rematch failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
                }
            }

            // Rows found outside the search's location are cut (a mark, with its reason) and the hosts
            // that gave mostly those are read last from the next pass on. Local work, no credits; a
            // failure never stops the search.
            try {
                // The row-kind net (parked kind_net) asks the AI here, after the pass's own calls: in the pass's AI cap
                // (its meter) and in its AI dollars, its ledger and its bill (passEndAi).
                $cuts = null;
                $run = $this->passEndAi($run, $executor instanceof MetersPassAi ? $executor->passMeter() : null,
                    function () use (&$cuts, $datasetId): void { $cuts = $this->relevance?->apply($datasetId); });
                foreach ((array) ($cuts['range']['notices'] ?? []) as $line) { $this->lateNotice($run, (string) $line); }
                // Why rows were cut for the request's ranges and its place, each time: never a pass that kept none and said nothing.
                if (($line = RelevanceCuts::cutNotice($cuts)) !== '') { $this->lateNotice($run, $line); }
                // The conditions the request requires of every row (parked: condition_columns): what they held back, said plainly.
                if (($line = \App\Lib\Harvester\Validators\RequestConditions::notice($cuts['conditions'] ?? null)) !== '') { $this->lateNotice($run, $line); }
                // The subject's own kind (relation_direction): said apart from the other kinds cut.
                if (($line = RelevanceCuts::subjectNotice($cuts['kind'] ?? null)) !== '') { $this->lateNotice($run, $line); }
                // The request's own qualifiers (kind_qualifier): what was cut for them and what stays unconfirmed, said.
                if (($line = RelevanceCuts::qualifierNotice($cuts['kind'] ?? null)) !== '') { $this->lateNotice($run, $line); }
                // Rows the row-kind net could not check (the pass had spent its AI budget): said, never silent.
                if (($line = RelevanceCuts::uncheckedNotice($cuts['kind'] ?? null)) !== '') { $this->lateNotice($run, $line); }
                // The users or buyers of the request's subject (buyer_sources): the results the pages name so, and those unconfirmed.
                if (($line = RelevanceCuts::evidenceNotice($cuts['evidence'] ?? null)) !== '') { $this->lateNotice($run, $line); }
            } catch (\Throwable $e) {
                error_log('SJ relevance failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
            }
            // What worked for this kind of entity (the hosts its kept, confirmed rows came from), for the next drafts.
            try {
                $ended = $this->records->get($datasetId);
                ProductiveSources::note($this->knowledge->rules($ended->workspaceId), $ended, $this->rows->rows($datasetId, ['includeCut' => true]));
            } catch (\Throwable $e) {
                error_log('SJ productive sources failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
            }
            // What each tool cost and gave this pass, its rows kept and cut at the pass end (the tool knowledge base's
            // learned layer), and the pass's tool trace for the evaluation. Counts only; a failure never stops the search.
            try {
                if (is_array($result['tools'] ?? null)) {
                    $rules = $this->knowledge->rules($ds->workspaceId);
                    $all = $this->rows->rows($datasetId, ['includeCut' => true]);
                    $byTool = \App\Lib\Harvester\Knowledge\ToolOutcomes::note($rules, $result['tools'], $all, $run->cycle);
                    // Which tool found each row kept: a mark or check that finds it wrong later counts against that tool (ToolMarks).
                    \App\Lib\Harvester\Knowledge\ToolMarks::remember($rules, $datasetId, $result['tools'], $all, $run->cycle);
                    \App\Lib\Harvester\Knowledge\ToolTrace::write($rules, [
                        'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'run' => $run->id, 'dataset' => $datasetId, 'cycle' => $run->cycle,
                        'kind' => $result['tools']['kind'] ?? null, 'parked' => \App\Lib\Harvester\Parked::onInEnv(),
                        'tool_policy' => \App\Lib\Harvester\Parked::on('tool_policy'),
                        'stop' => (string) ($result['stopReason'] ?? ''), 'credits' => (float) ($result['credits'] ?? 0), 'llm_usd' => round((float) ($result['llmUsd'] ?? 0), 6),
                        'seconds' => (float) ($result['tools']['seconds'] ?? 0), 'tools' => $byTool, 'policy' => $result['tools']['policy'] ?? null,
                    ] + (isset($result['tools']['crawl']) ? ['crawl' => $result['tools']['crawl']] : []));   // the crawl tool's decisions and jobs (parked crawl_tool), when it did anything
                }
            } catch (\Throwable $e) {
                error_log('SJ tool outcomes failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
            }
            // After a search's first pass (not one the user paused or cancelled): the planner's
            // self-check adjusts the next passes, within the search's caps, before they are decided.
            if (!$log->halted()) {
                try {
                    // Its AI is the pass's to pay (its own ledger line is SelfCheck's): in the run's AI dollars, which its charge reads.
                    $run = $this->passEndAi($run, null, function () use ($run): void { $this->selfCheck?->afterPass($run); }, false);
                } catch (\Throwable $e) {
                    error_log('SJ self-check failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
                }
            }
        };
        // A pass of a refresh session (the parked refresh_core) keeps its tape of what it read and saw (Refresh\RefreshTape).
        $tape = $this->refresh?->tapeFor($ds, $run);
        $tapeBefore = $tape !== null ? \App\Lib\Harvester\Refresh\RefreshTape::swap($tape) : null;
        try {
            $incomplete = $this->recorded($datasetId, $run->id, fn() => $this->underGuard($datasetId, $searchOf, $guardPhase, $work));
        } finally {
            if ($tape !== null) { \App\Lib\Harvester\Refresh\RefreshTape::swap($tapeBefore); }
        }
        if ($incomplete || $incompleteAtStart) {
            $run = $this->recordingIncomplete($run);
        }
        if ($guard !== null && $this->guardRefusals !== []) {
            // What its guard refused, and why; a step that did not fit the allowance ended the pass for it: the search waits for
            // more (SearchLoop rule 9). A request refused for having no price is said apart and changes nothing else.
            $run = $this->journal->getRun($run->id);
            $run = $run->with(['summary' => $run->summary + ['guardRefusals' => $this->guardRefusals] + ($this->guardRefused ? ['allowanceRefused' => true] : [])]);
            $this->runs->save($run);
        }

        // A pass of a search: its pass end is over (PassEnd), so fold it in and decide whether to start the next one. A pass the
        // reaper took over is its to fold (it may still be in that pass's end): this worker outlived it and leaves it.
        $run = $this->passEndDone($run);
        if (!$takenOver) { $this->foldPass($run); }

        return $run;
    }

    /**
     * A pass ended: the look for duplicates among the stored rows first (DuplicateCheck: local and free, a few seconds at
     * most, none when the pass changed no row), so the search's last state says them, then its fold and decision.
     */
    private function foldPass(Run $run): void
    {
        // Said as it starts (StepStarted) and once it is done, on the run's lines: a few seconds on a large search (from
        // DuplicateCheck::SAID_FROM_ROWS rows).
        (new DuplicateCheck($this->rows, $this->records, RunQueries::loadConfig()->entityGenericTokens()))->afterPass($run->datasetId,
            function (int $rows, ?array $found) use ($run): void {
                if ($rows < DuplicateCheck::SAID_FROM_ROWS) { return; }   // a look of a few rows takes no time worth a line
                $n = number_format($rows) . ($rows === 1 ? ' row' : ' rows');
                if ($found === null) { $this->lateNotice($run, 'Checking for duplicates among ' . $n, \App\Lib\Harvester\Campaign\StepStarted::TYPE); return; }
                $pairs = (int) $found['pairs'];
                $this->lateNotice($run, 'Checked ' . $n . ' for duplicates: ' . ($pairs === 0 ? 'none found' : $pairs . ($pairs === 1 ? ' pair may be duplicates' : ' pairs may be duplicates'))
                    . ($found['complete'] ? '' : ', stopped at its time limit'), 'progress');
            });
        $this->searchLoop?->afterPass($run);
    }

    /** This process's pass end of $runId is alive: its mark's time is now (only a mark this process holds). */
    private function touchPassEnd(string $runId): void
    {
        $run = $this->runs->find($runId);
        $mark = $run?->summary[PassEnd::KEY] ?? null;
        if ($run === null || !is_array($mark) || !empty($mark['done']) || (int) ($mark['pid'] ?? 0) !== (function_exists('getmypid') ? (int) getmypid() : 0)) { return; }
        $this->runs->save($run->with(['summary' => PassEnd::begin($run->summary)]));
    }

    /** How many times a pass's end-of-pass filters are run before they are given up (each run skips the rows done before). */
    public const PASS_END_ATTEMPTS = 3;

    /** The run's end-of-pass filters were handed to a process of their own and are not done yet. */
    public static function pendingFilters(Run $run): bool
    {
        return is_array($run->summary['endFilters'] ?? null) && ($run->summary['endFilters']['state'] ?? '') === 'pending';
    }

    /**
     * The pass's end-of-pass filters go to a process of their own ($kind stop: a Stop or Pause folded it and debited what it
     * used; orphan: its own process died in its pass end, and it is folded after them). Its mark has no owner until that
     * process takes it (pid 0: run again if none does within the idle limit). The run, saved; one already pending as it is.
     * $reaped: a pass the reaper took over in a web request, whose pass end does the rest of the reaper's work there too
     * (its rows' count, its key entry: reapStaleRuns).
     */
    public function beginPassEndJob(Run $run, string $kind, bool $reaped = false): Run
    {
        $r = $this->runs->find($run->id) ?? $run;
        if (self::pendingFilters($r)) { return $r; }
        $s = $r->summary;
        $s['endFilters'] = ['state' => 'pending', 'kind' => $kind, 'attempts' => 0, 'billed_usd' => (float) ($s['llmUsd'] ?? 0.0), 'debited_usd' => 0.0, 'debits_usd' => []]
            + ($reaped ? ['reaped' => true] : []);
        $s[PassEnd::KEY] = ['pid' => 0, 'at' => Clock::now()];
        $r = $r->with(['summary' => $s]);
        $this->runs->save($r);
        return $r;
    }

    /** This service runs end-of-pass filters in full: it hands them to a process of their own, or has every check they need. */
    public function canRunPassEnds(): bool
    {
        return $this->passEnds !== null || $this->relevance === null || $this->relevance->canCheckKinds();
    }

    /** The pass's pending end-of-pass filters, run by their dispatcher (a process of their own), else here now. */
    public function dispatchPassEnd(string $runId): void
    {
        if ($this->passEnds === null) { $this->runPassEndJob($runId); return; }
        try {
            $this->passEnds->dispatch($runId);
        } catch (\Throwable $e) {
            // Never fails the stop: a pass end nobody takes is run again once it is past the idle limit.
            error_log('SJ pass end: starting the filters of pass ' . $runId . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * Pending end-of-pass filters whose process is gone (or never started) and past the idle limit: run again, once (its
     * mark has no owner again until the new process takes it).
     */
    public function retryPassEnd(Run $run): void
    {
        if (!$this->canRunPassEnds()) { return; }   // a service with no AI (the billing script): one that has it runs them
        $again = SearchLoop::withLockOf($this->searchLoop, $run->datasetId, function () use ($run): bool {
            $r = $this->runs->find($run->id);
            if ($r === null || !self::pendingFilters($r) || !$this->passEndFoldable($r)) { return false; }
            $this->runs->save($r->with(['summary' => array_replace($r->summary, [PassEnd::KEY => ['pid' => 0, 'at' => Clock::now()]])]));
            return true;
        });
        if ($again) {
            error_log('SJ pass end: the filters of pass ' . $run->id . ' had no process for ' . self::STALE_SECONDS . 's: run again');
            $this->dispatchPassEnd($run->id);
        }
    }

    /**
     * A pass's end-of-pass filters, in this process (bin/scourjet-pass-end.php, or inline): it takes the pass's mark (unless a
     * live process holds it), settles at their worst the reservations a gone process left on the pass's guard, and runs the
     * filters (RelevanceCuts: range, conditions, location, row limit, the row-kind net, which skips rows it checked before)
     * under the pass's guard, their AI in its AI dollars and its ledger, the mark renewed at each call. Then:
     * - kind stop (the pass was folded and debited by the Stop or Pause): their AI is debited apart
     *   (HostedPassBilling::settleFilters), the key entry settles from the guard (their AI in it), and the pass end is done;
     * - kind orphan: the AI its dead process used is billed, the pass end is done and the pass folded (afterPass: its debit,
     *   its key, its decision).
     * Given up after PASS_END_ATTEMPTS runs (an alert): the pass settles as it is.
     */
    public function runPassEndJob(string $runId): void
    {
        $first = $this->runs->find($runId);
        if ($first === null || !self::pendingFilters($first)) { return; }
        if ($this->relevance !== null && !$this->relevance->canCheckKinds()) {
            // Never run without the kind check they need (and marked done with no row checked): left pending for a process
            // that has the AI (bin/scourjet-pass-end.php, the web's, the scheduler's), which runs them once this one is gone.
            error_log('SJ pass end: the filters of pass ' . $runId . ' need the row-kind check and this process has no AI: left for one that has');
            return;
        }
        $datasetId = $first->datasetId;
        $me = function_exists('getmypid') ? (int) getmypid() : 0;
        $run = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($runId, $me): ?Run {
            $r = $this->runs->find($runId);
            if ($r === null || !self::pendingFilters($r)) { return null; }
            $pid = (int) ($r->summary[PassEnd::KEY]['pid'] ?? 0);
            if ($pid > 0 && $pid !== $me && !$this->passEndFoldable($r)) { return null; }   // a live process runs them
            $job = $r->summary['endFilters'];
            $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
            $r = $r->with(['summary' => array_replace(PassEnd::begin($r->summary), ['endFilters' => $job])]);
            $this->runs->save($r);
            return $r;
        });
        if ($run === null) { return; }
        $job = $run->summary['endFilters'];
        $kind = (string) ($job['kind'] ?? 'stop');
        $this->settleDeadWorker($run);
        if ($kind === 'orphan') { $run = SearchLoop::withLockOf($this->searchLoop, $datasetId, fn(): Run => $this->billWorkerAi($run)); }
        // Reaped in a web request (reapStaleRuns): its rows' count first, as the reaper does it.
        if (!empty($job['reaped'])) { $this->records->reconcileRowStats($datasetId); }
        if ((int) $job['attempts'] <= self::PASS_END_ATTEMPTS) {
            // Not the pass's worker: the worker's halt (in a test, the same process) never stops these calls.
            $halt = \App\Lib\Harvester\Llm\ActiveHalt::swap(null);
            $cuts = null;
            // (Made out here: an arrow function would hold its own copy of $cuts.)
            $collect = function () use (&$cuts, $datasetId): void { $cuts = $this->passEndCuts($datasetId); };
            try {
                $run = $this->underGuard($datasetId, self::guardIdOf($run), self::guardPhaseOf($run),
                    fn(): Run => $this->passEndAi($run, null, $collect));
            } finally {
                \App\Lib\Harvester\Llm\ActiveHalt::swap($halt);
            }
            // The row-kind check's calls failed (the provider down, a timeout, a refusal): its rows are unchecked, so the
            // filters stay pending, their mark without an owner, and run again past the idle limit, the rows checked since
            // skipped; given up, with an alert, once they failed in PASS_END_ATTEMPTS runs.
            $failed = (int) ($cuts['kind']['failed'] ?? 0);
            if ($failed > 0 && (int) $job['attempts'] < self::PASS_END_ATTEMPTS) {
                SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($runId): void {
                    $r = $this->journal->getRun($runId);
                    $this->runs->save($r->with(['summary' => array_replace($r->summary, [PassEnd::KEY => ['pid' => 0, 'at' => Clock::now()]])]));
                });
                error_log('SJ pass end: the row-kind check of pass ' . $runId . ' failed (' . $failed . ' call(s)): its filters run again');
                return;
            }
            if ($failed > 0) {
                error_log('SJ ALERT pass end: the row-kind check of pass ' . $runId . ' failed in ' . self::PASS_END_ATTEMPTS . ' runs; the rows it did not check are left as they are');
            }
        } else {
            error_log('SJ ALERT pass end: the filters of pass ' . $runId . ' did not finish in ' . self::PASS_END_ATTEMPTS . ' runs; its rows are left as they are');
        }
        if ($kind === 'orphan') {
            if (!empty($job['reaped'])) { $this->reapKeyEntry($this->journal->getRun($runId)); }
            $run = $this->passEndDone($this->filtersDone($runId, false));
            $this->foldPass($run);
            // Its fold debited the pass under its own id, unless a Stop that died had already: what that debit does not hold.
            SearchLoop::withLockOf($this->searchLoop, $datasetId, fn() => $this->debitRemainder($datasetId, $runId));
            return;
        }
        $run = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($runId, $datasetId): Run {
            $debit = $this->debitRemainder($datasetId, $runId);
            $run = $this->journal->getRun($runId);
            // Its key books the whole pass now, the filters' AI in its guard's record.
            $this->searchLoop?->settleKeyEntryOf($datasetId, $run, $debit);
            return $this->passEndDone($this->filtersDone($runId, true));
        });
        // A folded pass: its search's summary again (a done one), the rows the filters cut out of it.
        $this->foldPass($run);
    }

    /**
     * Hosted: what the pass's AI and its planning come to beyond everything already recorded under its debit ids, debited
     * under a new one (HostedPassBilling::settleRemainder), and counted on its end-of-pass filters: their sum (debited_usd)
     * and each debit's own dollars (debits_usd), as each is rounded up on its own. Its id, or null.
     */
    private function debitRemainder(string $datasetId, string $runId): ?string
    {
        $run = $this->journal->getRun($runId);
        $debit = \App\Lib\Edition\Extensions::billing()->settleRemainder($this->records->get($datasetId), $run);
        if ($debit === null) { return null; }
        $job = (array) ($run->summary['endFilters'] ?? []);
        $job['debited_usd'] = (float) ($job['debited_usd'] ?? 0.0) + $debit[1];
        $job['debits_usd'] = [...(array) ($job['debits_usd'] ?? []), $debit[1]];
        $this->runs->save($run->with(['summary' => array_replace($run->summary, ['endFilters' => $job])]));
        return $debit[0];
    }

    /** The run's end-of-pass filters are done (and, for a stopped pass, its stopCuts), saved. */
    private function filtersDone(string $runId, bool $stopped): Run
    {
        $run = $this->journal->getRun($runId);
        $job = (array) ($run->summary['endFilters'] ?? []);
        $job['state'] = 'done';
        $run = $run->with(['summary' => array_replace($run->summary, ['endFilters' => $job] + ($stopped ? ['stopCuts' => true] : []))]);
        $this->runs->save($run);
        return $run;
    }

    /**
     * A pass ended without its fold whose own process is done with it or long gone (PassEnd::foldable): folded now, unless
     * its pass end never finished (its mark not done: its process died in it, or before it), whose filters then run first in
     * a process of their own, as failRun's and the reaper's do (runPassEndJob, kind orphan), and it is folded after them.
     */
    public function foldOrphan(Run $run): void
    {
        $mark = $run->summary[PassEnd::KEY] ?? null;
        if (is_array($mark) && empty($mark['done'])) {
            // Begun here (not by another read at the same moment): its process is started once.
            $begun = SearchLoop::withLockOf($this->searchLoop, $run->datasetId,
                fn(): bool => !self::pendingFilters($this->runs->find($run->id) ?? $run) && self::pendingFilters($this->beginPassEndJob($run, 'orphan')));
            if ($begun) { $this->dispatchPassEnd($run->id); }
            return;
        }
        // A web request hands the fold to a process of its own, once (its claim on the run, under the search lock, names that
        // process), and answers at once; the run shows as ended meanwhile.
        if ($this->handsOff()) {
            $claimed = SearchLoop::withLockOf($this->searchLoop, $run->datasetId, function () use ($run): bool {
                $r = $this->runs->find($run->id);
                if ($r === null || $this->isFolded($r) || $this->foldClaimed($r)) { return false; }
                $this->runs->save($r->with(['summary' => ['fold_sent' => ['at' => Clock::now(), 'pid' => 0]] + $r->summary]));
                return true;
            });
            if ($claimed) {
                $pid = null;
                try {
                    $pid = $this->passEnds?->dispatchFold($run->id);
                } catch (\Throwable $e) {
                    error_log('SJ pass end: handing the fold of pass ' . $run->id . ' to a process failed: ' . $e::class . ': ' . $e->getMessage());
                }
                // Its process, named on the claim; none started: no claim (the next page hands it on again).
                $this->foldHandOff($run, $pid);
            }
            return;
        }
        $this->foldPass($run);
    }

    /** How long a claim whose process was not named yet (being started) holds. */
    private const FOLD_START_SECONDS = 60;

    /**
     * Whether a process holds the run's fold (fold_sent): its process is alive, or is being started, within the idle limit. A
     * claim whose process is gone without the fold is none (handed on again).
     */
    private function foldClaimed(Run $r): bool
    {
        $c = $r->summary['fold_sent'] ?? null;
        if (!is_array($c)) { return false; }
        $age = Clock::now() - (int) ($c['at'] ?? 0);
        if ($age > self::STALE_SECONDS) { return false; }
        $pid = (int) ($c['pid'] ?? 0);
        if ($pid <= 0) { return $age <= self::FOLD_START_SECONDS; }
        return ($this->money?->alive() ?? \Closure::fromCallable([\App\Lib\Harvester\Money\SearchMoney::class, 'processAlive']))($pid);
    }

    /** The run's fold claim names $pid, its process; null: no process took it, the claim goes. */
    public function foldHandOff(Run $run, ?int $pid): void
    {
        SearchLoop::withLockOf($this->searchLoop, $run->datasetId, function () use ($run, $pid): void {
            $r = $this->runs->find($run->id);
            if ($r === null || !is_array($r->summary['fold_sent'] ?? null)) { return; }
            $s = $r->summary;
            if ($pid === null || $pid <= 0) { unset($s['fold_sent']); } else { $s['fold_sent']['pid'] = $pid; }
            $this->runs->save($r->with(['summary' => $s]));
        });
    }

    /**
     * The fold of a pass a web request handed to this process (foldOrphan): folded now unless its search folded it already
     * (its pass log has it), its search moved on, or its own process is still on it (PassEnd::foldable).
     */
    public function foldHandedOff(string $runId): void
    {
        $run = $this->runs->find($runId);
        if ($run === null || $this->isFolded($run) || in_array($run->status, [RunStatus::Running, RunStatus::Queued], true) || !$this->passEndFoldable($run)) { return; }
        if (self::pendingFilters($run)) { $this->dispatchPassEnd($runId); return; }
        $this->foldPass($run);
    }

    /** True when $run's search folded it: its pass log has it, or it is no pass of the search's current session. */
    private function isFolded(Run $run): bool
    {
        try {
            $state = $this->records->searchState($run->datasetId);
        } catch (\Throwable) {
            return true;
        }
        return $state === null || ($run->summary['search_id'] ?? null) !== $state->id || isset($state->passLog[$run->id]);
    }

    /** The pass's AI tally file goes once the pass is folded (a killed worker never cleared its own). */
    public function forgetAiTally(string $runId): void
    {
        $this->aiTally?->clear($runId);
    }

    /** The run's pass end is over (PassEnd::done), saved on its latest copy: any process may fold it now. */
    private function passEndDone(Run $run): Run
    {
        $this->aiTally?->clear($run->id);
        $current = $this->runs->find($run->id) ?? $run;
        $mark = $current->summary[PassEnd::KEY] ?? null;
        if (!is_array($mark) || !empty($mark['done'])) { return $current; }
        // Its filters went to a process of their own (a Stop, a Pause, an orphan fold), or another process holds its mark:
        // that process says done, not this one (a worker that outlived its stop).
        $me = function_exists('getmypid') ? (int) getmypid() : 0;
        if (self::pendingFilters($current) || (int) ($mark['pid'] ?? 0) !== $me) { return $current; }
        $current = $current->with(['summary' => PassEnd::done($current->summary)]);
        $this->runs->save($current);
        return $current;
    }

    /** Whether a process other than the pass's own may fold it now (PassEnd::foldable). */
    public function passEndFoldable(Run $run): bool
    {
        return PassEnd::foldable($run, $this->money?->alive() ?? \Closure::fromCallable([\App\Lib\Harvester\Money\SearchMoney::class, 'processAlive']), self::STALE_SECONDS);
    }

    /**
     * The phase a new pass of $searchId books to on its search's spend guard (`pass:<n>`, n its number in the
     * search session) and that guard's id, or nulls when the search has no allowance (every search the UI starts:
     * no guard). @return array{0: ?string, 1: ?string}
     */
    private function guardPhaseFor(string $datasetId, ?string $searchId): array
    {
        if ($this->money === null || $searchId === null) { return [null, null]; }
        $state = $this->records->searchState($datasetId);
        if ($state === null || $state->id !== $searchId || !\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state)) { return [null, null]; }
        return ['pass:' . ($state->passes + 1), \App\Lib\Harvester\Money\SearchMoney::guardId($state)];
    }

    /**
     * A pass of a search an API key made: the key and its entry on the key's ledger (`<search session id>:<pass number>`),
     * recorded on the run so its cost lines reach the key. [] for any other pass. @return array{key_id?: string, ledger_entry?: string}
     */
    private function keyOfPass(string $datasetId, ?string $searchId, ?string $guardPhase): array
    {
        if ($guardPhase === null || $searchId === null) { return []; }
        $key = $this->records->get($datasetId)->createdByKey();
        return $key === null ? [] : ['key_id' => $key, 'ledger_entry' => $searchId . ':' . substr($guardPhase, strlen('pass:'))];
    }

    /** Runs $work with the search's spend guard set for $phase (no phase: as it is); the previous guard is put back after. */
    private function underGuard(string $datasetId, ?string $guardId, ?string $phase, callable $work): mixed
    {
        $this->guardRefused = false;
        $this->guardRefusals = [];
        if ($phase === null || $guardId === null || $this->money === null) { return $work(); }
        $previous = \App\Lib\Harvester\Money\ActiveSpendGuard::get();
        $previousPhase = \App\Lib\Harvester\Money\ActiveSpendGuard::phase();
        \App\Lib\Harvester\Money\ActiveSpendGuard::set($this->money->guard($datasetId, $guardId), $phase);
        try {
            return $work();
        } finally {
            // Only a step that did not fit the allowance means it is spent; a request with no price was refused alone.
            $this->guardRefused = \App\Lib\Harvester\Money\ActiveSpendGuard::allowanceSpent();
            $this->guardRefusals = \App\Lib\Harvester\Money\ActiveSpendGuard::reasons();
            \App\Lib\Harvester\Money\ActiveSpendGuard::set($previous, $previousPhase);
        }
    }

    /** The last underGuard()'s guard refused a step: what it left did not cover one (the pass ended for its allowance). */
    private bool $guardRefused = false;
    /** @var array<string,int> why the last underGuard()'s guard refused steps (reason => how many) */
    private array $guardRefusals = [];

    /**
     * A pass that ended without its worker (reaped, failed, cancelled): the reservations its worker held on its
     * search's spend guard are settled at their full worst (it may have spent them), so they are never lost and
     * never block the next pass. $worker: the pass's worker, dead or being killed. No guard: nothing.
     */
    private function settleDeadWorker(Run $run): void
    {
        $searchId = $run->summary['guard_id'] ?? null;
        if ($this->money === null || !is_string($searchId) || !isset($run->summary['guard_phase']) || !$this->money->hasGuard($run->datasetId, $searchId)) { return; }
        $worker = (int) ($run->summary['worker_pid'] ?? 0);
        $alive = $this->money->alive();
        try {
            $guard = $this->money->guard($run->datasetId, $searchId);
            $running = static fn(int $pid): bool => $pid !== $worker && $alive($pid);
            // Its calls through the Go transport first, as its ledger says (what they were billed, a call never sent given
            // back, one still out left until it ends); the rest at their worst, as before.
            $byLedger = \App\Lib\Harvester\Http\Go\GoReconciler::fromEnv()->settleGuard($guard, $running);
            $n = $guard->settleOrphans($running, static fn(string $id): bool => isset($byLedger[$id]));
            if ($byLedger !== []) { error_log('SJ spend guard: ' . count($byLedger) . ' reservation(s) of pass ' . $run->id . ' settled by the Go transport\'s ledger (its worker is gone)'); }
            if ($n > 0) { error_log('SJ spend guard: ' . $n . ' reservation(s) of pass ' . $run->id . ' settled at their worst (its worker is gone)'); }
        } catch (\Throwable $e) {
            error_log('SJ spend guard: settling the reservations of pass ' . $run->id . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    private static function guardIdOf(Run $run): ?string
    {
        return is_string($run->summary['guard_id'] ?? null) ? (string) $run->summary['guard_id'] : null;
    }

    private static function guardPhaseOf(Run $run): ?string
    {
        return is_string($run->summary['guard_phase'] ?? null) ? (string) $run->summary['guard_phase'] : null;
    }

    /** A reaped pass's entry on its key's ledger stays at its whole reservation (KeyLedger::bookReaped). */
    private function reapKeyEntry(Run $run): void
    {
        $budgets = $this->money?->budgets();
        $entry = $run->summary['ledger_entry'] ?? null;
        $guardId = $run->summary['guard_id'] ?? null;
        $phase = $run->summary['guard_phase'] ?? null;
        if ($budgets === null || !is_string($entry) || !is_string($guardId) || !is_string($phase)) { return; }
        try {
            $ds = $this->records->get($run->datasetId);
            $budgets->reaped($ds, $entry, $this->money->passRecord($run->datasetId, $guardId, $phase, !PlanningCharge::chargedApart($ds)));
        } catch (\Throwable $e) {
            error_log('SJ key ledger: keeping the reservation of reaped pass ' . $run->id . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * Runs $work with the run's recorder in place (llm.record), unless a tape already is (an
     * offline replay answers from its recording); the previous tape is put back after.
     */
    private function recorded(string $datasetId, string $runId, callable $work): bool
    {
        $recorder = null;
        $failed = false;
        if ($this->llmLog !== null && ActiveLlmTape::get() === null) {
            try {
                $recorder = $this->llmLog->open($datasetId, $runId);
            } catch (\Throwable $e) {
                // Never fails the run: it goes on unrecorded, and says so.
                error_log("SJ LLM recording of run $runId could not start: " . $e::class . ': ' . $e->getMessage());
                $failed = true;
            }
        }
        $previous = $recorder !== null ? ActiveLlmTape::swap($recorder) : null;
        try {
            $work();
        } finally {
            if ($recorder !== null) {
                ActiveLlmTape::swap($previous);
            }
        }
        return $failed || ($recorder?->incomplete() ?? false);
    }

    /**
     * The person's steering notes waiting for a run: this one starts with them (the profile the engine reads below
     * already holds them), so they are marked used by it, and its first Log line names them. A fill-only pass reads
     * no new rows, so it leaves them waiting. Never fails the pass.
     */
    private function startNotes(Run $run, PassEventLog $log): void
    {
        if (is_array($run->summary['fill'] ?? null)) { return; }
        try {
            $notes = $this->review->startRunNotes($run->datasetId, $run->cycle, $run->id);
            if ($notes !== []) {
                $log->record(RunStage::Plan, 'notice', \App\Lib\Harvester\Steering\SteeringNotes::startLine($notes), 0.0, ['steer_notes' => array_column($notes, 'id')]);
            }
        } catch (\Throwable $e) {
            error_log('SJ marking the steering notes of run ' . $run->id . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * The marks' words the usage policy left out when this run's marks were read (ReviewWorkflow::interpretMarksIfChanged):
     * said in its Log and in a notice, once. The marks themselves stay. Never fails the pass.
     */
    private function droppedReasons(Run $run, PassEventLog $log): void
    {
        try {
            $ds = $this->records->get($run->datasetId);
            $d = $ds->stats['reasons_dropped'] ?? null;
            if (!is_array($d) || ($d['run'] ?? '') !== $run->id) { return; }
            $line = self::droppedLine((int) ($d['count'] ?? 1), (string) ($d['category'] ?? ''));
            $log->record(RunStage::Plan, 'notice', $line, 0.0, ['reasons_dropped' => (int) ($d['count'] ?? 1)]);
            $this->notifier?->notice($ds->toArray(), (int) ($d['count'] ?? 1) === 1 ? "A mark's reason was left out" : "Some marks' reasons were left out", $line);
        } catch (\Throwable $e) {
            error_log('SJ the left-out reasons of run ' . $run->id . ' were not said: ' . $e::class);
        }
    }

    /** "A reason you gave with a mark was left out: it asks for ..., which the usage policy doesn't allow. The mark is kept." */
    public static function droppedLine(int $n, string $category): string
    {
        $words = \App\Lib\Harvester\Policy\UsagePolicy::words($category);
        $why = $words !== '' ? ($n === 1 ? 'it asks for ' : 'they ask for ') . $words . ", which the usage policy doesn't allow" : "the usage policy doesn't allow it";
        return $n === 1 ? 'A reason you gave with a mark was left out: ' . $why . '. The mark is kept.'
            : number_format($n) . ' reasons you gave with marks were left out: ' . $why . '. The marks are kept.';
    }

    /** A notice in a finished run's Activity (said after its pass, e.g. by the relevance cuts). */
    private function lateNotice(Run $run, string $message, string $type = 'notice'): void
    {
        try {
            $this->runEvents->append(new RunEvent(
                id: bin2hex(random_bytes(8)),
                runId: $run->id,
                seq: $this->runEvents->nextSeq($run->id),
                ts: gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
                stage: RunStage::Search,
                type: $type,
                message: $message,
                credits: 0.0,
                metrics: [],
            ));
        } catch (\Throwable $e) {
            error_log('SJ a notice after the pass failed for ' . $run->id . ': ' . $e->getMessage());
        }
    }

    /** The run's recording missed something: flagged on its summary and said in its Activity. */
    private function recordingIncomplete(Run $run): Run
    {
        try {
            $run = $this->journal->getRun($run->id);
            $run = $run->with(['summary' => ['recording_incomplete' => true] + $run->summary]);
            $this->runs->save($run);
            $this->runEvents->append(new RunEvent(
                id: bin2hex(random_bytes(8)),
                runId: $run->id,
                seq: $this->runEvents->nextSeq($run->id),
                ts: gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
                stage: RunStage::Search,
                type: 'notice',
                message: 'This run\'s LLM recording is incomplete (a write failed or it reached its size cap): replaying it offline will miss.',
                credits: 0.0,
                metrics: [],
            ));
        } catch (\Throwable $e) {
            error_log('SJ flagging an incomplete LLM recording failed for ' . $run->id . ': ' . $e->getMessage());
        }
        return $run;
    }

    /**
     * The engine for this pass: a pass of a search walks the search's frontier (kept on the
     * dataset between passes); a cancel (seen on the next event) or the monthly cap stops it
     * cooperatively; the gap fill works on the stored rows' empty fields from their own pages
     * (one attempt per row and field per search; a fill-only pass, summary.fill, does only
     * that); pages are read through the search's saved copies; detail reads learn per host
     * across searches and stop at the search's approval threshold.
     */
    private function prepareEngine(EngineRunExecutor $executor, Run $run, Dataset $ds, EntityIndex $index, PassEventLog $log, PassRowWriter $writer, ?int $monthLeft): void
    {
        $searchId = $run->summary['search_id'] ?? null;
        $ofSearch = is_string($searchId) && $searchId !== '';
        $executor->useFrontierStore($ofSearch ? $this->frontiers->frontierStore($ds->id, $searchId) : null);
        $executor->usePassRun($run->id);   // engine v2's planning log names it
        $executor->useHaltProbe($log->halted(...));
        // Its AI dollars after each call, for a stop to bill from (PassAiTally).
        $tally = $this->aiTally;
        $executor->useAiTally($tally !== null ? static function (float $usd) use ($tally, $run): void { $tally->note($run->id, $usd); } : null);
        $executor->useMonthlyAllowance($monthLeft);
        $fillOnly = is_array($run->summary['fill'] ?? null) ? array_values(array_map('strval', $run->summary['fill'])) : null;
        $learned = $this->knowledge->forDataset($ds)->detailHosts();
        $executor->useFillStore(new DatasetFillStore(
            $this->records,
            $this->rows,
            $ds->id,
            $ofSearch ? $searchId : $run->id,
            // A host learned to list entries is never an entity's own site either.
            static fn(): array => array_values(array_unique(array_merge($index->listingHosts(), $learned))),
            $log->halted(...),
            $writer->filledByGapFill(...),
            $fillOnly !== null ? null : $this->rows->rowsOfSearch($ds->id, $ds, $run),
            // The evidence gate on what the fill reads (evidence_gate): a value no page read for its row shows is not stored.
            $writer->evidenceTally !== null ? $writer->gatedUpdate(...) : null,
        ), $fillOnly);
        $executor->usePageCache($this->pageCaches->pageCache($ds));
        // The dataset's workspace's: hosted, what other accounts' searches learned is never this pass's (KnowledgeScope).
        $executor->useHostKnowledge($this->knowledge->forDataset($ds));
        // This workspace's past marks on similar pages, as few-shot lines (none: the prompts are unchanged).
        $labels = $this->labels;
        $executor->useLabelExamples($labels !== null ? static fn(): \App\Lib\Harvester\Feedback\LabelExamples => \App\Lib\Harvester\Feedback\LabelExamples::of($labels, $ds) : null);
        $searchState = is_string($searchId) && ($ds->search['id'] ?? null) === $searchId ? SearchState::fromArray($ds->search) : null;
        // What it may spend before the search asks, in the credits the limit counts (LimitCredits: hosted the AI too).
        $basis = $searchState !== null ? ($this->searchLoop?->limitCredits($ds) ?? LimitCredits::of($ds, $this->money)) : null;
        $executor->useApprovalAllowance($basis?->beforeAsking($ds, $searchState));
        // Hosted, the run's credit limit holds its AI with its pages: the pass's cap is what the limit leaves the run, and the
        // pass's meter holds its AI in credits at the account's rate (null rate: pages alone, as self-hosted and over the API).
        $rate = $basis?->aiRate();
        // No credit limit (SearchState::NO_CREDIT_LIMIT): the pass's own credits, its AI with its pages (EngineRunExecutor::passBudget).
        $lifted = $searchState !== null && !SearchState::creditsLimited($searchState->limits);
        $cap = $lifted ? 0.0 : (float) ($searchState?->limits['max_credits'] ?? 0);
        $executor->useRunCreditLimit($rate, $rate !== null && $lifted ? (float) \App\Lib\Harvester\JobConfig::DEFAULT_MAX_CREDITS
            : ($rate !== null && $cap > 0 ? $cap - $basis->spent($ds, $searchState) : null));
    }

    /**
     * A halted run (cancelled, or stopped at the monthly cap) skips finalize, so the credits it
     * spent after its last event would be lost: BudgetLedger records them once, as one closing
     * cost line, and the run's summary takes the tally. Under the search lock, so a pass already
     * folded into its search (a pause or stop folds at once, from the events) gets the shortfall
     * added there, and one not yet folded is folded later from the tally, never both.
     */
    private function recordHaltShortfall(string $datasetId, string $runId, float $spentRun, float $tally, int $merged = 0, int $filled = 0): void
    {
        SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $runId, $spentRun, $tally, $merged, $filled): void {
            $short = $this->ledger->recordHaltShortfall($datasetId, $runId, $spentRun, $tally, $merged, $filled);
            if ($short === null) {
                return;   // recorded already
            }
            $this->searchLoop?->addLateTotals($datasetId, $runId, $short, $merged, $filled);
            $this->records->reconcileRowStats($datasetId);   // the dataset's credits add up the runs' summaries
        });
    }

    /**
     * Mark a run that a worker could not execute (missing env, a crash before finalize) as
     * Failed with $reason, then hand it to the search so it stops (worker_died) instead of
     * waiting for the stale-run reaper. No-op unless the run is still queued or running.
     * $summary is added to the run's summary: a worker that ran out of memory names the page it
     * was on (failed_url, failed_host), and that page is noted in the search's frontier first, so
     * the next pass reads it light, then skips it (Frontier::crashedPages).
     *
     * @param array<string,string> $summary
     */
    public function failRun(string $runId, string $reason, array $summary = []): void
    {
        $run = $this->runs->find($runId);
        if ($run === null || !in_array($run->status, [RunStatus::Queued, RunStatus::Running], true)) {
            return;
        }
        $url = (string) ($summary['failed_url'] ?? '');
        if ($reason === WorkerFailure::OUT_OF_MEMORY && $url !== '') {
            try {
                $this->frontiers->noteCrash($run->datasetId, $url);
            } catch (\Throwable $e) {
                error_log('SJ noting the page ' . $url . ' of run ' . $runId . ' failed: ' . $e->getMessage());
            }
        }
        // This process ends the pass now (PassEnd): its fold waits for its pass end, which asks the AI. The AI its worker used
        // is billed on it first (takeOver), so the pass end's AI adds to it.
        $run = $this->takeOver($runId, $run->datasetId, static fn(Run $r): Run => $r->with(['status' => RunStatus::Failed, 'haltReason' => $reason,
            'finishedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'summary' => PassEnd::begin(array_replace($r->summary, $summary))]), false);
        if ($run === null) { return; }   // ended meanwhile (the reaper, a Stop, its worker)
        $this->records->reconcileRowStats($run->datasetId);
        // The pass's meter died with its worker: the pass end's AI is still counted in its dollars and its bill, and, for a search
        // with an allowance, made under the pass's guard like any of its steps.
        $run = $this->underGuard($run->datasetId, self::guardIdOf($run), self::guardPhaseOf($run),
            fn(): Run => $this->passEndAi($run, null, fn() => $this->passEndCuts($run->datasetId)));
        $this->settleDeadWorker($run);
        $this->foldPass($this->passEndDone($run));
    }

    /**
     * Runs the pass end's $cuts, counting the AI they ask (the row-kind net's: Judge\KindCheck, wired with no
     * meter of its own) in the pass: with $meter (the pass's) set as the active meter, a call stops at the pass's
     * AI cap and is counted in it; its dollars (SpendProbe, the API's usage) are added to the run's AI dollars
     * (summary llmUsd, which its hosted charge reads) and, with $ledger, to the AI spend ledger (the self-check
     * writes its own line). The run, saved when it changed.
     */
    private function passEndAi(Run $run, ?\App\Lib\Harvester\LlmMeter $meter, callable $cuts, bool $ledger = true): Run
    {
        // Each of its AI calls is a sign of life of this pass end: its mark's time is renewed (PassEnd::LIMIT counts from it).
        $runId = $run->id;
        $probe = \App\Lib\Harvester\Llm\SpendProbe::start(fn() => $this->touchPassEnd($runId));
        // The room the pass kept for its end (pass_end_room, parked) is its end's now: its checks run within the cap.
        $meter?->releaseReserve();
        $previous = \App\Lib\Harvester\Llm\ActiveLlmMeter::swap($meter);
        // Its slow steps (the row-kind net, the self-check) say they started on the run's lines, as the pass's own did.
        $said = \App\Lib\Harvester\Campaign\StepStarted::use(fn(string $words) => $this->lateNotice($run, $words, \App\Lib\Harvester\Campaign\StepStarted::TYPE));
        try {
            $cuts();
        } finally {
            \App\Lib\Harvester\Campaign\StepStarted::use($said);
            \App\Lib\Harvester\Llm\ActiveLlmMeter::swap($previous);
            $usd = $probe->stop();
        }
        // The run as saved now (its mark renewed, a halt's late totals), never an older copy.
        $run = $this->runs->find($runId) ?? $run;
        if ($usd <= 0.0) {
            return $run;
        }
        if ($ledger) { $this->ledger->recordLlmSpend($run->datasetId, $run->id, $usd * 1000.0); }
        $s = $run->summary;
        $s['llmUsd'] = (float) ($s['llmUsd'] ?? 0.0) + $usd;
        $s['llmCredits'] = (float) ($s['llmCredits'] ?? 0.0) + $usd * 1000.0;
        $s['passEndLlmUsd'] = (float) ($s['passEndLlmUsd'] ?? 0.0) + $usd;
        $run = $run->with(['summary' => $s]);
        $this->runs->save($run);
        return $run;
    }

    /**
     * The pass end's steps that enforce the request (the range and constraint cuts, the item and
     * subject cuts, the location, the row limit: RelevanceCuts::apply), on a pass that died, failed
     * or was stopped before its end: the rows it stored are never left unfiltered as results. No
     * credits (the row-kind net's AI is counted by the caller); a failure never stops the cleanup.
     */
    private function passEndCuts(string $datasetId): ?array
    {
        try {
            return $this->relevance?->apply($datasetId);
        } catch (\Throwable $e) {
            error_log('SJ relevance after a failed pass of ' . $datasetId . ' failed: ' . $e::class . ': ' . $e->getMessage());
            return null;
        }
    }

    /** @param string $reason haltReason to record ('cancelled', or 'paused' from SearchLoop::pause) */
    public function cancelRun(string $runId, string $reason = 'cancelled'): void
    {
        // 1) Co-operative flag: stops the worker persisting any further events/rows.
        $this->cancellation?->cancel($runId);

        $run = $this->runs->find($runId);
        if ($run === null) { return; }

        // 2) Actually stop the work. The worker is a detached process; the flag alone lets
        //    it keep making (paid) network calls until it finishes on its own. Signal it to
        //    terminate so the cancel is immediate and stops spend.
        if (in_array($run->status, [RunStatus::Running, RunStatus::Queued], true)) {
            // With the parked go_transport: the cancel is committed in the Go transport first, so no send of the pass
            // starts after it and its queued calls are dropped; its sends out finish there, their credits known.
            \App\Lib\Harvester\Http\Go\GoReconciler::cancelPass($runId, $reason);
            $this->killWorker($run, $reason);
        }

        // 3) Mark halted now — don't rely on the just-signalled worker to finalize its own
        //    status (we may have killed it mid-stride). Only if it hasn't already finished.
        if (in_array($run->status, [RunStatus::Running, RunStatus::Queued], true)) {
            $this->runs->save($run->with([
                'status'     => RunStatus::Halted,
                'haltReason' => $reason,
                'finishedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            ]));
            // The worker's finalize (which updates stats.rows) never ran, so reconcile the
            // dataset's row count to what was actually persisted.
            $this->records->reconcileRowStats($run->datasetId);
            $this->settleDeadWorker($run);
        }
    }

    /**
     * A pass the person stopped or paused: its worker was killed before it could count its AI, so the AI it used so far
     * is recorded on the run (its summary's llmUsd, and the AI spend ledger's line when the worker wrote none), once:
     * from its spend guard's own record of the pass (a search with an allowance), else from what the run measured (its
     * events carry the AI dollars spent so far, and a worker that ended on its own wrote its ledger line). The run, saved.
     */
    public function billStoppedPass(string $runId): Run
    {
        $run = $this->journal->getRun($runId);
        if (!empty($run->summary['stopBilled'])) { return $run; }
        $run = $this->billSoFar($run);
        $run = $run->with(['summary' => $run->summary + ['stopBilled' => true]]);
        $this->runs->save($run);
        return $run;
    }

    /**
     * The AI a pass used so far (aiSoFar: its guard's record, its tally, its events), recorded on it once: its summary's
     * llmUsd, and the AI spend ledger's line for what no line holds yet. The run, saved.
     */
    private function billSoFar(Run $run): Run
    {
        $run = $this->runs->find($run->id) ?? $run;
        return $this->recordAiSoFar($run, $this->aiSoFar($run));
    }

    /**
     * The AI a pass's worker used before it died (or before another process took the pass over), recorded on it once: the
     * larger of its summary's llmUsd, its AI tally (its meter's total after each call; its events' last figure when it has
     * none) and, for a pass with a spend guard, the guard's AI of its phase (which also holds the calls a dead process
     * finished in its pass end, after its tally's last figure and before its llmUsd's: the row-kind net, the self-check; an
     * action's AI, the marks' reading at its start among them, is booked to the actions' phase, never to the pass's). Its
     * llmUsd is raised to it and the AI spend ledger's line written for what no line holds yet. Its fold debits that, with what
     * the pass end adds after and the planning on a first pass, once under the pass's id. Never more than was spent: each
     * figure counts calls that ended, at their cost (a call in flight when it died is in none). Under the search lock. The
     * run, saved.
     */
    private function billWorkerAi(Run $run): Run
    {
        $run = $this->runs->find($run->id) ?? $run;
        return $this->recordAiSoFar($run, max($this->workerAiSoFar($run), $this->guardAiOf($run) ?? 0.0));
    }

    /** $run's llmUsd raised to $usd (or to the AI lines already written for it), and the AI line for what none holds yet; saved. */
    private function recordAiSoFar(Run $run, float $usd): Run
    {
        $recorded = 0.0;
        foreach ($this->ledger->cost('run', $run->id)->entries as $e) {
            if ($e->provider === 'LLM' && in_array($e->op, BudgetLedger::PASS_AI_OPS, true)) { $recorded += (float) $e->credits / 1000.0; }
        }
        $usd = max($recorded, (float) ($run->summary['llmUsd'] ?? 0.0), $usd);
        if ($usd - $recorded > 1e-9) {
            $this->ledger->recordLlmSpend($run->datasetId, $run->id, ($usd - $recorded) * 1000.0);
        }
        $s = $run->summary;
        $s['llmUsd'] = round($usd, 6);
        $s['llmCredits'] = $usd * 1000.0;
        $run = $run->with(['summary' => $s]);
        $this->runs->save($run);
        return $run;
    }

    /**
     * A pass whose worker is dead or presumed so ($cancel: the reaper's kill may have missed it), taken over by this process:
     * under the search lock and only while its run is still queued or running (another read reaping it at the same moment, a
     * Stop or its worker got there first: null, nothing done). $end gives the run as this process ends it, from the run as
     * stored. The AI its worker used is billed on it (billWorkerAi) and the run marked so (deadBilled): a worker that outlived
     * it writes no AI line, no finalize and no fold of its own, and, told to stop ($cancel), starts no AI call and saves no row.
     * @param \Closure(Run): Run $end
     */
    private function takeOver(string $runId, string $datasetId, \Closure $end, bool $cancel): ?Run
    {
        return SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($runId, $end, $cancel): ?Run {
            $r = $this->runs->find($runId);
            if ($r === null || !in_array($r->status, [RunStatus::Queued, RunStatus::Running], true)) { return null; }
            if ($cancel) { $this->cancellation?->cancel($runId); }
            $r = $end($r);
            $r = $r->with(['summary' => ['deadBilled' => true] + $r->summary]);
            $this->runs->save($r);
            return $this->billWorkerAi($r);
        });
    }

    /**
     * A pass the person stopped or paused, once billed (billStoppedPass): its end-of-pass filters (runPassEndJob, kind stop),
     * run here now, unless done. A Stop or Pause hands them to a process of their own instead (SearchLoop::cancelActive).
     * The run, saved.
     */
    public function stoppedPassEnd(string $runId): Run
    {
        $run = $this->journal->getRun($runId);
        if (!empty($run->summary['stopCuts'])) { return $run; }
        if (!self::pendingFilters($run)) { $run = $this->beginPassEndJob($run, 'stop'); }
        $this->runPassEndJob($runId);
        return $this->journal->getRun($runId);
    }

    /**
     * The pass was billed by another process: stopped or paused (billStoppedPass), or taken over from a worker presumed dead
     * (takeOver). What its worker writes after is a no-op.
     */
    private function billedElsewhere(string $runId): bool
    {
        $s = $this->runs->find($runId)?->summary ?? [];
        return !empty($s['stopBilled']) || !empty($s['deadBilled']);
    }

    /** The AI dollars a pass used so far: its guard's record of its phase, else its AI tally or the largest its events carry. */
    private function aiSoFar(Run $run): float
    {
        return $this->guardAiOf($run) ?? $this->workerAiSoFar($run);
    }

    /** The AI dollars the pass's spend guard recorded for its phase (calls that ended, at their cost); null: it has no guard. */
    private function guardAiOf(Run $run): ?float
    {
        $guardId = $run->summary['guard_id'] ?? null;
        $phase = $run->summary['guard_phase'] ?? null;
        if ($this->money === null || !is_string($guardId) || !is_string($phase) || !$this->money->hasGuard($run->datasetId, $guardId)) { return null; }
        return $this->money->guard($run->datasetId, $guardId)->aiUsdIn($phase);
    }

    /**
     * The AI dollars a pass's worker spent as far as it said: its AI tally, written after each call (behind by at most the call
     * in flight), else the largest its events carry (as of the last page).
     */
    private function workerAiSoFar(Run $run): float
    {
        $usd = $this->aiTally?->of($run->id) ?? 0.0;
        foreach ($this->journal->runEvents($run->id) as $e) {
            $usd = max($usd, (float) ($e->toArray()['metrics']['llm_usd'] ?? 0.0));
        }
        return $usd;
    }

    /**
     * Terminate a run's detached worker process (SIGTERM, then SIGKILL after a short grace).
     * Resolves the worker robustly: the recorded PID if it's still our worker, otherwise a
     * /proc scan for the `scourjet-run.php <runId>` process — so a stale, recycled or
     * namespace-shifted worker_pid can't leave the process churning (spending) after a
     * cancel/reap. No-op where posix isn't available (e.g. tests).
     *
     * A worker is the run's only when its command line is the worker's own form, its script
     * (bin/scourjet-run.php) then the run's id as the next argument (workerOf): before, any process
     * whose command line held "scourjet-run.php" and the run's id anywhere matched, and a test's
     * stale run "r1" reaped by a unit suite killed a live canary worker whose script path held
     * "r1-conferences" (2026-11-24). Who stops which worker, and $why (the cancel's reason, a
     * reap), is said in this process's error log.
     */
    private function killWorker(Run $run, string $why): void
    {
        if (!function_exists('posix_kill')) { return; }
        $self = function_exists('getmypid') ? (int) getmypid() : 0;
        $isOurWorker = static function (int $p) use ($run): bool {
            if ($p <= 1) { return false; }
            $c = @file_get_contents("/proc/{$p}/cmdline");
            return is_string($c) && self::workerOf($c, $run->id);
        };

        $pid = (int) ($run->summary['worker_pid'] ?? 0);
        if (!$isOurWorker($pid)) {
            // Recorded PID is gone/wrong (stale, recycled, or a different PID namespace) — find the
            // worker by run id in the process table instead.
            $pid = 0;
            foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cf) {
                $c = @file_get_contents($cf);
                if (is_string($c) && self::workerOf($c, $run->id)) {
                    $pid = (int) basename(dirname($cf));
                    break;
                }
            }
        }
        if ($pid <= 1 || $pid === $self) { return; }   // nothing to signal / never signal ourselves

        // Said in this process's log, with both command lines: a worker that dies of it says only the signal (WorkerFailure::onSignals).
        $cmd = static fn(int $p): string => mb_substr(trim(str_replace("\0", ' ', (string) @file_get_contents("/proc/{$p}/cmdline"))), 0, 300);
        error_log("SJ {$why}: stopping the worker of run {$run->id}, process {$pid} ({$cmd($pid)}), from process {$self} ({$cmd($self)})");
        // TERM first (lets a handler clean up); the worker's stack can DEFER SIGTERM during a
        // blocking call, so escalate to KILL after a short grace — SIGKILL can't be caught.
        @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
        usleep(300000);
        if ($isOurWorker($pid)) {
            @posix_kill($pid, defined('SIGKILL') ? SIGKILL : 9);
        }
    }

    /**
     * Whether a process's command line ($cmdline: /proc/<pid>/cmdline, its arguments NUL-separated) is run $runId's worker:
     * an argument that is the worker script (a path ending in /scourjet-run.php) followed by exactly the run's id, as
     * SpawnRunDispatcher starts it (`php bin/scourjet-run.php <run id> <storage>`). Never a process that only holds the id
     * elsewhere (a path, another run's id that starts with it).
     */
    public static function workerOf(string $cmdline, string $runId): bool
    {
        if ($runId === '') { return false; }
        $args = explode("\0", rtrim($cmdline, "\0"));
        foreach ($args as $i => $a) {
            if (($a === 'scourjet-run.php' || str_ends_with($a, '/scourjet-run.php')) && ($args[$i + 1] ?? null) === $runId) { return true; }
        }
        return false;
    }

    /** Hosted production: the edition's AI key's refusal (KeyResolver::aiKeyVerdict: cached, else asked once), or null. */
    private function aiKeyRefused(): ?\App\Lib\Account\AiRefused
    {
        if (!\App\Lib\Account\Edition::isHosted() || !\App\Lib\Production\AppMode::isProduction()) { return null; }
        try {
            $r = \App\Lib\Edition\Extensions::keys()->aiKeyVerdict(dirname(\App\Lib\Account\Edition::storageDir()));
        } catch (\Throwable) {
            return null;   // the check could not run: the pass's own calls will tell
        }
        return $r !== null && $r['verdict'] === 'refused' ? new \App\Lib\Account\AiRefused($r['status'], $r['message']) : null;
    }

    /**
     * Reap orphaned runs. A spawned run whose process dies (crash, deploy/restart,
     * OOM) would otherwise stay 'running'/'queued' forever and lock the UI. We treat
     * a run as dead when it has shown no activity (newest event timestamp, else its
     * start time) for longer than $maxIdleSec, and mark it halted ('interrupted').
     *
     * Lazy / on-read — callers invoke this before reading run state, so no daemon is
     * required. A falsely-reaped but still-alive run self-heals: its process keeps
     * running and overwrites the status on its normal finalize.
     *
     * @return int number of runs reaped
     */
    public function reapStaleRuns(string $datasetId, int $maxIdleSec = self::STALE_SECONDS, ?array $runs = null): int
    {
        $this->plans->reapStalePlanning($datasetId);   // a dead planning worker leaves no run to reap
        $now = Clock::now();
        return $this->reap($datasetId, function (Run $run) use ($now, $maxIdleSec): bool {
            $lastTs = null;
            foreach ($this->journal->runEvents($run->id) as $e) {
                $t = $e->toArray()['ts'] ?? null;
                if ($t) { $lastTs = (string) $t; }
            }
            $ref = $lastTs ?? $run->startedAt;
            $refTime = $ref ? strtotime($ref, Clock::now()) : false;
            return $refTime !== false && ($now - $refTime) > $maxIdleSec;
        }, "reaped (no activity for {$maxIdleSec} s)", $runs);
    }

    /**
     * At start, before anything is served (`scourjet runs:reconcile`): every run left running or queued whose worker is not
     * alive in this process table (a restart, an OOM kill, a power cut) is marked interrupted now, as the stale reaper would
     * after its timeout, and a planning search whose planner is gone stops as planning failed (retryable). A run whose
     * worker is alive (bare metal, a reconcile run beside a live pass) is left alone. @return int the runs reaped
     */
    public function reapDeadWorkers(string $datasetId): int
    {
        $this->plans->reapDeadPlanning($datasetId);
        return $this->reap($datasetId, fn(Run $run): bool => !$this->workerAlive($run), 'reaped at start (its worker is gone)');
    }

    /** Whether run $run's worker process is alive here (its recorded pid, else a /proc scan for its command line). */
    private function workerAlive(Run $run): bool
    {
        $pid = (int) ($run->summary['worker_pid'] ?? 0);
        $c = $pid > 1 ? @file_get_contents("/proc/{$pid}/cmdline") : false;
        if (is_string($c) && self::workerOf($c, $run->id)) { return true; }
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cf) {
            $c = @file_get_contents($cf);
            if (is_string($c) && self::workerOf($c, $run->id)) { return true; }
        }
        return false;
    }

    /**
     * Marks halted (interrupted) every running or queued run of $datasetId that $dead says is dead, with its pass end, as one
     * whose worker died. @param callable(Run): bool $dead @return int the runs reaped
     */
    private function reap(string $datasetId, callable $dead, string $why, ?array $runs = null): int
    {
        $reaped = 0;
        // The runs a list read for every search at once, else this search's; a dead one is taken over under the lock (takeOver).
        foreach ($runs ?? $this->runs->forDataset($datasetId) as $run) {
            if (!in_array($run->status, [RunStatus::Running, RunStatus::Queued], true)) {
                continue;
            }
            if ($dead($run)) {
                // Kill the worker BEFORE marking halted — a stale run whose process is still alive
                // (e.g. hung on a slow fetch) would otherwise keep spending after we "reap" it.
                $this->killWorker($run, $why);
                // This process ends the pass now (PassEnd): its fold waits for the cuts below, which ask the AI. Taken over under
                // the search lock, once (another read reaping it at the same moment, or the worker ending it, gets there first or
                // not at all), with the AI its worker used billed on it (takeOver); a worker the kill missed is told to stop.
                $run = $this->takeOver($run->id, $datasetId, static fn(Run $r): Run => $r->with([
                    'status'     => RunStatus::Halted,
                    'haltReason' => 'interrupted',
                    'finishedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
                    'summary'    => PassEnd::begin($r->summary),
                ]), true);
                if ($run === null) { continue; }
                $reaped++;
                // A web request: the rest of its pass end (the rows' count, the cuts, the key entry, the fold) goes to a process
                // of its own (runPassEndJob, kind orphan, reaped), started once (the takeover above is once), and it answers now.
                if ($this->handsOff()) {
                    $run = SearchLoop::withLockOf($this->searchLoop, $datasetId, fn(): Run => $this->beginPassEndJob($run, 'orphan', true));
                    $this->dispatchPassEnd($run->id);
                    continue;
                }
                // Dead process never finalized; reconcile stats.rows to the persisted rows, and cut what the request excludes
                // (the AI that asks, under the pass's guard for a search with an allowance, counted in the pass's dollars and its
                // bill as every pass end's is: passEndAi).
                $this->records->reconcileRowStats($datasetId);
                $run = $this->underGuard($datasetId, self::guardIdOf($run), self::guardPhaseOf($run),
                    fn(): Run => $this->passEndAi($run, null, fn() => $this->passEndCuts($datasetId)));
                // What it held on its search's spend guard counts at its worst before the pass is folded (Review Focus 3).
                $this->settleDeadWorker($run);
                // A reaped pass of a search a key made keeps its whole reservation on the key until Ujeebu's usage or a day says more.
                $this->reapKeyEntry($run);
                // A dead pass ends its search (worker_died) instead of leaving it 'running'.
                $this->foldPass($this->passEndDone($run));
            }
        }
        $this->foldOrphanedPass($datasetId);
        return $reaped;
    }

    /**
     * A worker that died after saving its pass finished but before afterPass ran leaves the search
     * 'running' with nothing active (or 'paused' or 'stopped', when the person paused or stopped it and
     * the crash came before the fold was saved). Fold that pass now (afterPass is idempotent on the pass
     * log), which bills it and decides and, if the search continues, starts the next pass; but never while
     * its own process is still in its pass end (PassEnd::foldable).
     */
    private function foldOrphanedPass(string $datasetId): void
    {
        if ($this->searchLoop === null) {
            return;
        }
        try {
            $state = $this->records->searchState($datasetId);
        } catch (\Throwable) {
            return;
        }
        // A paused, stopped or done search too: a crash between its pass's end and its save leaves it saying its pass is next,
        // and a Stop that died before its fold leaves its search done with the pass unfolded.
        if ($state === null || !in_array($state->status, ['running', 'paused', 'stopped', 'done'], true)) {
            return;
        }
        $newest = null;
        $pending = [];
        foreach ($this->runs->forDataset($datasetId) as $r) {
            if (in_array($r->status, [RunStatus::Running, RunStatus::Queued], true)) {
                return;   // a pass is active: nothing is orphaned
            }
            if (($r->summary['search_id'] ?? null) === $state->id && ($newest === null || $r->cycle > $newest->cycle)) {
                $newest = $r;
            }
            if (self::pendingFilters($r)) { $pending[] = $r; }
        }
        // End-of-pass filters whose process is gone: run again.
        foreach ($pending as $r) {
            if ($this->passEndFoldable($r)) { $this->retryPassEnd($r); }
        }
        // Only once its own process is done with it (PassEnd): a worker or a reaper still in its pass end folds it itself.
        if ($newest !== null && !isset($state->passLog[$newest->id]) && !self::pendingFilters($newest) && $this->passEndFoldable($newest)) {
            $this->foldOrphan($newest);
        }
    }
}
