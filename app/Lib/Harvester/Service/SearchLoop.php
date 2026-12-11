<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Credits\CreditsService;
use App\Lib\Harvester\Domain\{Dataset, Run, RunStatus, SearchState, TimeLimit};
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Repository\LockOrder;
use App\Lib\Harvester\Service\Spend\{LimitCredits, LimitSums, SpendRoot};

/**
 * Drives a search: one user search is a SearchState on the Dataset; each pass is a Run tagged
 * with summary['search_id']. After every pass (afterPass) the totals are folded in and the
 * decision rules pick: stay paused, stop, finish, ask before the next pass, or start it.
 *
 * State is persisted on Dataset::$search as SearchState::toArray(). Its passLog (runId =>
 * rows/credits/seconds/pages/merged/filled) makes folding idempotent: a pass is folded and decided on exactly once,
 * so a late or duplicate afterPass (a surviving worker, a reap racing a finalize) is ignored.
 *
 * Every read-decide-write runs under a per-dataset flock (re-entrant within this process), so
 * double clicks and concurrent workers can't start two passes. In inline mode (no dispatcher)
 * startRun executes the pass synchronously and calls afterPass again; launch() turns that
 * recursion into an iterative drain loop.
 */
final class SearchLoop
{
    /** @var array<string, resource> datasetId => held lock handle */
    private array $locks = [];
    /** @var array<string, array{0:string, 1:?list<string>}> datasetId => [searchId, fill-only fields] awaiting startRun */
    private array $queue = [];
    private bool $draining = false;
    /** A pass ended or a search was queued: the searches waiting for a slot are tried once the lock is released. */
    private bool $kick = false;
    /** @var list<string> runs whose end-of-pass filters start once no search lock is held (a Stop or Pause handed them off) */
    private array $passEndsToStart = [];
    private bool $drainingQueue = false;

    /**
     * @param \Closure():RunService $service the service this loop drives. A resolver, because the
     *        service is built with this loop (RunCoordinator hands each pass back to afterPass).
     */
    public function __construct(
        private readonly \Closure $service,
        private readonly string $lockDir,
        private readonly ?CreditsService $credits = null,
        /** The limits on passes running at once (server, account); null: no limit. */
        private readonly ?PassSlots $slots = null,
        /** Workspace settings: whether a start the person asked for may skip the plan-ready card. */
        private readonly ?\App\Lib\Settings\SettingsStore $settings = null,
        /** The spend guards of searches with an allowance (allowance_credits); null: none. */
        private readonly ?\App\Lib\Harvester\Money\SearchMoney $money = null,
        /** Each search's storage, measured again once a pass of it ends (Usage, Storage); null: not measured. */
        private readonly ?\App\Lib\Harvester\Service\Usage\StorageMeter $storage = null,
    ) {}

    /**
     * Whether a workspace's searches start without the plan-ready card when the first pass is
     * expected under the person's "ask me past" limit (Settings, and the card's checkbox).
     */
    public static function startsRightAway(?\App\Lib\Settings\SettingsStore $settings, string $workspaceId): bool
    {
        return (bool) ($settings?->get($workspaceId)['search']['start_right_away'] ?? false);
    }

    /**
     * Whether a start the person asked for (a new search, Find more, Retry, Start over) waits on
     * the plan-ready card first: always, unless the workspace starts right away AND the first
     * pass is expected under the search's credit budget. An estimate that can't be made
     * asks.
     */
    private function asksFirst(string $datasetId, SearchState $state, ?array $est, ?LimitCredits $basis = null): bool
    {
        $ds = $this->runs()->getDataset($datasetId);
        if (!self::startsRightAway($this->settings, $ds->workspaceId)) { return true; }
        if ($est === null) { return true; }
        // The credit limit as LimitCredits counts it (hosted the AI too, the planning charged before this session's first run).
        [$crosses] = ($basis ?? $this->limitCredits($ds))->crossing($ds, $state, (float) $est['credits'], (float) ($est['llm_usd'] ?? 0));
        return $crosses !== null;
    }

    /**
     * The credits $ds's search's credit limits count now (LimitCredits: hosted the AI too, at the account's rate), its passes,
     * its content checks and its held debits read as the page's header reads them (SpendRoot::headerAi).
     */
    public function limitCredits(Dataset $ds): LimitCredits
    {
        $header = SpendRoot::headerAi($this->runs(), $ds->id);
        return LimitCredits::of($ds, $this->money, $header->pass(...), $header->checks(...), $header->held(...));
    }

    /**
     * Where the run $est takes the search session $state against its "ask me past" credit limit, as LimitCredits counts it
     * (hosted the AI too, the planning aside): [crosses, the sums], [null, null] with no estimate. Each plan-ready card keeps
     * it (reviewPending), so it says when its run goes past the limit and its Proceed raises the limit just past that run
     * (approve), as Go ahead does: what the person approved runs with its room.
     *
     * @return array{0: ?string, 1: ?LimitSums}
     */
    private function crossingOf(string $datasetId, SearchState $state, ?array $est, ?LimitCredits $basis = null): array
    {
        if ($est === null) { return [null, null]; }
        $ds = $this->runs()->getDataset($datasetId);
        return ($basis ?? $this->limitCredits($ds))->crossing($ds, $state, (float) $est['credits'], (float) ($est['llm_usd'] ?? 0));
    }

    /** What a pending decision past the credit limit keeps of the sums its gate compared (pending.limit: LimitDecision says them). */
    private static function keptSums(?string $crosses, ?LimitSums $sums): array
    {
        return $crosses === 'credits' && $sums !== null ? ['limit' => $sums->toArray()] : [];
    }

    /**
     * The AI the search session $state spent, in US dollars, as its "ask before more AI" limit (ask_ai_usd) counts it:
     * its passes' AI, and the AI the person's actions on it were charged in this session (a steering note, the review, the
     * feedback calls, the marks' reading: AiActions keeps their running total on the dataset; no cost line is read).
     */
    private function aiSpent(string $datasetId, SearchState $state): float
    {
        $actions = 0.0;
        try { $actions = $this->runs()->actionAiUsd($datasetId, $state->id); } catch (\Throwable) {}
        return $state->aiUsd() + $actions;
    }

    /**
     * The plan-ready card's pending decision: a pass waits on Proceed. `review` marks it (Proceed
     * keeps the person's limits and reads the Setup as it is then); `crosses` is set when the
     * pass goes past the "ask me past" limit (Proceed then raises it, as Go ahead does).
     */
    private static function reviewPending(string $step, ?array $est, ?string $crosses = null, ?LimitSums $sums = null): array
    {
        return ['step' => $step, 'review' => true, 'crosses' => $crosses]
            + ($est !== null ? ['est_credits' => (float) $est['credits'], 'est_seconds' => (float) $est['seconds'],
                'est_ai_usd' => round((float) ($est['llm_usd'] ?? 0), 4), 'llm_usd' => (float) ($est['llm_usd'] ?? 0),
                'to_finish' => $est['to_finish'] ?? null] : [])
            + self::keptSums($crosses, $sums);
    }

    /**
     * The estimate a pending decision was priced with (est_credits, est_seconds, its AI and what finishing takes), as
     * Estimates::nextRun gives one; null when it holds none.
     * @param ?array<string, mixed> $pending
     * @return array{credits: float, seconds: float, llm_usd: float, to_finish?: array}|null
     */
    private static function pendingEstimate(?array $pending): ?array
    {
        if (!isset($pending['est_credits'])) { return null; }
        return ['credits' => (float) $pending['est_credits'], 'seconds' => (float) ($pending['est_seconds'] ?? 0.0),
            'llm_usd' => (float) ($pending['llm_usd'] ?? $pending['est_ai_usd'] ?? 0.0)]
            + (is_array($pending['to_finish'] ?? null) ? ['to_finish' => $pending['to_finish']] : []);
    }

    /** Tell the person the plan is ready for review (the bell; no email routing names this event). */
    private function announceReady(string $datasetId, SearchState $state): void
    {
        $this->runs()->notifySearchEvent('plan_ready', $datasetId, ['id' => '', 'summary' => [
            'newRows' => $state->rows, 'credits' => $state->credits, 'passes' => $state->passes, 'stopReason' => null]]);
    }

    private function runs(): RunService
    {
        return ($this->service)();
    }

    /**
     * @param bool $freshReads a scheduled repeat: it reads no page saved before it (see SearchState::$freshReads)
     * @param bool $review     the person started it (a new search, Start over): it waits on the
     *                         plan-ready card (asksFirst) before its first pass
     */
    public function begin(string $datasetId, array $limits = [], bool $freshReads = false, bool $review = false): SearchState
    {
        $ready = null;
        $result = $this->locked($datasetId, function () use ($datasetId, $limits, $freshReads, $review, &$ready): SearchState {
            $this->requireApprovedPlan($datasetId);
            $current = $this->load($datasetId);
            if ($current !== null && ($this->activePass($datasetId) !== null || self::waitsForSlot($current))) {
                return $current;   // a pass is running, or one waits for a slot (PassSlots)
            }
            // The money limits of a search made over the API (its hold, its spend ceiling, its planning's guard) go from
            // its planning to the search it begins; a search the UI starts has none. Its count of passes too (a guardrail no
            // budget keeps: the default, or the one the search was made with; one kept before is read as the default).
            $carried = ($current !== null && $current->status === 'planning' ? array_intersect_key($current->limits, array_flip(self::MONEY_LIMITS))
                : $this->nextSessionMoneyLimits($datasetId, $current)) + ($current !== null ? ['max_passes' => (int) $current->limits['max_passes']] : []);
            $limits = self::withGiven(array_replace($this->savedLimits($this->runs()->getDataset($datasetId)), $carried), $limits);
            // A new search starts with an empty frontier (Find more instead carries it over:
            // Frontier::fromArray rolls a frontier of an earlier search over). So does a plan made again after a first look.
            $this->runs()->resetFrontier($datasetId);
            $state = $this->save($datasetId, $this->sessionFor($datasetId, $current, $limits)->with(['status' => 'running', 'freshReads' => $freshReads]));
            if (!empty($state->limits['hold_first_pass'])) {
                // A search made over the API always holds before its first pass, whatever the workspace and the estimate; a key
                // whose owner let it go ahead up to an amount that covers the estimate approves it at once (autoApproved).
                $held = $this->save($datasetId, $state->with(['status' => 'waiting', 'pending' => $this->decisionPending($datasetId, $state, 'first_pass')]));
                return $this->autoApproved($datasetId, $held) ?? $held;
            }
            if ($review) {
                $est = $this->runs()->firstPassEstimate($datasetId);
                if ($this->asksFirst($datasetId, $state, $est)) {
                    [$crosses, $sums] = $this->crossingOf($datasetId, $state, $est);
                    $pending = self::reviewPending('Pass 1', $est, $crosses, $sums);
                    // The card waits for Proceed, offering "Look first" on a new search's first run (FirstLook::offers: never on
                    // its own); after an earlier look, with that look's rows, judged again under the new plan.
                    return $ready = $this->save($datasetId, $state->with(['status' => 'waiting', 'pending' => $pending]
                        + ($this->offersLook($datasetId, $state) ? ['sample' => FirstLook::mark($state, FirstLook::OFFERED)] : [])));
                }
            }
            $this->launch($datasetId, $state->id);
            return $this->load($datasetId);
        });
        if ($ready !== null) { $this->announceReady($datasetId, $ready); }
        return $result;
    }

    /**
     * The session a search begins with $limits: a new one, or, for a search planned again after its first look (FirstLook::looked:
     * it ran nothing but looks), the same one going on: the looks' passes, spend and time counted, their rows kept as its first
     * (the confirmed ones counted again: the new plan's checks judged them, LookJudge), nothing of its planning left.
     * @param array<string, mixed> $limits
     */
    private function sessionFor(string $datasetId, ?SearchState $current, array $limits): SearchState
    {
        if ($current === null || $current->status !== 'planning' || !FirstLook::looked($current)) { return SearchState::fresh($limits); }
        return $current->with(['limits' => array_replace($current->limits, $limits), 'pending' => null, 'planner' => null, 'error' => null,
            'stopReason' => null, 'queued' => null, 'fillAfter' => null, 'summary' => null,
            'kept' => KeptRows::count($this->runs()->rows($datasetId), $this->runs()->getDataset($datasetId)->schema)]);
    }

    /**
     * Whether the search's plan card offers "Look first" (FirstLook::offers, the one rule): the switch, a search that has not run
     * beyond its looks and took none in this session, and no search made over the API.
     */
    private function offersLook(string $datasetId, SearchState $state): bool
    {
        if (!FirstLook::on()) { return false; }
        return FirstLook::offers(true, FirstLook::onlyLooks($this->runs()->runs($datasetId)), FirstLook::looks($state) !== [], !empty($state->limits['hold_first_pass']));
    }

    /**
     * "Look first" on the plan card (FirstLook): a small pass of the search before the run, with the look's limits; it approves
     * nothing (the plan is approved by Proceed: launch() stamps it on the run's first pass). Its pass is the session's next; once
     * it ends the card waits again, with its rows (afterPass: lookEnded). Null when the account cannot cover its CREDITS credits now
     * (nothing changes, the card says so). A search not offering it (a stale card, a double click) is left as it is.
     */
    public function lookFirst(string $datasetId): ?SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId): ?SearchState {
            $state = $this->requireState($datasetId);
            if (!FirstLook::offered($state) || $this->activePass($datasetId) !== null) { return $state; }
            if (!$this->coversLook($this->runs()->getDataset($datasetId))) { return null; }
            $state = $this->save($datasetId, $state->with(['status' => 'running', 'pending' => null,
                'sample' => FirstLook::mark($state, FirstLook::RUNNING, ['review' => (array) $state->pending, 'at' => $state->passes])]));
            $this->launch($datasetId, $state->id);
            return $this->load($datasetId);
        });
    }

    /**
     * The account covers a first look now: hosted, its balance covers the look's bound, its page credits and its AI cap at the
     * account's rate (FirstLook::creditsBound; the edition's billing, passRefusalFor: a plan with overage covers it); self-hosted,
     * the provider's credits left cover its page credits when they are known (unknown: it is covered; its AI is the person's own bill).
     */
    private function coversLook(Dataset $ds): bool
    {
        if (\App\Lib\Account\Edition::isHosted()) {
            $bound = FirstLook::creditsBound((SpendRoot::pricing())()) ?? FirstLook::CREDITS;
            return \App\Lib\Edition\Extensions::billing()->passRefusalFor($ds, $this->runs(), $bound) === null;
        }
        if ($this->credits === null) { return true; }
        try {
            $b = $this->credits->peek($ds->workspaceId);
        } catch (\Throwable) {
            return true;
        }
        return empty($b['hasKey']) || !is_numeric($b['remaining'] ?? null) || (float) $b['remaining'] >= FirstLook::CREDITS;
    }

    /**
     * A search held with its first_pass decision whose key may go ahead without asking (spec 3.3 hook 1, 4.4): when the
     * key's go-ahead amount covers the decision's estimate and its budget left does too (PassBudgets::autoApprove), the
     * decision is approved at once with min(go-ahead amount, budget left), through approveWithAllowance under this same
     * lock. Null when it asks (no key, a key that always asks, an amount short of the estimate, a refusal: it waits).
     */
    private function autoApproved(string $datasetId, SearchState $held): ?SearchState
    {
        $budgets = $this->money?->budgets();
        $p = (array) $held->pending;
        if ($budgets === null || !is_int($p['est_credits'] ?? null) || !is_string($p['decision_id'] ?? null)) { return null; }
        try {
            $amount = $budgets->autoApprove($this->runs()->getDataset($datasetId), $p['est_credits']);
        } catch (\Throwable $e) {
            error_log('SJ key ledger: the go-ahead amount of ' . $datasetId . "'s key cannot be read: " . $e::class . ': ' . $e->getMessage());
            return null;
        }
        if ($amount === null) { return null; }
        try {
            return $this->approveWithAllowance($datasetId, (string) $p['decision_id'], $amount);
        } catch (\App\Lib\Harvester\Money\ApprovalRefused $e) {
            error_log('SJ search ' . $datasetId . ': not approved at once (' . $e->reason . '); it waits for its first decision');
            return $this->load($datasetId);
        }
    }

    /** The limits on passes running at once (PassSlots), null when none is set. */
    public function slots(): ?PassSlots
    {
        return $this->slots;
    }

    /** The search is running but its next pass waits for a slot (PassSlots). */
    private static function waitsForSlot(SearchState $state): bool
    {
        return $state->status === 'running' && $state->queued !== null;
    }

    /** The run's passes have run its time limit: no pass of it starts (it ends with max_time, as the decision after a pass does). */
    private static function timeUp(SearchState $state): bool
    {
        return $state->passes > 0 && TimeLimit::left($state) <= 0;
    }

    /** Limits of a search made over the API that go with it from planning to its first pass (SearchState). */
    private const MONEY_LIMITS = ['hold_first_pass', 'ceiling_credits', 'no_approvals', 'planning_budget', 'guard_id'];

    /** The limits the person may lift (SearchState::NO_ROW_LIMIT, NO_CREDIT_LIMIT), kept under the same names on the budget. */
    private const LIFTED = [SearchState::NO_ROW_LIMIT, SearchState::NO_CREDIT_LIMIT];

    /** SearchState limit => the dataset budget key that stores it (Setup, Limits). */
    private const BUDGET_KEYS = [
        // No max_passes: the count of passes is a guardrail (SearchState::MAX_PASSES), never read from a saved budget (every
        // budget saved before kept a max_cycles of 10, which ended searches no one had limited).
        'max_rows' => 'max_rows', 'max_credits' => 'max_credits',
        'max_seconds' => 'max_seconds', 'ask_credits' => 'ask_credits', 'ask_seconds' => 'ask_seconds',
    ];

    /**
     * Limits as dataset budget keys (max_passes is stored as max_cycles). Unknown keys are dropped. The run's time limit is
     * set as TimeLimit sets it: clamped to a minute and a day, marked as set.
     */
    public static function budgetFromLimits(array $limits): array
    {
        $out = [];
        foreach (self::BUDGET_KEYS as $limit => $key) {
            if (isset($limits[$limit]) && is_numeric($limits[$limit]) && $limits[$limit] > 0) { $out[$key] = (int) $limits[$limit]; }
        }
        foreach (self::LIFTED as $k) { if (!empty($limits[$k])) { $out[$k] = true; } }
        return isset($out['max_seconds']) ? TimeLimit::onBudget($out, $out['max_seconds']) : $out;
    }

    /**
     * A new search's budget: the default limits with $limits over them (the caller's: the home form, the API). The run's time
     * limit is saved only when $limits gives one, so a search that sets none keeps the default (TimeLimit), whatever it becomes.
     */
    public static function defaultBudget(array $limits = []): array
    {
        return self::budgetFromLimits(self::withGiven(array_diff_key(SearchState::defaultLimits(), ['max_seconds' => true]), $limits));
    }

    /** A pass ended: it is folded into its search and the next step decided (passEnded), then the search's storage is measured again. */
    public function afterPass(Run $pass): ?SearchState
    {
        try {
            return $this->passEnded($pass);
        } finally {
            $this->measureStorage($pass->datasetId);
        }
    }

    /** The search's storage measured again (StorageMeter), outside its lock; a failure is logged and changes nothing else. */
    private function measureStorage(string $datasetId): void
    {
        if ($this->storage === null) { return; }
        try {
            $svc = $this->runs();
            if (!$svc->datasetExists($datasetId)) { return; }
            $this->storage->refresh($svc->getDataset($datasetId), array_map(static fn(Run $r): string => $r->id, $svc->runs($datasetId)));
        } catch (\Throwable $e) {
            error_log('SJ storage meter failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }
    }

    private function passEnded(Run $pass): ?SearchState
    {
        $searchId = $pass->summary['search_id'] ?? null;
        if (!is_string($searchId) || $searchId === '') {
            return null;   // legacy / scheduled run started outside a search
        }
        $datasetId = $pass->datasetId;
        $this->kick = $this->slots !== null;   // its slot is free now: a waiting search may start

        $ended = null;   // [state, pass] when this pass ended the search: announced after the lock
        $ready = null;   // the search when this pass was its first look and the plan card now waits with its rows: announced after the lock
        $debited = null;   // hosted: whether Ujeebu just confirmed this pass's debit (the other due debits then go at once)
        // Hosted: every billing call made under the lock (the pass's debit, the balance its next pass is checked against) waits on
        // Ujeebu at most passEndSeconds() in all (review follow-up 3): a slow Ujeebu never keeps a stop of this search waiting long.
        // (A closure, not an arrow function: $ended and $debited are written by reference from inside the lock.)
        $result = \App\Lib\Edition\Extensions::billing()->withinPassEnd(
            function () use ($datasetId, $searchId, $pass, &$ended, &$ready, &$debited): ?SearchState { return $this->locked($datasetId, function () use ($datasetId, $searchId, $pass, &$ended, &$ready, &$debited): ?SearchState {
            $state = $this->load($datasetId);
            if ($state === null || $state->id !== $searchId) {
                return $state;   // a pass of an earlier search (e.g. before Find more)
            }
            if (isset($state->passLog[$pass->id])) {
                // Already folded and decided (pause/stop folded it, or a reap beat the worker's
                // finalize). Re-deciding now could flip a search that has since moved on. A search
                // that ended meanwhile (Stop) only gets its summary again: the worker's last
                // writes (a row saved before it saw the stop) have landed now.
                return $state->status === 'done' ? $this->save($datasetId, $state) : $state;
            }
            try { $pass = $this->runs()->getRun($pass->id); } catch (\Throwable) { /* use as given */ }
            // The search's first look ran (FirstLook): once this pass is folded, the plan card waits with its rows (lookEnded).
            $looked = FirstLook::running($state);

            // 1. Fold the pass into the totals. Hosted: its AI cost is debited from the account
            // (once per pass id; given back if it failed before storing a row). Its planning was charged when it
            // was done (PlanningCharge); only an old record's, planned before that, is charged with this pass.
            $state = $this->fold($datasetId, $state, $pass);
            $planningUsd = $this->runs()->chargePlanning($datasetId, $pass->id);
            if (\App\Lib\Account\Edition::isHosted()) { $debited = \App\Lib\Edition\Extensions::billing()->passSettle($this->runs()->getDataset($datasetId), $pass, $planningUsd); }
            // A pass of a search a key made: its entry on the key's ledger settles from its guard (booked once its debit is confirmed).
            $this->settleKeyEntry($datasetId, $pass);

            // 2. Paused / stopped by the user while this pass ran.
            if ($pass->haltReason === 'paused' || $state->status === 'paused') {
                return $this->save($datasetId, $state->with(['status' => 'paused', 'pending' => null]));
            }
            if ($state->status !== 'running') {
                return $this->save($datasetId, $state);   // already done (stop) — keep it
            }
            if ($pass->haltReason === 'cancelled') {
                // Cancelled outside the loop (legacy cancel): nothing runs any more, so it's resumable.
                return $this->save($datasetId, $state->with(['status' => 'paused', 'pending' => null]));
            }

            if (is_array($pass->summary['fill'] ?? null)) {
                // A fill-only pass of a finished search: the search is finished again, as it was
                // (a pass whose worker died stops it, as any pass would).
                // A fill the AI provider could not serve (ai_unavailable) leaves it finished too: its run says why it filled nothing.
                $decided = $this->decide($datasetId, $state, $pass);
                return $this->save($datasetId, $decided->error !== null && $decided->error !== 'ai_unavailable' ? $decided : $state->with(['status' => 'done', 'pending' => null]));
            }

            if ($looked) {
                $next = $this->save($datasetId, $this->lookEnded($datasetId, $state, $this->decide($datasetId, $state, $pass), $pass));
                if ($next->status === 'waiting') { $ready = $next; }
                elseif (in_array($next->status, ['done', 'stopped'], true)) { $ended = [$next, $pass]; }
                return $this->load($datasetId);
            }

            $next = $this->save($datasetId, $this->decide($datasetId, $state, $pass));
            if ($next->fillAfter !== null) {
                // Columns added during this pass, to fill for the rows found so far (fillAfterThisPass).
                $names = array_column($this->runs()->getDataset($datasetId)->schema, 'name');
                $fields = array_values(array_intersect($next->fillAfter, $names));
                if ($next->status === 'running' || $fields === []) {
                    $next = $this->save($datasetId, $next->with(['fillAfter' => null]));   // the next pass's gap fill reads them
                } elseif ($next->status === 'done' && !in_array($next->stopReason, ['stopped_by_user', 'finished_by_user'], true)) {
                    // This pass was the last: the search is done, and a fill-only pass fills them (or asks first).
                    $ended = [$next, $pass];
                    $filling = $this->fillOrAsk($datasetId, $next, $fields);
                    if ($filling->status === 'waiting') { $ended = [$filling, $pass]; }
                    return $this->load($datasetId);
                }
            }
            if (in_array($next->status, ['done', 'stopped'], true)) {
                $ended = [$next, $pass];   // once per search: this is its last pass
            } elseif ($next->status === 'waiting') {
                $ended = [$next, $pass];   // it stops to ask: the user is told it needs a decision
            }
            // 10. Start the next pass — unless one is already active (e.g. a resume slipped in
            // between this pass finishing and this afterPass taking the lock).
            if ($next->status === 'running' && $this->activePass($datasetId) === null) {
                $this->launch($datasetId, $next->id);
            }
            return $this->load($datasetId);
        }); });
        // What earlier passes left unconfirmed is sent after the lock is let go (review follow-up 3), at once when Ujeebu just
        // confirmed this pass's debit.
        if ($debited !== null) { \App\Lib\Edition\Extensions::billing()->passRetryDue($debited); }
        // The notification (mail, webhook) goes out after the decision lock is released, so no
        // network call holds it.
        if ($ended !== null) {
            $this->notifyEnded($datasetId, $ended[0], $ended[1]);
        }
        if ($ready !== null) { $this->announceReady($datasetId, $ready); }
        return $result;
    }

    /**
     * The search after its first look's pass (FirstLook), $decided as the decision rules left it: the plan card waits for Proceed
     * with the look's rows, its estimate the run's from here (Estimates::nextRun reads what the look measured), weighed against
     * the "ask me past" limit as every plan-ready card's is. A look that ended the search as any pass would (its worker died, the
     * account cannot go on, the row limit met, nothing more to find) ends it so; either way the look is kept as shown.
     */
    private function lookEnded(string $datasetId, SearchState $state, SearchState $decided, Run $pass): SearchState
    {
        $shown = FirstLook::mark($state, FirstLook::SHOWN, ['run' => $pass->id, 'looks' => [...FirstLook::looks($state), $pass->id]]);
        if (!in_array($decided->status, ['running', 'waiting'], true)) { return $decided->with(['sample' => $shown]); }
        $est = $this->runs()->nextRunEstimate($datasetId, false, $state);
        [$crosses, $sums] = $this->crossingOf($datasetId, $state, $est);
        return $state->with(['status' => 'waiting', 'pending' => self::reviewPending('Pass ' . ($state->passes + 1), $est, $crosses, $sums), 'sample' => $shown]);
    }

    public function pause(string $datasetId): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId): SearchState {
            $state = $this->requireState($datasetId);
            if ($state->status !== 'running') {
                return $state;   // nothing running to pause (waiting keeps its pending decision)
            }
            // Paused during its first look: the look is over (save), and Resume goes on as the run.
            $state = $this->save($datasetId, $state->with(['status' => 'paused', 'pending' => null]));
            return $this->cancelActive($datasetId, $state, 'paused');
        });
    }

    /**
     * Start the next pass of a paused or stopped search. Also recovers a 'running' search whose
     * pass is gone (worker killed between passes). No-op while a pass is queued or running.
     */
    /** @param bool $review Retry from the person: the plan-ready card first (asksFirst); Resume after a pause goes on at once */
    public function resume(string $datasetId, bool $review = false): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $review): SearchState {
            $state = $this->requireState($datasetId);
            if ($this->activePass($datasetId) !== null || !in_array($state->status, ['paused', 'stopped', 'running'], true)) {
                return $state;
            }
            if (self::timeUp($state)) {
                // Its passes ran its time limit (it stopped or was paused at it, or the limit was lowered): the run ends there.
                return $this->save($datasetId, $state->with(['status' => 'done', 'stopReason' => 'max_time', 'error' => null, 'pending' => null]));
            }
            if ($this->isMoneySearch($datasetId, $state)) {
                return $this->resumeMoneySearch($datasetId, $state);
            }
            if ($review) {
                $est = $this->runs()->nextRunEstimate($datasetId);
                if ($this->asksFirst($datasetId, $state, $est)) {
                    [$crosses, $sums] = $this->crossingOf($datasetId, $state, $est);
                    return $this->save($datasetId, $state->with(['status' => 'waiting', 'stopReason' => null, 'error' => null,
                        'pending' => self::reviewPending('Pass ' . ($state->passes + 1), $est, $crosses, $sums)]));
                }
            }
            $state = $this->save($datasetId, $state->with(['status' => 'running', 'stopReason' => null, 'error' => null, 'pending' => null, 'fillAfter' => null]));
            $this->launch($datasetId, $state->id);
            return $this->load($datasetId);
        });
    }

    public function stop(string $datasetId): SearchState
    {
        $state = $this->locked($datasetId, function () use ($datasetId): SearchState {
            $state = $this->requireState($datasetId);
            // A pass reserved on a key's budget that never started (queued for a slot) gives its reservation back.
            if ($this->activePass($datasetId) === null) { $this->releaseUnstarted($datasetId, $state); }
            if ($state->status !== 'done') {
                // Record the intent first so the cancelled pass's afterPass sees the search as done.
                $state = $this->save($datasetId, $state->with(['status' => 'done', 'stopReason' => 'stopped_by_user', 'pending' => null]));
            }
            return $this->cancelActive($datasetId, $state, 'cancelled');
        });
        // A refresh session stopped by the person: what it read so far is told (rows it did not get to stay unconfirmed).
        $this->finishRefresh($datasetId, $state);
        return $state;
    }

    /**
     * The next pass of a search with an allowance (allowance_credits), under the search lock: started through
     * launch when its spend guard leaves at least the smallest useful pass, else the search waits for more
     * allowance (a paid run that never waits, no_approvals, ends allowance_spent). A search without an
     * allowance, one whose pass is active or queued, or one waiting on its question is left as it is.
     */
    public function resumeWithAllowance(string $datasetId): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId): SearchState {
            $state = $this->requireState($datasetId);
            if (!\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state) || $this->activePass($datasetId) !== null || self::waitsForSlot($state)
                || !in_array($state->status, ['waiting', 'running', 'paused'], true) || isset($state->pending['question'])) {
                return $state;
            }
            if (self::timeUp($state)) {
                return $this->save($datasetId, $state->with(['status' => 'done', 'stopReason' => 'max_time', 'pending' => null, 'fillAfter' => null]));
            }
            $state = $this->save($datasetId, $state->with(['status' => 'running', 'stopReason' => null, 'error' => null, 'pending' => null, 'fillAfter' => null]));
            $this->launch($datasetId, $state->id);
            return $this->load($datasetId);
        });
    }

    /**
     * Go ahead: the search goes on past what it asked about. On a credit decision the person may give it a new credit limit
     * ($newLimit, the decision strip's New limit): $credits, or none ($credits null, the limit lifted: SearchState::NO_CREDIT_LIMIT).
     * That is the search's limit from here, this run's and the next ones' (saved on its budget as Setup saves it), so it asks
     * again only past it, or never. The caller has checked $credits is above what the search spent (DatasetController).
     */
    public function approve(string $datasetId, bool $newLimit = false, ?int $credits = null): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $newLimit, $credits): SearchState {
            $state = $this->requireState($datasetId);
            if ($state->status !== 'waiting' || $state->pending === null || $this->activePass($datasetId) !== null) {
                return $state;   // double click / stale button
            }
            if (isset($state->pending['question'])) {
                return $state;   // a search waiting on its question is answered (PlanWorkflow::answerQuestion), never approved
            }
            if (isset($state->pending['decision_id']) && in_array($state->pending['kind'] ?? null, ['first_pass', 'next_pass'], true)) {
                // A search made over the API, approved from the UI (its card names no amount): it grants what the card showed.
                try {
                    return $this->approveWithAllowance($datasetId, (string) $state->pending['decision_id'], (int) ($state->pending['est_credits'] ?? 0));
                } catch (\App\Lib\Harvester\Money\ApprovalRefused) {
                    return $this->load($datasetId) ?? $state;
                }
            }
            $limits = $this->approvedLimits($datasetId, $state, $state->pending);
            if ($newLimit) { $limits = $this->newCreditLimit($datasetId, $limits, $credits); }
            $fill = is_array($state->pending['fill'] ?? null) ? $state->pending['fill'] : null;
            if ($fill === null && self::timeUp($state->with(['limits' => $limits]))) {
                // Its time limit was lowered below what its passes ran (the plan card, Setup): the run ends, Find more goes on.
                return $this->save($datasetId, $state->with(['status' => 'done', 'stopReason' => 'max_time', 'limits' => $limits, 'pending' => null]));
            }
            // The pass it starts reads the columns added since (its gap fill, or the fill itself).
            $state = $this->save($datasetId, $state->with(['status' => 'running', 'limits' => $limits, 'pending' => null, 'fillAfter' => null]));
            $this->launch($datasetId, $state->id, $fill);
            return $this->load($datasetId);
        });
    }

    /**
     * $limits with the credit limit the person gave on a decision ($credits, or lifted with null), saved on the search's budget
     * too (Setup shows it; Find more and the scheduled runs start with it). Its two credit figures are one (Setup's Credits).
     * @param array<string, mixed> $limits @return array<string, mixed>
     */
    private function newCreditLimit(string $datasetId, array $limits, ?int $credits): array
    {
        $set = $credits === null ? [SearchState::NO_CREDIT_LIMIT => true] : ['ask_credits' => $credits, 'max_credits' => $credits];
        $this->runs()->patchDataset($datasetId, static fn(Dataset $d): array => ['budget' => array_replace(array_diff_key($d->budget, [SearchState::NO_CREDIT_LIMIT => true]), $set)]);
        return array_replace($limits, [SearchState::NO_CREDIT_LIMIT => $credits === null], $credits === null ? [] : $set);
    }

    /**
     * The limits a search goes on with once the person approved $pending (Proceed on the plan-ready card, Go ahead on a decision,
     * Skip the look): the plan-ready card's are the limits as Setup says now (an edit made from the card applies); past an "ask
     * me past" limit, and for a decision, they are raised just past what the run takes the search to, in the credits its limit
     * counts (LimitCredits: hosted the AI too).
     * @param array<string, mixed> $pending @return array<string, mixed>
     */
    private function approvedLimits(string $datasetId, SearchState $state, array $pending): array
    {
        $limits = $state->limits;
        $review = !empty($pending['review']);
        if ($review) {
            $limits = array_replace($limits, $this->savedLimits($this->runs()->getDataset($datasetId)));
        }
        if (!$review || ($pending['crosses'] ?? null) !== null) {
            $ds = $this->runs()->getDataset($datasetId);
            $limits['ask_credits'] = $this->limitCredits($ds)->raisedPast($ds, $state, (float) ($pending['est_credits'] ?? 0),
                (float) ($pending['est_ai_usd'] ?? $pending['llm_usd'] ?? 0));
            $limits['ask_seconds'] = (int) ceil($state->activeSeconds + (float) ($pending['est_seconds'] ?? 0)) + 1;
            $limits['ask_ai_usd'] = max((float) ($limits['ask_ai_usd'] ?? 0), round($this->aiSpent($datasetId, $state) + (float) ($pending['est_ai_usd'] ?? 0), 2) + 0.01);
        }
        return $limits;
    }

    /**
     * "Skip the look" (FirstLook): the person goes on without waiting for the first look. While its pass runs (or waits to
     * start) the look is over: its pass goes on as the run's first, with no limit of a look if it has not started yet, and the
     * run goes on after it with the limits Proceed would give it (approvedLimits, the card's entry); the search takes no look
     * again (a Start over). Once the look has ended and its card waits, it is Proceed. Anything else is left as it is.
     */
    public function skipLook(string $datasetId): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId): SearchState {
            $state = $this->requireState($datasetId);
            if (FirstLook::shownRun($state) !== null) { return $this->approve($datasetId); }
            if (!FirstLook::running($state)) { return $state; }
            $this->runs()->patchDataset($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [FirstLook::SKIPPED_KEY => true])]);
            // The run goes on: its plan is approved now, by the person.
            $this->runs()->confirmPlan($datasetId);
            $review = (array) (FirstLook::of($state)['review'] ?? []);
            return $this->save($datasetId, $state->with(['limits' => $this->approvedLimits($datasetId, $state, $review), 'sample' => FirstLook::mark($state, FirstLook::SKIPPED)]));
        });
    }

    /**
     * Approves the decision $decisionId a search waits on with $maxCredits, under the search lock: the amount, at
     * least the decision's min_credits and at most what the search's spend ceiling leaves (the planning, charged when it
     * was done, is spent already), becomes what the pass may spend from here (SpendGuard::grant at the account's rate now),
     * the internal page-credit cap follows it, and the pass starts (launch). A decision made before planning was charged
     * step by step held the planning in its amount (planning_credits): it is taken out, as it was. Refused
     * (ApprovalRefused): decision_stale, below_minimum, search_not_waiting, search_busy.
     */
    public function approveWithAllowance(string $datasetId, string $decisionId, int $maxCredits): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $decisionId, $maxCredits): SearchState {
            $state = $this->decisionWaiting($datasetId, $decisionId);
            $p = (array) $state->pending;
            if (!in_array($p['kind'] ?? null, ['first_pass', 'next_pass'], true)) { throw new \App\Lib\Harvester\Money\ApprovalRefused('search_not_waiting'); }
            $ds = $this->runs()->getDataset($datasetId);
            $rate = $this->money?->rate($ds);
            if ($rate === null && \App\Lib\Account\Edition::isHosted()) {
                // Hosted, the rate is the account's balance: it cannot be read now (Ujeebu slow or down). Retry later.
                throw new \App\Lib\Harvester\Money\ApprovalRefused('unavailable');
            }
            if ($rate === null || !is_int($p['est_credits'] ?? null) || !is_int($p['min_credits'] ?? null)) {
                throw new \App\Lib\Harvester\Money\ApprovalRefused('search_not_waiting');   // no rate to convert at (self-hosted)
            }
            if ($maxCredits < $p['min_credits']) { throw new \App\Lib\Harvester\Money\ApprovalRefused('below_minimum'); }
            $guard = $this->guardOf($datasetId, $state);
            // An old decision's amount holds its planning (planning_credits, debited with its first pass); a decision since holds none.
            $planning = (int) ($p['planning_credits'] ?? 0);
            // What the search session spent before this decision's amount.
            $base = $guard->spent() + $guard->reserved() - $planning;
            $amount = $maxCredits;
            if (is_numeric($state->limits['ceiling_credits'] ?? null)) { $amount = min($amount, (int) $state->limits['ceiling_credits'] - $base); }
            if ($amount < $p['min_credits']) { throw new \App\Lib\Harvester\Money\ApprovalRefused('below_minimum'); }
            // What the pass may spend from here: the guard will leave this.
            $fromHere = $amount - $planning;
            // The lowest of the limits wins (spec 4.4): the account's balance must cover the whole amount, then the key's budget
            // left must hold it all (reserved now, under this lock: the search's lock first, the key's after). Nothing is granted
            // otherwise. The planning was debited and booked on the key when it was done (an old decision's: with this pass).
            if (\App\Lib\Account\Edition::isHosted()
                && ($why = \App\Lib\Edition\Extensions::billing()->passRefusalFor($ds, $this->runs(), $amount, 0)) !== null) {
                // A balance that cannot be read is not a short one: refused as unavailable (retry later), never out of credits.
                throw new \App\Lib\Harvester\Money\ApprovalRefused($why === 'unavailable' ? 'unavailable' : self::hostedStopReason($why));
            }
            if (($why = $this->money?->budgets()?->reserve($ds, self::entryOf($state), $amount)) !== null) {
                throw new \App\Lib\Harvester\Money\ApprovalRefused($why);
            }
            $guard->grant($fromHere, $rate);
            // What the guard now leaves must be held on the key: never a pass that could spend past what the key reserved.
            $held = $this->money?->budgets()?->reservedFor($ds, self::entryOf($state));
            if ($held !== null && $held < $guard->left()) {
                $guard->grant(0, $rate);
                $this->releaseUnstarted($datasetId, $state);
                error_log('SJ ALERT key ledger: pass ' . self::entryOf($state) . ' of ' . $datasetId . ' holds ' . $held . ' on its key but its guard would leave ' . $guard->left() . '; not approved');
                throw new \App\Lib\Harvester\Money\ApprovalRefused('key_budget_exceeded');
            }
            $limits = array_replace($state->limits, [
                'allowance_credits' => $amount,
                // The engine's page-only cap follows what the allowance leaves (it never stops such a search: rule 7).
                'max_credits' => (int) ceil($state->credits) + $guard->left(),
            ]);
            $state = $this->save($datasetId, $state->with(['status' => 'running', 'limits' => $limits, 'pending' => null, 'stopReason' => null, 'error' => null, 'fillAfter' => null]));
            $this->launch($datasetId, $state->id, is_array($p['fill'] ?? null) ? array_values($p['fill']) : null);
            return $this->load($datasetId);
        });
    }

    /**
     * Declines the decision $decisionId: before the first pass the search stops (declined) and no pass is charged (its
     * planning was charged when it was done, as any planning is); before a next pass it ends as it is, its rows kept.
     * Refused as approveWithAllowance is.
     */
    public function decline(string $datasetId, string $decisionId): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $decisionId): SearchState {
            $state = $this->decisionWaiting($datasetId, $decisionId);
            if (($state->pending['kind'] ?? null) === 'first_pass') {
                $this->releaseUnstarted($datasetId, $state);
                return $this->save($datasetId, $state->with(['status' => 'stopped', 'stopReason' => 'declined', 'pending' => null]));
            }
            return $this->finish($datasetId);
        });
    }

    /** The search waiting on decision $decisionId now, or the refusal: search_busy, search_not_waiting, decision_stale. */
    private function decisionWaiting(string $datasetId, string $decisionId): SearchState
    {
        $state = $this->requireState($datasetId);
        if ($this->activePass($datasetId) !== null) {
            throw new \App\Lib\Harvester\Money\ApprovalRefused(isset($state->pending['decision_id']) ? 'search_busy' : 'decision_stale');
        }
        $current = $state->status === 'waiting' ? ($state->pending['decision_id'] ?? null) : null;
        if ($current === null) {
            // A search running (the decision was taken) answers stale; one ended, paused or planning waits on nothing.
            throw new \App\Lib\Harvester\Money\ApprovalRefused($state->status === 'running' ? 'decision_stale' : 'search_not_waiting');
        }
        if ($current !== $decisionId) { throw new \App\Lib\Harvester\Money\ApprovalRefused('decision_stale'); }
        return $state;
    }

    /**
     * Fill new columns of a finished search for its existing rows: a fill-only pass that reads
     * the rows' own detail pages and websites (GapFiller), with no discovery, under the same
     * caps, threshold and lock, its row updates streamed. It asks first when it would cross the
     * approval threshold. The search is finished again afterwards. While the search runs a new
     * column needs none of this: the next round's gap fill picks it up.
     *
     * @param list<string> $fields
     */
    public function fill(string $datasetId, array $fields): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $fields): SearchState {
            $state = $this->requireState($datasetId);
            $names = array_column($this->runs()->getDataset($datasetId)->schema, 'name');
            $fields = array_values(array_intersect(array_map('strval', $fields), $names));
            if ($state->status !== 'done' || $fields === [] || $this->activePass($datasetId) !== null) {
                return $state;
            }
            return $this->fillOrAsk($datasetId, $state, $fields);
        });
    }

    /**
     * A finished search's fill-only pass for $fields (see fill), or its question first when it
     * would cross the approval threshold. A search at its credit cap stays done: no fill past the
     * hard cap. Out of provider credits (rule 6): it stays as it ended, the answer says why.
     *
     * @param list<string> $fields columns of the schema
     */
    private function fillOrAsk(string $datasetId, SearchState $state, array $fields): SearchState
    {
        if ($fields === [] || self::creditCapReached($state)) {
            return $state;
        }
        if ($this->outOfCredits($datasetId)) {
            return $state->with(['error' => 'out_of_credits']);
        }
        $this->requireApprovedPlan($datasetId);
        if ($this->isMoneySearch($datasetId, $state)) {
            // A search made over the API: its fill pass waits for an approval that names its amount, like any of its passes.
            return $this->save($datasetId, $state->with(['status' => 'waiting', 'fillAfter' => null,
                'pending' => $this->decisionPending($datasetId, $state, 'next_pass') + ['fill' => array_values($fields)]]));
        }
        $est = $this->runs()->fillEstimate($datasetId, $fields);
        $ds = $this->runs()->getDataset($datasetId);
        [$crosses, $sums] = $this->limitCredits($ds)->crossing($ds, $state, (float) $est['credits'], (float) $est['llm_usd']);
        if ($crosses !== null) {
            return $this->save($datasetId, $state->with(['status' => 'waiting', 'fillAfter' => null, 'pending' => [
                'step' => 'Filling ' . implode(', ', array_map([Workbook::class, 'label'], $fields)),
                'est_credits' => (float) $est['credits'], 'est_seconds' => (float) $est['seconds'],
                'crosses' => $crosses, 'fill' => $fields, 'llm_usd' => (float) $est['llm_usd'],
            ] + self::keptSums($crosses, $sums)]));
        }
        $state = $this->save($datasetId, $state->with(['status' => 'running', 'pending' => null, 'fillAfter' => null]));
        $this->launch($datasetId, $state->id, $fields);
        return $this->load($datasetId);
    }

    /**
     * Columns added while a pass runs, to fill for the rows found so far (Setup, Apply this change:
     * "Also fill it for the rows found so far"). The pass running now keeps its columns; when it
     * ends, the next pass's gap fill reads the rows' own pages for them, or, when that pass ended
     * the search on its own, a fill-only pass does (asking first past the approval threshold, as
     * fill does). Kept until then; a search that is not running keeps nothing.
     *
     * @param list<string> $fields
     */
    public function fillAfterThisPass(string $datasetId, array $fields): ?SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $fields): ?SearchState {
            $state = $this->load($datasetId);
            if ($state === null || $state->status !== 'running' || $fields === []) { return $state; }
            $merged = array_values(array_unique(array_merge($state->fillAfter ?? [], array_map('strval', $fields))));
            return $this->save($datasetId, $state->with(['fillAfter' => $merged]));
        });
    }

    /**
     * Limits saved in Setup while a pass runs, for the search running now (Setup, Apply this change:
     * "From the next pass"): the pass running now keeps the caps it started with; the decision after
     * it and the passes after take these. Only the limits named (SearchState names: max_rows,
     * max_credits, max_passes, max_seconds, ask_credits, ask_seconds), from the saved budget.
     *
     * @param list<string> $limits
     */
    public function adoptLimits(string $datasetId, array $limits): ?SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $limits): ?SearchState {
            $state = $this->load($datasetId);
            if ($state === null || in_array($state->status, ['done', 'planning'], true)) { return $state; }
            $saved = $this->savedLimits($this->runs()->getDataset($datasetId));
            $next = $state->limits;
            // The two credit limits go together: Setup keeps the cap at least "Ask me past", moving one with the other (budgeted).
            if (array_intersect(['max_credits', 'ask_credits', SearchState::NO_CREDIT_LIMIT], $limits) !== []) { $limits = array_values(array_unique([...$limits, 'max_credits', 'ask_credits', SearchState::NO_CREDIT_LIMIT])); }
            if (array_intersect(['max_rows', SearchState::NO_ROW_LIMIT], $limits) !== []) { $limits = array_values(array_unique([...$limits, 'max_rows', SearchState::NO_ROW_LIMIT])); }
            foreach ($limits as $k) {
                if (isset($saved[$k])) { $next[$k] = $saved[$k]; }
            }
            return $next === $state->limits ? $state : $this->save($datasetId, $state->with(['limits' => $next]));
        });
    }

    /**
     * The plan-ready card's estimate, made again after the person changed the plan on it (the plan card): the
     * same estimate its step was priced with (the first pass's for a new search, Find more's for one, else the
     * next pass's), and whether it now goes past the "ask me past" limit. Only a search waiting on
     * its plan-ready card (pending.review) changes; anything else is returned as it is. Find more's card in a search
     * no run measured was priced from the previous session's passes, which the new session it waits in no longer
     * holds: with no estimate to make now, it keeps the figure it was priced with, weighed against the limit again.
     */
    public function repriceReview(string $datasetId): ?SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId): ?SearchState {
            $state = $this->load($datasetId);
            if ($state === null || $state->status !== 'waiting' || empty($state->pending['review'])) { return $state; }
            $step = (string) ($state->pending['step'] ?? 'Pass 1');
            $est = match (true) {
                $step === 'Pass 1' => $this->runs()->firstPassEstimate($datasetId),
                $step === 'Find more' => $this->runs()->nextRunEstimate($datasetId, true) ?? self::pendingEstimate($state->pending),
                default => $this->runs()->nextRunEstimate($datasetId),
            };
            // Weighed against the limit again, whichever card it is (crossingOf): an edit may take it past the limit or back. A
            // card waiting on the balance, or a search made over the API (it asks by its allowance), keeps what it says.
            $kept = ['step', 'review', 'crosses', 'est_credits', 'est_seconds', 'est_ai_usd', 'llm_usd', 'to_finish'];
            if (($state->pending['crosses'] ?? null) === 'balance' || isset($state->pending['decision_id'])) {
                [$crosses, $sums] = [$state->pending['crosses'] ?? null, null];
            } else {
                [$crosses, $sums] = $this->crossingOf($datasetId, $state, $est);
                $kept[] = 'limit';
            }
            return $this->save($datasetId, $state->with(['pending' => self::reviewPending($step, $est, $crosses, $sums)
                + array_diff_key($state->pending, array_flip($kept))]));
        });
    }

    /** The SearchState limit a Setup budget key sets (max_cycles: max_passes), or null. */
    public static function limitOf(string $budgetKey): ?string
    {
        if (in_array($budgetKey, self::LIFTED, true)) { return $budgetKey; }
        $limit = array_search($budgetKey, self::BUDGET_KEYS, true);
        return $limit === false ? null : (string) $limit;
    }

    /**
     * What a halted pass did after it was folded in (RunCoordinator::recordHaltShortfall): the credits
     * it spent after its last event, added to that pass's log and the search's total, and the
     * rows it merged and fields it filled, set on its log (rule 8 reads them). No-op when the pass
     * isn't folded into the current search (its later fold reads them from the run).
     */
    public function addLateTotals(string $datasetId, string $runId, float $credits, int $merged = 0, int $filled = 0): void
    {
        $this->locked($datasetId, function () use ($datasetId, $runId, $credits, $merged, $filled): void {
            $state = $this->load($datasetId);
            if ($state === null || !isset($state->passLog[$runId])) {
                return;
            }
            $log = $state->passLog;
            $entry = $log[$runId];
            $log[$runId]['credits'] = (float) $entry['credits'] + max(0.0, $credits);
            $log[$runId]['merged'] = max((int) ($entry['merged'] ?? 0), $merged);
            $log[$runId]['filled'] = max((int) ($entry['filled'] ?? 0), $filled);
            if ($log === $state->passLog) {
                return;
            }
            $this->save($datasetId, $state->with(['passLog' => $log, 'credits' => $state->credits + max(0.0, $credits)]));
        });
    }

    /**
     * The search has spent its hard credit cap, or all but a fraction of a credit of it: nothing
     * more is fetched for it, a fill included (a page costs whole credits, so any read would go
     * past the cap).
     */
    public static function creditCapReached(SearchState $state): bool
    {
        return SearchState::creditsLimited($state->limits) && (float) $state->limits['max_credits'] - $state->credits < 1.0;
    }

    public function finish(string $datasetId): SearchState
    {
        $state = $this->locked($datasetId, function () use ($datasetId): SearchState {
            $state = $this->requireState($datasetId);
            if ($state->status === 'done') {
                return $state;
            }
            if ($this->activePass($datasetId) === null) { $this->releaseUnstarted($datasetId, $state); }
            if (is_array($state->pending['fill'] ?? null)) {
                return $this->save($datasetId, $state->with(['status' => 'done', 'pending' => null]));   // the fill is declined; the search stays as it ended
            }
            return $this->save($datasetId, $state->with(['status' => 'done', 'stopReason' => 'finished_by_user', 'pending' => null]));
        });
        $this->finishRefresh($datasetId, $state);
        return $state;
    }

    /**
     * @param bool $review the person pressed Find more: the plan-ready card first (asksFirst); the scheduler's repeats only ask past the limit
     * @param bool $ask with $review, the plan-ready card always, whatever asksFirst says (a change just applied: the person sees its plan first)
     */
    public function findMore(string $datasetId, bool $review = false, bool $ask = false, ?array $refresh = null): SearchState
    {
        $ready = null;
        $result = $this->locked($datasetId, function () use ($datasetId, $review, $ask, $refresh, &$ready): SearchState {
            $this->requireApprovedPlan($datasetId);
            $current = $this->load($datasetId);
            if ($current !== null && ($this->activePass($datasetId) !== null || self::waitsForSlot($current))) {
                return $current;   // a pass is running, or one waits for a slot (PassSlots)
            }
            // With refresh_core on, Find more and a scheduled repeat are a refresh session (Refresh\RefreshSessions): it reads the
            // dataset's proven sources again first and tells what changed. An earlier one that ended untold is told first.
            $refreshing = $this->refreshes();
            if ($refreshing !== null && $current?->refresh !== null) { $this->finishRefresh($datasetId, $current, true); }
            $asRefresh = $refreshing !== null ? ['refresh' => $refresh ?? \App\Lib\Harvester\Refresh\RefreshSessions::stateFor('find_more')] : [];
            // The saved budget wins; limits it doesn't set keep the previous search's values, except
            // Go-ahead overrides of the approval threshold, which revert to the defaults.
            $defaults = SearchState::defaultLimits();
            $limits = array_replace($current?->limits ?? [],
                ['ask_credits' => $defaults['ask_credits'], 'ask_ai_usd' => $defaults['ask_ai_usd'], 'ask_seconds' => $defaults['ask_seconds']],
                $this->savedLimits($this->runs()->getDataset($datasetId)));
            if ($current !== null && $this->isMoneySearch($datasetId, $current)) {
                // A search made over the API: a new session of it holds before its first pass with a decision (its guard, its key
                // entry and its spend ceiling's remainder are its own); the last session's allowance does not go with it.
                $limits = array_replace(array_diff_key($limits, array_flip([...self::MONEY_LIMITS, 'allowance_credits'])),
                    $this->nextSessionMoneyLimits($datasetId, $current));
                $state = SearchState::fresh($limits)->with(['status' => 'running', 'freshReads' => true] + $asRefresh);
                if ($refreshing !== null) { $refreshing->begin($datasetId, $state->id); }
                $state = $this->save($datasetId, $state);
                return $this->save($datasetId, $state->with(['status' => 'waiting', 'pending' => $this->decisionPending($datasetId, $state, 'first_pass')]));
            }
            // Find more exists to find changes: it reads pages fresh, not from the saved copies.
            $state = SearchState::fresh($limits)->with(['status' => 'running', 'freshReads' => true] + $asRefresh);
            // A refresh session's "before": the rows as they are now, its changes told against them.
            if ($refreshing !== null) { $refreshing->begin($datasetId, $state->id); }
            // Its first pass is expected to take what the dataset's passes took (detail pages
            // included) plus the detail pages its earlier rows still need, as much of it as fits in
            // a pass's caps: past the approval threshold, it asks first, saying what finishing
            // all of it takes.
            $est = $this->runs()->nextRunEstimate($datasetId, true);
            $ds = $this->runs()->getDataset($datasetId);
            $basis = $this->limitCredits($ds);
            [$crosses, $sums] = $est !== null ? $basis->crossing($ds, $state, (float) $est['credits'], (float) ($est['llm_usd'] ?? 0)) : [null, null];
            if ($review && ($ask || $crosses !== null || $this->asksFirst($datasetId, $state, $est, $basis))) {
                return $ready = $this->save($datasetId, $state->with(['status' => 'waiting',
                    'pending' => self::reviewPending('Find more', $est, $crosses, $sums)]));
            }
            if ($crosses !== null) {
                return $this->save($datasetId, $state->with(['status' => 'waiting', 'pending' => [
                    'step' => 'Find more', 'est_credits' => (float) $est['credits'], 'est_seconds' => (float) $est['seconds'], 'crosses' => $crosses,
                    'llm_usd' => (float) $est['llm_usd'], 'to_finish' => $est['to_finish'] ?? null,
                ] + self::keptSums($crosses, $sums)]));
            }
            $state = $this->save($datasetId, $state);
            $this->launch($datasetId, $state->id);
            return $this->load($datasetId);
        });
        if ($ready !== null) { $this->announceReady($datasetId, $ready); }
        return $result;
    }

    /**
     * Start searching from outside the search controls (Setup's "Approve & run", the scheduler):
     * Find more on a finished search (keeps its limits), otherwise begin a fresh one — no search
     * yet, a failed planning, or a stopped one. No-op while a pass is active.
     */
    public function start(string $datasetId, bool $scheduled = false, ?string $occurrence = null): SearchState
    {
        return $this->locked($datasetId, function () use ($datasetId, $scheduled, $occurrence): SearchState {
            return $this->load($datasetId)?->status === 'done'
                ? $this->findMore($datasetId, false, false, \App\Lib\Harvester\Refresh\RefreshSessions::stateFor($scheduled ? 'schedule' : 'find_more', $occurrence))
                : $this->begin($datasetId, [], $scheduled);
        });
    }

    /** Refresh sessions, when the switch is on and the service keeps them (Refresh\RefreshSessions); null otherwise. */
    private function refreshes(): ?\App\Lib\Harvester\Refresh\RefreshSessions
    {
        return \App\Lib\Harvester\Refresh\RefreshSessions::on() ? $this->runs()->refresh() : null;
    }

    /**
     * A refresh session that ended (done or stopped), or that a new one replaces ($replaced), is told: its change set, its
     * values written, its versions kept (once; RefreshSessions::finish). Never fails the caller.
     */
    private function finishRefresh(string $datasetId, SearchState $state, bool $replaced = false): void
    {
        if ($state->refresh === null || (!$replaced && !in_array($state->status, ['done', 'stopped'], true))) { return; }
        try {
            $this->runs()->refresh()?->finish($datasetId, $state, $replaced);
        } catch (\Throwable $e) {
            error_log('SJ refresh: the change set of ' . $datasetId . ' was not told: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    // ─── Decision rules 3–9 (rules 1–2 and 10 live in afterPass) ─────────────

    private function decide(string $datasetId, SearchState $state, Run $pass): SearchState
    {
        $stopped = fn(string $reason) => $state->with(['status' => 'stopped', 'stopReason' => $reason, 'pending' => null]);
        $done    = fn(string $reason) => $state->with(['status' => 'done', 'stopReason' => $reason, 'pending' => null]);
        // A search saved before its limits were kept coherent (budgeted) reads them as they are now.
        $state = $state->with(['limits' => self::budgeted($state->limits)]);
        $l = $state->limits;

        // 3. The worker died: failed, or reaped before it could finalize.
        $reapedUnfinished = $pass->haltReason === 'interrupted' && !isset($pass->summary['stopReason']);
        if ($pass->status === RunStatus::Failed || $reapedUnfinished) {
            // Out of memory on a page: said as such, with the page's host (the page is read light next time).
            if ($pass->haltReason === WorkerFailure::OUT_OF_MEMORY) {
                $host = (string) ($pass->summary['failed_host'] ?? '');
                return $state->with(['status' => 'stopped', 'error' => WorkerFailure::OUT_OF_MEMORY, 'errorDetail' => $host !== '' ? $host : null, 'pending' => null]);
            }
            // Every other way a worker dies is said in plain words too (Service\SearchCopy): an internal error (a
            // fatal error, an exception nothing caught: with the page's host), a provider key missing on the
            // server, else a worker that ended without a word (killed, the server restarted: reaped).
            if ($pass->haltReason === WorkerFailure::WORKER_ERROR) {
                $host = (string) ($pass->summary['failed_host'] ?? '');
                return $state->with(['status' => 'stopped', 'error' => WorkerFailure::WORKER_ERROR, 'errorDetail' => $host !== '' ? $host : null, 'pending' => null]);
            }
            if ($pass->haltReason === 'missing_env') {
                return $state->with(['status' => 'stopped', 'error' => 'missing_env', 'pending' => null]);
            }
            return $state->with(['status' => 'stopped', 'error' => 'worker_died', 'pending' => null]);
        }
        // 3b. Hosted: the AI provider refused ScourJet's key (AiRefusal): nothing more can be read.
        // A limit the pass reached stands (Pass\PassFinalizer::LIMITS): the rules below decide on it; the next pass, if any, is refused before it reads.
        if ((!empty($pass->summary['aiRefused']) || $pass->haltReason === 'ai_refused') && \App\Lib\Account\Edition::isHosted()
            && !in_array($pass->summary['stopReason'] ?? null, ['target_rows', 'max_credits', 'credit_cap'], true)) {
            return $state->with(['status' => 'stopped', 'error' => 'ai_refused', 'pending' => null]);
        }
        // 3c. Either edition: the AI provider could not serve the pass's reads and it found nothing (Pass\PassFinalizer:
        // ai_unavailable). No pass without progress: the search stops saying so, its sources open, and runs again (Retry, Find
        // more, its next scheduled run); never done or used up on it.
        if ($pass->haltReason === 'ai_unavailable') {
            return $state->with(['status' => 'stopped', 'error' => 'ai_unavailable', 'pending' => null]);
        }
        // 4. Engine plateau halt. Not while the AI provider was down for the pass (its sources were left unread, not dry:
        // CampaignOrchestrator): the search goes on, and its next pass ends ai_unavailable if the provider is still down.
        if (($pass->summary['stopReason'] ?? null) === 'unproductive_sources' && empty($pass->summary['aiUnavailable']['down'])) {
            return $done('plateau');
        }
        // 4b. Hosted: the pass reached the AI cap of one pass (a debit carries at most $25 of AI).
        if (!empty($pass->summary['aiCapReached']) && \App\Lib\Account\Edition::isHosted()) {
            return $stopped('ai_cap');
        }
        // 4c. Hosted: the gateway said the account's ScourJet key reached its monthly cap.
        if (($limit = self::passLimitStop($pass)) !== null) {
            return $stopped($limit);
        }
        // 5. Monthly carryforward cap.
        if ($pass->haltReason === 'credit_cap') {
            return $stopped('monthly_cap');
        }
        // 6. Out of provider credits (cached balance only; only when a key is configured).
        // Hosted: the account can't cover the next pass, or owes credits (top up to continue).
        // A key at its monthly cap or a blocked account stops it too, with that as the reason.
        if ($this->outOfCredits($datasetId)) {
            return $stopped('out_of_credits');
        }
        if (\App\Lib\Account\Edition::isHosted()
            // Read now: right after this pass's own debit, never on a balance read before it (a read on its way then is not kept).
            && ($why = \App\Lib\Edition\Extensions::billing()->passRefusal($this->runs()->getDataset($datasetId), $this->runs(), true)) !== null) {
            // A balance that cannot be read is no short one: the search waits for a decision, never stopped on it (review N1).
            return $why === 'unavailable' ? $this->balanceUnknown($datasetId, $state) : $stopped(self::hostedStopReason($why));
        }
        // 6b. Monthly LLM budget spent (workspace ceiling, or this search's own limit): no more
        // auto-continued passes until next month or a higher budget.
        $llm = $this->runs()->llmBudget()?->reason($datasetId);
        if ($llm !== null) {
            return $stopped($llm);
        }
        // 7. Hard caps.
        // The row limit counts the confirmed rows kept (KeptRows): cut rows, leads and unconfirmed rows are none of them.
        // A row limit the person lifted (SearchState::NO_ROW_LIMIT) never ends it.
        $rowCap = SearchState::rowLimit($l);
        if ($rowCap !== null && ($state->kept ?? $state->rows) >= $rowCap) { return $done('max_rows'); }
        $allowance = \App\Lib\Harvester\Money\SearchMoney::hasAllowance($state) && $this->money !== null;
        // The credits this search's credit limits count, for this decision (LimitCredits: hosted the AI too, at the account's rate;
        // the page credits when the balance cannot be read, as before).
        $ds = $this->runs()->getDataset($datasetId);
        $basis = $this->limitCredits($ds);
        // A search with an allowance: its spend ceiling (page and AI together, the guard's record) instead of the credit cap,
        // which an allowance's passes are kept inside by their guard (it waits for more allowance, rule 9).
        if ($allowance && $this->ceilingReached($datasetId, $state)) { return $done('max_credits'); }
        // At its credit limit (spent, or what it leaves pays for too few page reads to start a pass worth it: such a pass would
        // read a page or two and stop on its cap), a search the person runs asks before going on (rule 9), never ends on it:
        // its limit is the budget they gave it (budgeted), unless a rule below ends it anyway.
        // A credit limit the person lifted (SearchState::NO_CREDIT_LIMIT) is never reached: the account's balance and plan stop it (6).
        $atLimit = !$allowance && SearchState::creditsLimited($l) && ($basis->capReached($ds, $state) || self::limitLeavesTooLittle($ds, $state, $basis));
        // The search's limits are the person's: its rows (above), its credits (asked at, rule 9) and its time limit. The count of
        // passes is a guardrail only (SearchState::MAX_PASSES, against a loop that never ends), never a setting of theirs.
        if ($state->passes >= (int) $l['max_passes'])         { return $done('max_passes'); }
        if ($state->activeSeconds >= (int) $l['max_seconds']) { return $done('max_time'); }   // the run's time limit (TimeLimit)
        // 8. The last two passes made no progress: no rows added and no empty field filled. A pass the AI provider could not
        // serve (marked in the log, fold()) is no pass without progress: it is not counted.
        $recent = array_slice(array_values(array_filter($state->passLog, static fn(array $p): bool => empty($p['ai_unavailable']))), -2);
        if (count($recent) === 2 && !self::progressed($recent[0]) && !self::progressed($recent[1])) {
            return $done('exhausted');
        }
        // 9 (a search with an allowance). It asks by its allowance, never by the approval thresholds: it goes on while
        // its spend guard leaves at least the smallest useful pass, else waits for more (a paid run ends allowance_spent).
        if ($allowance) {
            // A pass its guard refused a step ended for its allowance: the next one would meet the same refusal at once.
            return $this->allowanceShort($datasetId, $state, !empty($pass->summary['allowanceRefused'])) ?? $state->with(['status' => 'running', 'pending' => null]);
        }
        // 9. Ask before the next pass would cross the approval threshold. The next pass is expected
        // to read as many pages as the recent ones (detail pages included), at the measured
        // credits per page; a search whose passes recorded no pages expects their average. One estimate
        // (Estimates::nextRun), the one Retry and the plan-ready card say: its credits, time and AI.
        // The search as decided on, its latest run in it (not saved yet), so the estimate and what finishing takes read it too.
        $est        = $this->runs()->nextRunEstimate($datasetId, false, $state);
        // The limit leaves the next run less than a whole pass: the run it asks about is the whole pass (Estimates past_limit),
        // as Go ahead raises the limit past it. Never a pass started on what the limit leaves, read short and asked again.
        if (is_array($est['past_limit'] ?? null)) { $est = array_replace($est, array_intersect_key($est['past_limit'], ['credits' => 1, 'seconds' => 1, 'pages' => 1, 'llm_usd' => 1])); }
        $estCredits = (float) ($est['credits'] ?? 0.0);
        $estSeconds = (float) ($est['seconds'] ?? 0.0);
        $estAi      = (float) ($est['llm_usd'] ?? 0.0);
        // It asks at the credit budget the person gave it, and at nothing else they did not set (no AI-dollar or time
        // checkpoint of its own: the time limit ends it, rule 7). The credits count as LimitCredits does (hosted the AI too).
        [$crosses, $sums] = $basis->crossing($ds, $state, (float) $estCredits, round($estAi, 4));
        if ($crosses === null && $atLimit) { $crosses = 'credits'; }
        if ($crosses !== null) {
            return $state->with(['status' => 'waiting', 'pending' => [
                'step' => 'Pass ' . ($state->passes + 1), 'est_credits' => $estCredits,
                'est_seconds' => $estSeconds, 'est_ai_usd' => round($estAi, 4), 'crosses' => $crosses,
            ] + (isset($est['to_finish']) ? ['to_finish' => $est['to_finish']] : []) + self::keptSums($crosses, $sums)]);
        }
        // 10. Keep going.
        return $state->with(['status' => 'running', 'pending' => null]);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * The search's limits with its credit limit the budget the person gave it: its hard cap (max_credits) never below its "ask
     * me past" limit (ask_credits), so the search asks there and never ends short of it on a cap they did not set (seen live:
     * 20,000 typed on the home form's "Ask me past", the hidden cap left at 3,000 ended the search with no question). A search
     * made over the API keeps its own (its allowance, its ceiling, its first pass held).
     * @param array<string, mixed> $limits @return array<string, mixed>
     */
    public static function budgeted(array $limits): array
    {
        foreach (['allowance_credits', 'hold_first_pass', 'ceiling_credits', 'no_approvals', 'guard_id'] as $k) {
            if (!empty($limits[$k])) { return $limits; }
        }
        if (!is_numeric($limits['ask_credits'] ?? null) || !is_numeric($limits['max_credits'] ?? null)) { return $limits; }
        if ((int) $limits['ask_credits'] > (int) $limits['max_credits']) { $limits['max_credits'] = (int) $limits['ask_credits']; }
        return $limits;
    }

    /**
     * The limits $given over $limits, the credit limits kept together with the one given winning, as Setup has it: a cap given
     * under "Ask me past" (none given) brings "Ask me past" down to it; otherwise the cap rises to "Ask me past" (budgeted).
     * @param array<string, mixed> $limits @param array<string, mixed> $given @return array<string, mixed>
     */
    public static function withGiven(array $limits, array $given): array
    {
        $out = array_replace($limits, $given);
        if (is_numeric($given['max_credits'] ?? null) && !isset($given['ask_credits'])
            && (int) ($out['ask_credits'] ?? SearchState::defaultLimits()['ask_credits']) > (int) $given['max_credits']) {
            $out['ask_credits'] = (int) $given['max_credits'];
        }
        return self::budgeted($out);
    }

    /** The fewest page reads what the credit limit leaves must pay for before a pass starts on it (decide, rule 7). */
    public const MIN_PASS_READS = 3;

    /**
     * Whether what the search's credit limit leaves pays for fewer than MIN_PASS_READS page reads at what a read cost so far
     * in it: its passes' page credits and AI, as the limit counts them ($basis), over the pages they read. Seen live: on the
     * last hundred credits or so of a limit, passes read one page each and found nothing. False before a pass read a page.
     */
    private static function limitLeavesTooLittle(Dataset $ds, SearchState $s, LimitCredits $basis): bool
    {
        $pages = 0;
        $credits = 0.0;
        $usd = 0.0;
        foreach ($s->passLog as $e) {
            $pages += (int) ($e['pages'] ?? 0);
            $credits += (float) ($e['credits'] ?? 0);
            $usd += (float) ($e['llm_usd'] ?? 0);
        }
        if ($pages <= 0 || $credits <= 0.0) { return false; }
        $left = (float) $s->limits['max_credits'] - $basis->spent($ds, $s);
        return $left < self::MIN_PASS_READS * $basis->estimate($credits, $usd) / $pages;
    }

    /**
     * Start a pass. In inline mode startRun runs the pass and its afterPass calls back in here;
     * that nested call only queues, and the outermost call drains the queue iteratively.
     */
    private function launch(string $datasetId, string $searchId, ?array $fill = null): void
    {
        $this->queue[$datasetId] = [$searchId, $fill];
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        try {
            while ($this->queue !== []) {
                $ds  = (string) array_key_first($this->queue);
                [$sid, $fill] = $this->queue[$ds];
                unset($this->queue[$ds]);
                // Hosted: a pass the account's balance can't cover never starts.
                if (\App\Lib\Account\Edition::isHosted()
                    && ($why = \App\Lib\Edition\Extensions::billing()->passRefusal($this->runs()->getDataset($ds), $this->runs())) !== null) {
                    $state = $this->load($ds);
                    if ($state !== null && $state->id === $sid && $state->status === 'running') {
                        // A balance that cannot be read: the pass does not start and the search waits for its decision again (review N1).
                        $this->save($ds, $why === 'unavailable' ? $this->balanceUnknown($ds, $state)
                            : $state->with(['status' => 'stopped', 'stopReason' => self::hostedStopReason($why), 'pending' => null]));
                    }
                    // A pass reserved on its key (approved, or queued for a slot) that will not start gives its reservation back.
                    if ($state !== null && $this->activePass($ds) === null) { $this->releaseUnstarted($ds, $state); }
                    continue;
                }
                // A search with an allowance whose last pass ended without its fold (a crash after its end, before its search was
                // saved, or its process still in its pass end): its number is never run twice. Its fold is first (it settles its
                // key entry and decides), once its own process is done with it or long gone; until then nothing starts here.
                if (($orphan = $this->unfoldedPassOf($ds, $sid)) !== null) {
                    if (!RunCoordinator::pendingFilters($orphan) && $this->runs()->passEndFoldable($orphan)) { $this->runs()->foldOrphan($orphan); }
                    continue;
                }
                // A search with an allowance: no pass starts under the smallest useful one (it waits for more allowance).
                if (($short = $this->allowanceShortNow($ds, $sid)) !== null) {
                    $this->save($ds, $short);
                    continue;
                }
                // Self-hosted maintenance (`scourjet maintenance on`: an upgrade, a backup): no pass starts, the search stops
                // with that said, and Resume works once the update is done. Nothing started, and no slot is taken.
                if (!\App\Lib\Account\Edition::isHosted() && \App\Lib\Local\Maintenance::app()->isOn()) {
                    $state = $this->load($ds);
                    if ($state !== null) { $this->releaseUnstarted($ds, $state); }
                    if ($state !== null && $state->id === $sid && $state->status === 'running') {
                        $this->save($ds, $state->with(['status' => 'stopped', 'error' => 'maintenance', 'pending' => null]));
                    }
                    continue;
                }
                // Over the limit on passes running at once (PassSlots): not started, queued until a slot is free.
                if ($this->slots !== null) {
                    $full = $this->slots->reserve($ds);
                    $state = $this->load($ds);
                    if ($full !== null) {
                        if ($state !== null && $state->id === $sid && $state->status === 'running') {
                            $this->slots->enqueue($ds, $full);
                            $this->save($ds, $state->with(['queued' => ['by' => $full, 'since' => (int) ($state->queued['since'] ?? Clock::now())]
                                + ($fill !== null ? ['fill' => array_values($fill)] : [])]));
                            $this->kick = true;
                        }
                        continue;
                    }
                    if ($state?->queued !== null) {
                        $this->save($ds, $state->with(['queued' => null]));
                    }
                }
                try {
                    // A pass of the run (never a first look's) is the plan approved: the person's Proceed, or a start that needs
                    // none (a schedule, Start right away, an API decision). A look approves nothing (FirstLook).
                    if (!FirstLook::passNow($this->runs()->getDataset($ds), $fill !== null)) { $this->runs()->confirmPlan($ds); }
                    $this->runs()->startRun($ds, $sid, $fill);
                } catch (\App\Lib\Account\SearchesUnavailable) {
                    // Hosted and not ready (HostedReadiness, logged): the search stops with that said,
                    // and no worker was started. Retry works once the server is ready.
                    $state = $this->load($ds);
                    if ($state !== null) { $this->releaseUnstarted($ds, $state); }
                    if ($state !== null && $state->id === $sid && $state->status === 'running') {
                        $this->save($ds, $state->with(['status' => 'stopped', 'error' => 'unavailable', 'pending' => null]));
                    }
                    continue;
                } catch (\Throwable $e) {
                    $state = $this->load($ds);
                    if ($state !== null && $this->activePass($ds) === null) { $this->releaseUnstarted($ds, $state); }
                    if ($state !== null && $state->id === $sid && $state->status === 'running') {
                        $this->save($ds, $state->with(['status' => 'stopped', 'error' => 'start_failed']));
                    }
                    throw $e;
                } finally {
                    $this->slots?->release($ds);   // the run is saved as queued now: it holds the slot itself
                }
            }
        } finally {
            $this->draining = false;
            $this->queue = [];
        }
    }

    /**
     * Tell the user the search ended on its own, or stopped to ask before its next pass (the
     * decision rules did it; a user's Stop or Finish isn't announced). The notification carries
     * the search's totals, not one pass's.
     */
    private function notifyEnded(string $datasetId, SearchState $state, Run $last): void
    {
        // A refresh session that ended: its changes are told before the search's end is announced.
        $this->finishRefresh($datasetId, $state);
        $event = match (true) {
            $state->status === 'waiting'              => 'needs_decision',
            $state->error !== null                    => 'run_failed',
            $state->stopReason === 'plateau'          => 'plateau',
            $state->status === 'stopped'              => 'cap_halt',
            default                                   => 'run_complete',
        };
        $run = $last->toArray();
        // The rows it found as the table shows them (ResultRows), and how many are confirmed (what the export has by default):
        // never the leads the pass ends held past the row limit, nor the rows a check cut, which its passes stored and
        // $state->rows counts.
        $found = $this->foundBy($datasetId, $state);
        $run['summary'] = array_replace((array) ($run['summary'] ?? []), [
            'newRows' => $found['rows'], 'confirmedRows' => $found['confirmed'], 'credits' => $state->credits, 'passes' => $state->passes, 'stopReason' => $state->stopReason,
            // The columns no result has a value in (a criterion's column nothing could read): said plainly with the finish.
            'emptyColumns' => ResultRows::emptyColumns($this->runs()->getDataset($datasetId), $this->runs()->rows($datasetId, ['includeCut' => true])),
        ]);
        $this->runs()->notifySearchEvent($event, $datasetId, $run);
    }

    /**
     * The results the search's own passes found (ResultRows), as the table has them now: its passes' rows not cut, and how
     * many of them are confirmed. @return array{rows: int, confirmed: int}
     */
    private function foundBy(string $datasetId, SearchState $state): array
    {
        $cycles = [];
        foreach ($this->runs()->runs($datasetId) as $r) {
            if (($r->summary['search_id'] ?? null) === $state->id) { $cycles[] = $r->cycle; }
        }
        return ResultRows::countsOfCycles($this->runs()->rows($datasetId, ['includeCut' => true]), $cycles);
    }

    /** Cancel the active pass (if any) with $reason and fold whatever it did into the totals. */
    private function cancelActive(string $datasetId, SearchState $state, string $reason): SearchState
    {
        $active = $this->activePass($datasetId);
        if ($active === null) {
            return $state;
        }
        $this->runs()->cancelRun($active->id, $reason);
        $this->kick = $this->slots !== null;
        // The pass was cut short: the AI it used so far is billed as any pass's is (its afterPass will find it folded), and
        // an old record's planning with it, once. Debited now, before anything slow.
        $cancelled = $this->billStopped($datasetId, $active->id);
        if (($active->summary['search_id'] ?? null) !== $state->id) {
            return $state;
        }
        // Its end-of-pass filters (the row-kind net's AI among them) run in a process of their own once this request has
        // folded the pass and let go of the lock: their AI is debited apart, and that process settles the key entry (its
        // worker's open reservations were settled at their worst), the filters' AI booked in it. The Stop takes effect now.
        $cancelled = $this->runs()->beginPassEndJob($cancelled, 'stop');
        $this->passEndsToStart[] = $cancelled->id;
        return $this->save($datasetId, $this->fold($datasetId, $state, $cancelled));
    }

    /**
     * A pass the person stopped or paused, billed once: the AI it used so far recorded on it (RunService::billStoppedPass)
     * and, hosted, debited (with an old record's planning not charged yet: HostedPassBilling::settle, by its pass id). Its
     * end-of-pass filters come after, with a debit of their own (RunService::runPassEndJob).
     */
    private function billStopped(string $datasetId, string $runId): Run
    {
        $run = $this->runs()->getRun($runId);
        try {
            $run = $this->runs()->billStoppedPass($runId);
            $planningUsd = $this->runs()->chargePlanning($datasetId, $run->id);
            // Its own debit only: the Stop returns at once (other debits due are sent by the retry, on its schedule).
            if (\App\Lib\Account\Edition::isHosted()) { \App\Lib\Edition\Extensions::billing()->passSettle($this->runs()->getDataset($datasetId), $run, $planningUsd); }
        } catch (\Throwable $e) {
            // Never stops the stop: the pass is folded all the same; its AI is in its events for staff.
            error_log('SJ billing the stopped pass ' . $runId . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
        return $run;
    }

    /** Totals with $pass added and logged (no-op if already folded). */
    private function fold(string $datasetId, SearchState $state, Run $pass): SearchState
    {
        if (isset($state->passLog[$pass->id])) {
            return $state;
        }
        $s = $pass->summary;
        // A pass that finalized carries its own totals; a cancelled/reaped one is measured from disk.
        $rows = isset($s['newRows']) ? (int) $s['newRows'] : count(array_filter(
            $this->runs()->rows($datasetId, ['includeCut' => true]),
            static fn($r) => $r->cycle === $pass->cycle,
        ));
        $credits = isset($s['credits']) ? (float) $s['credits'] : array_sum(array_map(
            static fn($e) => (float) $e->credits,
            $this->runs()->runEvents($pass->id),
        ));
        $start = $pass->startedAt ? strtotime($pass->startedAt, Clock::now()) : false;
        $end   = $pass->finishedAt ? strtotime($pass->finishedAt, Clock::now()) : Clock::now();
        $seconds = ($start !== false && $end !== false) ? max(0, $end - $start) : 0;

        $this->runs()->forgetAiTally($pass->id);   // billed from now on: a killed worker's tally file goes
        $log = $state->passLog;
        $log[$pass->id] = ['rows' => $rows, 'credits' => (float) $credits, 'seconds' => $seconds, 'pages' => (int) ($s['pages'] ?? 0),
            'merged' => (int) ($s['merged'] ?? 0), 'filled' => (int) ($s['filled'] ?? 0), 'detail_pages' => (int) ($s['detailPages'] ?? 0)]
            + (isset($s['llmUsd']) ? ['llm_usd' => round((float) $s['llmUsd'], 6)] : [])
            + (!empty($s['recipes']) ? ['recipes' => array_intersect_key((array) $s['recipes'], ['layouts' => 1, 'pages' => 1, 'spot_checks' => 1, 'agreed' => 1])] : [])
            // The AI provider could not serve it (refused, or unavailable: Pass\PassFinalizer) and it found nothing: rule 8 never
            // counts it. A pass that found rows or filled fields before a refusal is a pass with progress, as any other.
            + ((in_array($pass->haltReason, ['ai_refused', 'ai_unavailable'], true) || !empty($s['aiRefused'])) && $rows === 0 && (int) ($s['filled'] ?? 0) === 0
                ? ['ai_unavailable' => true] : []);
        return $state->with([
            'passes'        => $state->passes + 1,
            'credits'       => $state->credits + $credits,
            'rows'          => $state->rows + $rows,
            'kept'          => KeptRows::count($this->runs()->rows($datasetId), $this->runs()->getDataset($datasetId)->schema),
            'activeSeconds' => $state->activeSeconds + $seconds,
            'passLog'       => $log,
        ]);
    }

    /** A pass made progress when it added rows or filled at least one empty field (a merge that filled one counts). */
    private static function progressed(array $logged): bool
    {
        return (int) ($logged['rows'] ?? 0) > 0 || (int) ($logged['filled'] ?? 0) > 0;
    }

    /**
     * What a finished search found and what could come next (SearchState::$summary): the rows
     * kept (cut rows left out), how filled each field is, the frontier's sources per host, how
     * many are still open, and plain suggestions (SearchCopy::summaryNext).
     */
    private function summarize(string $datasetId, SearchState $state): array
    {
        $ds = $this->runs()->getDataset($datasetId);
        $rows = $this->runs()->rows($datasetId);
        $fields = [];
        $labels = [];
        foreach ($ds->schema as $f) {
            $name = (string) (is_array($f) ? ($f['name'] ?? '') : $f);
            if ($name === '') { continue; }
            $filled = 0;
            foreach ($rows as $r) {
                if (RowPages::isVerified($r, $name)) { $filled++; }   // an unverified value counts for nothing
            }
            $fields[$name] = ['filled' => $filled, 'total' => count($rows)];
            $labels[$name] = Workbook::label($name);
        }
        // Sources are hosts, as on the Sources tab: web searches (host '') read no host's pages.
        $hosts = array_values(array_filter(Frontier::hostTotals($this->runs()->frontier($datasetId)), static fn(array $h): bool => $h['host'] !== ''));
        $sources = array_map(static fn(array $h): array => array_intersect_key($h, array_flip(['host', 'state', 'pages', 'new', 'merged', 'credits'])), $hosts);
        return [
            'entities' => count($rows),
            'fields' => $fields,
            'sources' => $sources,
            'open_sources' => count(array_filter($hosts, static fn($h) => $h['state'] === Cursor::OPEN)),
            'detail_pages' => array_sum(array_map(static fn(array $p): int => (int) ($p['detail_pages'] ?? 0), $state->passLog)),
            'next' => SearchCopy::summaryNext($state->stopReason, $hosts, $fields, $labels),
        ] + self::recipeTotals($state->passLog);
    }

    /** The passes' learned-recipe reads together (none: nothing), for the summary. @return array{recipes?: array{layouts: int, pages: int, spot_checks: int, agreed: int}} */
    private static function recipeTotals(array $passLog): array
    {
        $t = ['layouts' => 0, 'pages' => 0, 'spot_checks' => 0, 'agreed' => 0];
        foreach ($passLog as $p) {
            foreach ($t as $k => $_) {
                $v = (int) ($p['recipes'][$k] ?? 0);
                $t[$k] = $k === 'layouts' ? max($t[$k], $v) : $t[$k] + $v;
            }
        }
        return $t['pages'] + $t['spot_checks'] > 0 ? ['recipes' => $t] : [];
    }

    private function outOfCredits(string $datasetId): bool
    {
        if ($this->credits === null) {
            return false;
        }
        try {
            $b = $this->credits->peek($this->runs()->getDataset($datasetId)->workspaceId);
        } catch (\Throwable) {
            return false;
        }
        return !empty($b['hasKey']) && is_numeric($b['remaining'] ?? null) && $b['remaining'] <= 0;
    }

    /**
     * The limits the dataset's saved budget sets (positive values only; 0 or absent = not set).
     * Setup writes these, so a saved value takes effect from the next run (begin / findMore). The
     * active search's limits change only through approve().
     */
    private function savedLimits(Dataset $ds): array
    {
        return self::limitsOfBudget($ds->budget);
    }

    /**
     * The search limits a dataset budget sets (positive values only; 0 or absent = not set), and always the run's time limit:
     * the one it sets, else the default (TimeLimit::ofBudget), so a new run never carries an earlier run's. Whether the row and
     * credit limits are lifted is always said (true or false), so a limit set again replaces an earlier session's lifted one.
     * @param array<string, mixed> $budget @return array<string, int|bool>
     */
    public static function limitsOfBudget(array $budget): array
    {
        $out = [];
        foreach (self::BUDGET_KEYS as $limit => $key) {
            $v = $budget[$key] ?? null;
            if (is_numeric($v) && $v > 0) { $out[$limit] = (int) $v; }
        }
        foreach (self::LIFTED as $k) { $out[$k] = !empty($budget[$k]); }
        return ['max_seconds' => TimeLimit::ofBudget($budget)] + $out;
    }

    private function activePass(string $datasetId): ?Run
    {
        foreach ($this->runs()->runs($datasetId) as $r) {
            if (in_array($r->status, [RunStatus::Queued, RunStatus::Running], true)) {
                return $r;
            }
        }
        return null;
    }

    private function requireApprovedPlan(string $datasetId): void
    {
        if ($this->runs()->approvedPlan($datasetId) === null) {
            throw new \RuntimeException("No approved plan found for dataset: {$datasetId}");
        }
    }

    private function load(string $datasetId): ?SearchState
    {
        $raw = $this->runs()->getDataset($datasetId)->search;
        if (!isset($raw['id'], $raw['status'])) {
            return null;
        }
        // JSON storage drops the zero fraction (10.0 → 10); keep the estimates floats.
        if (isset($raw['pending']) && is_array($raw['pending']) && !isset($raw['pending']['decision_id'])) {
            foreach (['est_credits', 'est_seconds'] as $k) {
                if (isset($raw['pending'][$k])) { $raw['pending'][$k] = (float) $raw['pending'][$k]; }
            }
        }
        return SearchState::fromArray($raw);
    }

    private function requireState(string $datasetId): SearchState
    {
        return $this->load($datasetId) ?? throw new \RuntimeException("No search for dataset: {$datasetId}");
    }

    private function save(string $datasetId, SearchState $state): SearchState
    {
        if ($state->status !== 'running' && (FirstLook::of($state)['state'] ?? null) === FirstLook::RUNNING) {
            // A first look its search left before its pass ended (paused, stopped, its pass refused or never started): it is over,
            // and the next pass of the search, whenever it starts, is one of the run (FirstLook::running).
            $state = $state->with(['sample' => FirstLook::mark($state, FirstLook::SKIPPED)]);
        }
        if ((FirstLook::of($state)['state'] ?? null) === FirstLook::OFFERED && ($state->status !== 'waiting' || empty($state->pending['review']))) {
            // The card that offered a look is gone (Proceed, Cancel, planned again): the offer goes with it.
            $state = $state->with(['sample' => FirstLook::looks($state) !== [] ? FirstLook::mark($state, FirstLook::SKIPPED) : null]);
        }
        if ($state->queued !== null && $state->status !== 'running') {
            // Paused, stopped or finished while it waited for a slot: it waits no more.
            $state = $state->with(['queued' => null]);
            $this->slots?->dequeue($datasetId);
        }
        if ($state->status === 'done') {
            // Every way a search ends as done (its rules, Stop, Finish, a fill pass) leaves its summary.
            $state = $state->with(['summary' => $this->summarize($datasetId, $state)]);
        }
        if (($budgeted = self::budgeted($state->limits)) !== $state->limits) { $state = $state->with(['limits' => $budgeted]); }
        if (empty($state->limits['hold_first_pass'])) {
            $this->runs()->updateDataset($datasetId, ['search' => $state->toArray()]);
            return $state;
        }
        // A search made over the API: its money limits also on the dataset, so a new session of it always finds them, even
        // after its state was lost (a Start over that died between its wipe and its begin).
        $this->runs()->patchDataset($datasetId, static fn(Dataset $d): array => ['search' => $state->toArray()] + self::moneyOnDataset($d, $state));
        return $state;
    }

    /**
     * Run $fn holding the dataset's search lock, for search-state transitions made outside this
     * class (planning in PlanWorkflow, Clear rows in ReviewWorkflow, a halted pass in
     * RunCoordinator). Re-entrant within this process.
     */
    public function withLock(string $datasetId, callable $fn): mixed
    {
        return $this->locked($datasetId, $fn);
    }

    /** The lock file of a change to $datasetId on its way from a page (InFlight), beside its search lock. */
    public function inFlightFile(string $datasetId): string
    {
        return $this->lockDir . '/change-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $datasetId) . '.lock';
    }

    /**
     * Run $fn under $loop's search lock for the dataset; with no loop (no lock directory: tests,
     * tools) $fn runs directly. The record lock may be taken inside it, never the reverse.
     */
    public static function withLockOf(?self $loop, string $datasetId, callable $fn): mixed
    {
        return $loop !== null ? $loop->withLock($datasetId, $fn) : $fn();
    }

    /** Run $fn holding the dataset's search lock (re-entrant within this process). */
    private function locked(string $datasetId, callable $fn): mixed
    {
        if (isset($this->locks[$datasetId])) {
            return $fn();
        }
        LockOrder::beforeTaking('search');
        if (!is_dir($this->lockDir)) {
            @mkdir($this->lockDir, 0777, true);
        }
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $datasetId);
        // 'e' = close-on-exec: the lock must not leak into workers spawned while it is held.
        $h = fopen($this->lockDir . '/search-' . $safe . '.lock', 'ce');
        if ($h === false) {
            throw new \RuntimeException("Could not lock search for dataset: {$datasetId}");
        }
        if (\App\Lib\RequestDeadline::remaining() === null) {
            if (!flock($h, LOCK_EX)) { fclose($h); throw new \RuntimeException("Could not lock search for dataset: {$datasetId}"); }
        } else {
            // A request with a deadline (the API's): waited for until a second before it, then busy (review N2), never past it.
            while (!flock($h, LOCK_EX | LOCK_NB)) {
                if (\App\Lib\RequestDeadline::remaining() <= 1.0) {
                    fclose($h);
                    throw new SearchBusy("The search's lock is held by another process: {$datasetId}");
                }
                usleep(50_000);
            }
        }
        $this->locks[$datasetId] = $h;
        try {
            $result = $fn();
        } finally {
            unset($this->locks[$datasetId]);
            flock($h, LOCK_UN);
            fclose($h);
        }
        // Once no search lock is held: a slot may have come free, or a search was queued behind
        // others nobody started yet. Taking another search's lock inside this one could deadlock.
        if ($this->kick && $this->locks === [] && !$this->drainingQueue) {
            try {
                $this->startQueuedSearches();
            } catch (\Throwable $e) {
                error_log('SJ starting queued searches failed: ' . $e::class . ': ' . $e->getMessage());
            }
        }
        // The end-of-pass filters a Stop or Pause handed off start now, outside every search lock (in a process of their own).
        while ($this->locks === [] && $this->passEndsToStart !== []) {
            $this->runs()->dispatchPassEnd((string) array_shift($this->passEndsToStart));
        }
        return $result;
    }

    /**
     * Start the searches waiting for a slot (PassSlots), oldest first, while slots are free: after
     * a pass ends (this class does it once its lock is released) and on every scheduler tick. A
     * search that no longer waits (paused, stopped, deleted, or its pass started) leaves the list.
     *
     * @return int how many were started
     */
    public function startQueuedSearches(): int
    {
        $this->kick = false;
        if ($this->slots === null || $this->drainingQueue || $this->locks !== []) {
            return 0;
        }
        $this->drainingQueue = true;
        $started = 0;
        try {
            foreach ($this->slots->queued() as $datasetId) {
                try {
                    $r = $this->startQueued($datasetId);
                } catch (\Throwable $e) {
                    error_log('SJ starting queued search ' . $datasetId . ' failed: ' . $e::class . ': ' . $e->getMessage());
                    continue;
                }
                if ($r === 'started') { $started++; }
                elseif ($r === 'server') { break; }   // the server is full: nothing behind it can start either
            }
        } finally {
            $this->drainingQueue = false;
            $this->kick = false;
        }
        return $started;
    }

    /** @return 'started'|'server'|'account'|'gone' */
    private function startQueued(string $datasetId): string
    {
        return $this->locked($datasetId, function () use ($datasetId): string {
            try {
                $state = $this->load($datasetId);
            } catch (\Throwable) {
                $this->slots?->dequeue($datasetId);   // the search was deleted
                return 'gone';
            }
            if ($state === null || $state->status !== 'running' || $state->queued === null || $this->activePass($datasetId) !== null) {
                $this->slots?->dequeue($datasetId);
                if ($state?->queued !== null) { $this->save($datasetId, $state->with(['queued' => null])); }
                return 'gone';
            }
            $this->launch($datasetId, $state->id, is_array($state->queued['fill'] ?? null) ? array_values($state->queued['fill']) : null);
            $after = $this->load($datasetId);
            return $after?->queued === null ? 'started' : (string) ($after->queued['by'] ?? 'server');
        });
    }

    // ─── A search with an allowance (Money\SearchMoney) ──────────────────────

    /** The search's spend guard (its current session's). */
    private function guardOf(string $datasetId, SearchState $state): \App\Lib\Harvester\Money\SpendGuard
    {
        return ($this->money ?? throw new \LogicException('No spend guards wired.'))->guardFor($datasetId, $state);
    }

    /**
     * The least the next pass must be able to spend (SpendGuard::smallestUsefulPass): 20 page reads at their
     * worst, or a tenth of the pass's estimate (its credits and its AI at the guard's rate) when that is more.
     */
    private function smallestPass(string $datasetId, ?\App\Lib\Harvester\Money\CreditRate $rate): int
    {
        $est = null;
        try { $est = $this->runs()->passEstimate($datasetId); } catch (\Throwable) {}
        $credits = (int) ceil((float) ($est['credits'] ?? 0)) + ($rate !== null ? $rate->credits((float) ($est['llm_usd'] ?? 0)) : 0);
        $worst = ($this->money ?? throw new \LogicException('No spend guards wired.'))->worst();
        return \App\Lib\Harvester\Money\SpendGuard::smallestUsefulPass($worst, $credits, $rate !== null ? $rate->credits($worst->readingCall()) : 0);
    }

    /**
     * The search as it must be when its spend guard cannot start a useful pass (no rate to convert at, less left
     * than the smallest useful pass, or $refused: the pass that just ended was refused a step for its allowance): waiting for more allowance, or done (allowance_spent) for a paid run that never
     * waits (no_approvals). Null when a pass may start.
     */
    private function allowanceShort(string $datasetId, SearchState $state, bool $refused = false): ?SearchState
    {
        $guard = $this->guardOf($datasetId, $state);
        $rate = $guard->rate();
        if (!$refused && $rate !== null && $guard->left() >= $this->smallestPass($datasetId, $rate)) { return null; }
        if (!empty($state->limits['no_approvals'])) {
            return $state->with(['status' => 'done', 'stopReason' => 'allowance_spent', 'pending' => null]);
        }
        $pending = $this->decisionPending($datasetId, $state, $state->passes === 0 ? 'first_pass' : 'next_pass');
        // A spend ceiling that leaves less than the smallest useful pass: the search is done.
        if (is_int($pending['min_credits'] ?? null) && is_numeric($state->limits['ceiling_credits'] ?? null)
            && (int) $state->limits['ceiling_credits'] - ($guard->spent() + $guard->reserved()) < $pending['min_credits']) {
            return $state->with(['status' => 'done', 'stopReason' => 'max_credits', 'pending' => null]);
        }
        return $state->with(['status' => 'waiting', 'pending' => $pending]);
    }

    /** launch's check: the search $searchId of $datasetId, short of allowance as it is now (allowanceShort), or null. */
    private function allowanceShortNow(string $datasetId, string $searchId): ?SearchState
    {
        $state = $this->load($datasetId);
        if ($state === null || $state->id !== $searchId || $state->status !== 'running' || $this->money === null
            || !\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state)) {
            return null;
        }
        $budgets = $this->money->budgets();
        $ds = $budgets !== null ? $this->runs()->getDataset($datasetId) : null;
        // A key revoked or expired: its search starts no new pass, whatever its allowance (Review Focus 2). Either way below, a
        // pass that will not start gives back what its approval reserved on the key.
        if ($ds !== null && ($why = $budgets->refusal($ds)) !== null) {
            $this->releaseUnstarted($datasetId, $state);
            return $state->with(['status' => 'stopped', 'stopReason' => $why, 'pending' => null]);
        }
        if (($short = $this->allowanceShort($datasetId, $state)) !== null) {
            $this->releaseUnstarted($datasetId, $state);
            return $short;
        }
        // The pass's allowance is reserved on the key's budget before it starts (the search's lock first, the key's after), and
        // the key must then hold at least what the guard leaves, as an approval checks: an entry that already ran (settling,
        // booked) holds nothing for a new pass.
        $left = $this->guardOf($datasetId, $state)->left();
        $why = $ds !== null ? $budgets->reserve($ds, self::entryOf($state), $left) : null;
        if ($why === null && $ds !== null && ($held = $budgets->reservedFor($ds, self::entryOf($state))) !== null && $held < $left) {
            error_log('SJ ALERT key ledger: pass ' . self::entryOf($state) . ' of ' . $datasetId . ' holds ' . $held . ' on its key but its guard leaves ' . $left . '; not started');
            return $state->with(['status' => 'waiting', 'pending' => $this->decisionPending($datasetId, $state, $state->passes === 0 ? 'first_pass' : 'next_pass')]);
        }
        if ($why === 'key_budget_exceeded') {
            // The key's budget left cannot hold it: the search waits, its decision saying what the budget leaves.
            return $state->with(['status' => 'waiting', 'pending' => $this->decisionPending($datasetId, $state, $state->passes === 0 ? 'first_pass' : 'next_pass')]);
        }
        return $why !== null ? $state->with(['status' => 'stopped', 'stopReason' => $why, 'pending' => null]) : null;
    }

    /**
     * The scheduler's billing step, for an entry on a key's ledger that nothing moves on: under the search lock, an entry
     * whose pass ran is settled from its guard (and booked when no debit waits) only once the pass is over for good: its
     * search folded it (afterPass ran), or it ended longer ago than the reaper's idle limit (its worker, or the reaper, died
     * before its fold). Between its end and its fold a pass still spends (its pass-end AI, a reap's), so it is left alone.
     * An entry whose pass never started is released unless the search is about to start it (running with a pass queued
     * for a slot, or reserved within the idle limit); a search left running with no pass past that limit has it released.
     * What was done: settled, released, or null (nothing to do now).
     */
    public function reconcileKeyEntry(string $datasetId, string $entryId, ?int $reservedAt = null): ?string
    {
        $budgets = $this->money?->budgets();
        if ($budgets === null) { return null; }
        return $this->locked($datasetId, function () use ($datasetId, $entryId, $budgets, $reservedAt): ?string {
            $ran = null;
            foreach ($this->runs()->runs($datasetId) as $r) {
                if (($r->summary['ledger_entry'] ?? null) === $entryId) { $ran = $r; }
            }
            $state = $this->load($datasetId);
            $stale = static fn(?int $at): bool => $at !== null && Clock::now() - $at > RunCoordinator::STALE_SECONDS;
            if ($ran !== null) {
                if (in_array($ran->status, [RunStatus::Queued, RunStatus::Running], true)) { return null; }
                $folded = $state !== null && isset($state->passLog[$ran->id]);
                // Its pass end may still spend: settled once its search folded it, or once its own process is done with it or
                // long gone (Pass\PassEnd), never from how long ago it ended alone (a pass end may take longer than the idle
                // limit). A run with no such mark (ended before it existed): long after its end.
                // Its end-of-pass filters (handed off by a Stop or Pause, or an orphan fold) settle it: run again if gone.
                if (RunCoordinator::pendingFilters($ran)) {
                    if ($this->runs()->passEndFoldable($ran)) { $this->runs()->retryPassEnd($ran); }
                    return null;
                }
                if (!$folded) {
                    $marked = isset($ran->summary[\App\Lib\Harvester\Service\Pass\PassEnd::KEY]);
                    $ended = $ran->finishedAt !== null ? strtotime($ran->finishedAt, Clock::now()) : false;
                    if (!$this->runs()->passEndFoldable($ran) || (!$marked && !$stale($ended === false ? null : $ended))) { return null; }
                    // Its own process died in its pass end: its filters run first and its fold settles it (their AI on its key),
                    // started here only by a service that runs them in full; never settled bare.
                    $mark = $ran->summary[\App\Lib\Harvester\Service\Pass\PassEnd::KEY] ?? null;
                    if (is_array($mark) && empty($mark['done'])) {
                        if ($this->runs()->canRunPassEnds()) { $this->runs()->foldOrphan($ran); }
                        return null;
                    }
                }
                $this->settleKeyEntry($datasetId, $ran);
                return 'settled';
            }
            if ($state !== null && $state->status === 'running' && self::entryOf($state) === $entryId) {
                // Queued for a slot: it starts when one frees. Otherwise it is starting now, unless it was reserved longer ago than
                // the idle limit and still no pass is there (a crash between the approval's save and its start): nothing will start
                // it, so its reservation goes (a later start reserves again).
                if ($state->queued !== null || $this->activePass($datasetId) !== null || !$stale($reservedAt)) { return null; }
            }
            $budgets->release($this->runs()->getDataset($datasetId), $entryId);
            return 'released';
        });
    }

    /**
     * A search made over the API, whatever the control that moves it on (the UI's Resume, Find more, Start over, Fill, the
     * scheduler): an allowance on it, a hold on its first pass, or a dataset an API key or a paid purchase (x402) made. Every pass
     * of it runs under its guard and its key, on an approval that names its amount.
     */
    private function isMoneySearch(string $datasetId, ?SearchState $state): bool
    {
        if ($state !== null && (\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state) || !empty($state->limits['hold_first_pass']))) { return true; }
        try {
            return \App\Lib\Harvester\Money\SearchMoney::madeOverApi($this->runs()->getDataset($datasetId), $state);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The money limits a new session of a search made over the API starts with (begin after it ended, Find more, Start
     * over): it holds before its first pass; a paid run's no_approvals goes on; its spend ceiling goes on less what the last
     * session's guard spent (staff actions never run past a paid cap). [] for a search the UI made.
     *
     * @return array<string, mixed>
     */
    private function nextSessionMoneyLimits(string $datasetId, ?SearchState $last): array
    {
        if (!$this->isMoneySearch($datasetId, $last)) { return []; }
        $out = ['hold_first_pass' => true];
        if ($last === null) {
            // Its state is gone (a Start over that died between its wipe and its begin): the dataset's copy of the limits.
            $m = $this->runs()->getDataset($datasetId)->origin['money'] ?? null;
            if (!is_array($m)) { return $out; }
            if (!empty($m['no_approvals'])) { $out['no_approvals'] = true; }
            if (is_numeric($m['ceiling_credits'] ?? null)) {
                $g = is_string($m['guard_id'] ?? null) ? (string) $m['guard_id'] : '';
                $spent = $this->money !== null && $g !== '' && $this->money->hasGuard($datasetId, $g) ? $this->money->guard($datasetId, $g)->spent() : 0;
                $out['ceiling_credits'] = max(0, (int) $m['ceiling_credits'] - $spent);
            }
            return $out;
        }
        if (!empty($last->limits['no_approvals'])) { $out['no_approvals'] = true; }
        if (is_numeric($last->limits['ceiling_credits'] ?? null)) {
            $spent = $this->money !== null ? $this->guardOf($datasetId, $last)->spent() : 0;
            $out['ceiling_credits'] = max(0, (int) $last->limits['ceiling_credits'] - $spent);
        }
        return $out;
    }

    /**
     * The dataset's copy of its search session's money limits (origin.money: its spend ceiling, no_approvals and the guard
     * its spend is on), as a patch when it changed. @return array<string, mixed>
     */
    private static function moneyOnDataset(Dataset $d, SearchState $state): array
    {
        $m = ['no_approvals' => !empty($state->limits['no_approvals']), 'guard_id' => \App\Lib\Harvester\Money\SearchMoney::guardId($state)]
            + (is_numeric($state->limits['ceiling_credits'] ?? null) ? ['ceiling_credits' => (int) $state->limits['ceiling_credits']] : []);
        return ($d->origin['money'] ?? null) === $m ? [] : ['origin' => array_replace($d->origin, ['money' => $m])];
    }

    /** The money limits a new session of the search starts with (nextSessionMoneyLimits), from its state now; [] for a search the UI made. @return array<string, mixed> */
    public function moneyLimitsForNewSession(string $datasetId): array
    {
        return $this->nextSessionMoneyLimits($datasetId, $this->load($datasetId));
    }

    /**
     * Resume (the UI's, on a search made over the API that is paused or stopped): with an allowance it goes on under its
     * guard and its key (resumeWithAllowance's way, which waits when the allowance is short); without one (its first pass
     * declined, its planning or start failed before one was granted) it waits again with a decision. No approved plan: as it is.
     */
    private function resumeMoneySearch(string $datasetId, SearchState $state): SearchState
    {
        if ($this->runs()->approvedPlan($datasetId) === null) { return $state; }
        if (\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state) && $this->money !== null) {
            $state = $this->save($datasetId, $state->with(['status' => 'running', 'stopReason' => null, 'error' => null, 'pending' => null, 'fillAfter' => null]));
            $this->launch($datasetId, $state->id);
            return $this->load($datasetId);
        }
        return $this->save($datasetId, $state->with(['status' => 'waiting', 'stopReason' => null, 'error' => null,
            'pending' => $this->decisionPending($datasetId, $state, $state->passes === 0 ? 'first_pass' : 'next_pass')]));
    }

    /**
     * The pass of search $searchId (a search with an allowance) that already ran under the number the search would give its
     * next pass, and ended without being folded into it: its process still in its pass end, or a crash between its end and
     * its search's save. Null when none.
     */
    private function unfoldedPassOf(string $datasetId, string $searchId): ?Run
    {
        $state = $this->load($datasetId);
        if ($state === null || $state->id !== $searchId || !\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state)) { return null; }
        $phase = 'pass:' . ($state->passes + 1);
        foreach ($this->runs()->runs($datasetId) as $r) {
            if (($r->summary['search_id'] ?? null) === $state->id && ($r->summary['guard_phase'] ?? null) === $phase
                && !in_array($r->status, [RunStatus::Queued, RunStatus::Running], true) && !isset($state->passLog[$r->id])) {
                return $r;
            }
        }
        return null;
    }

    /** The id of the next pass's entry on a key's ledger: the search session and the pass's number in it. */
    private static function entryOf(SearchState $state): string
    {
        return $state->id . ':' . ($state->passes + 1);
    }

    /** The next pass of a search a key made never started: its reservation on the key's budget is given back. */
    private function releaseUnstarted(string $datasetId, SearchState $state): void
    {
        $budgets = $this->money?->budgets();
        if ($budgets === null) { return; }
        try {
            $ds = $this->runs()->getDataset($datasetId);
            if ($ds->createdByKey() === null) { return; }   // a search no key made holds nothing on a key
            // A pass that started under this entry (one still in its pass end, not yet folded) is settled by its fold, never released.
            foreach ($this->runs()->runs($datasetId) as $r) {
                if (($r->summary['ledger_entry'] ?? null) === self::entryOf($state)) { return; }
            }
            $budgets->release($ds, self::entryOf($state));
        } catch (\Throwable $e) {
            error_log('SJ key ledger: releasing the unstarted pass of ' . $datasetId . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * The key entry of a pass whose end-of-pass filters ran after its fold (RunService::runPassEndJob) settles now, their AI in
     * its guard's record; booked once $debitId (the filters' debit, else the pass's own) is confirmed.
     */
    public function settleKeyEntryOf(string $datasetId, Run $pass, ?string $debitId = null): void
    {
        $this->locked($datasetId, fn() => $this->settleKeyEntry($datasetId, $pass, $debitId));
    }

    /** A pass of a search a key made ended: its entry settles from its guard's record of it (no-op for any other pass). */
    private function settleKeyEntry(string $datasetId, Run $pass, ?string $debitId = null): void
    {
        $budgets = $this->money?->budgets();
        $entry = $pass->summary['ledger_entry'] ?? null;
        $guardId = $pass->summary['guard_id'] ?? null;
        $phase = $pass->summary['guard_phase'] ?? null;
        if ($budgets === null || !is_string($entry) || !is_string($guardId) || !is_string($phase)) { return; }
        try {
            $ds = $this->runs()->getDataset($datasetId);
            $budgets->settle($ds, $entry, $this->money->passRecord($datasetId, $guardId, $phase, !PlanningCharge::chargedApart($ds)), $debitId ?? 'sj_pass_' . $pass->id);
        } catch (\Throwable $e) {
            // Never fails the search: the entry stays reserved, its whole reservation counting.
            error_log('SJ key ledger: settling pass ' . $pass->id . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * The decision a search with an allowance waits on before a pass ($kind first_pass or next_pass): its id
     * (Decision::id), the pass's estimate in credits (page credits and AI at the account's rate), its seconds, the
     * least an approval may name (the smallest useful pass) and what finishing takes. Beside it, the fields the UI's
     * card reads. With no rate the credit figures are null (no approval can be taken). The first pass's also says what
     * its planning spent (planning_charged, credits): charged when it was done, approved or declined, so in no figure of
     * the decision. (A decision made before planning was charged step by step held it in its figures as planning_credits:
     * approveWithAllowance and the spend's rule 9 still take it out of those.)
     *
     * @return array<string,mixed>
     */
    private function decisionPending(string $datasetId, SearchState $state, string $kind): array
    {
        $step = 'Pass ' . ($state->passes + 1);
        $ds = $this->runs()->getDataset($datasetId);
        $guard = $this->money !== null ? $this->guardOf($datasetId, $state) : null;
        $rate = $this->money?->rate($ds) ?? $guard?->rate();
        $planning = $kind === 'first_pass' ? (int) ($guard?->spentIn('planning') ?? 0) : 0;
        $est = null;
        try { $est = $kind === 'first_pass' ? $this->runs()->firstPassEstimate($datasetId) : $this->runs()->passEstimate($datasetId); } catch (\Throwable) {}
        $ui = $kind === 'first_pass' ? ['review' => true, 'crosses' => null] : ['crosses' => 'credits'];
        $out = ['decision_id' => \App\Lib\Harvester\Money\Decision::id($state->id, $state->passes, $step), 'kind' => $kind, 'step' => $step,
            'est_seconds' => (float) ($est['seconds'] ?? 0), 'planning_charged' => $planning] + $ui;
        // A search a key made: what the key's monthly budget leaves (a month that cannot be read says nothing here: the
        // approval's reservation refuses it).
        try {
            $keyLeft = $this->money?->budgets()?->budgetLeft($ds);
        } catch (\Throwable $e) {
            error_log('SJ key ledger: the budget left of ' . $datasetId . "'s key cannot be read: " . $e->getMessage());
            $keyLeft = null;
        }
        if ($keyLeft !== null) { $out['key_budget_left'] = $keyLeft; }
        if ($rate === null || $this->money === null) {
            return $out + ['est_credits' => null, 'min_credits' => null, 'to_finish' => null];
        }
        $passEst = $est !== null ? (int) ceil((float) ($est['credits'] ?? 0)) + $rate->credits((float) ($est['llm_usd'] ?? 0)) : 0;
        $smallest = \App\Lib\Harvester\Money\SpendGuard::smallestUsefulPass($this->money->worst(), $passEst, $rate->credits($this->money->worst()->readingCall()));
        $finish = is_array($est['to_finish'] ?? null) ? $est['to_finish'] : null;
        $ceiling = is_numeric($state->limits['ceiling_credits'] ?? null) ? (int) $state->limits['ceiling_credits'] : null;
        $toFinish = null;
        if ($finish !== null) {
            $credits = (int) ceil((float) ($finish['credits'] ?? 0)) + $rate->credits((float) ($finish['llm_usd'] ?? 0));
            $toFinish = ['credits' => $credits, 'passes' => (int) ($finish['passes'] ?? 1),
                'within_limits' => (bool) ($finish['within_limits'] ?? true) && ($ceiling === null || $credits <= $ceiling - ($guard?->spent() ?? 0))];
        }
        return $out + ['est_credits' => max($passEst, $smallest), 'min_credits' => $smallest, 'to_finish' => $toFinish,
            // As the UI's card shows a pass's estimate (its AI apart, in dollars).
            'est_ai_usd' => round((float) ($est['llm_usd'] ?? 0), 4), 'llm_usd' => (float) ($est['llm_usd'] ?? 0)];
    }

    /** A search with an allowance: its spend ceiling (ceiling_credits, page and AI together) is reached. */
    private function ceilingReached(string $datasetId, SearchState $state): bool
    {
        $ceiling = $state->limits['ceiling_credits'] ?? null;
        return is_numeric($ceiling) && $this->guardOf($datasetId, $state)->spent() >= (int) $ceiling;
    }

    /**
     * Hosted: the search $state, whose next pass the account's balance could not be checked for (Ujeebu slow or down), waiting
     * for a decision instead of stopping (review N1): a search with an allowance waits on its first_pass or next_pass decision
     * (approved again, the balance is read again); one without (the UI's) waits for the person's OK to the pass, its card
     * saying the balance could not be read (crosses: balance). Never out of credits on a balance nobody knows.
     */
    private function balanceUnknown(string $datasetId, SearchState $state): SearchState
    {
        if (\App\Lib\Harvester\Money\SearchMoney::hasAllowance($state) && $this->money !== null) {
            $pending = $this->decisionPending($datasetId, $state, $state->passes === 0 ? 'first_pass' : 'next_pass');
            return $state->with(['status' => 'waiting', 'stopReason' => null, 'pending' => ['crosses' => 'balance'] + $pending]);
        }
        $est = null;
        // The next run's one estimate (Estimates::nextRun: the passes' average when none was measured), run 1's the plan's.
        try { $est = $state->passes === 0 ? $this->runs()->firstPassEstimate($datasetId) : $this->runs()->nextRunEstimate($datasetId, false, $state); } catch (\Throwable) {}
        $pending = ['step' => 'Pass ' . ($state->passes + 1), 'est_credits' => (float) ($est['credits'] ?? 0.0),
            'est_seconds' => (float) ($est['seconds'] ?? 0.0),
            'est_ai_usd' => round((float) ($est['llm_usd'] ?? 0.0), 4), 'crosses' => 'balance'];
        if (is_array($est['to_finish'] ?? null)) { $pending['to_finish'] = $est['to_finish']; }
        return $state->with(['status' => 'waiting', 'stopReason' => null, 'pending' => $pending]);
    }

    /**
     * Hosted: the stop reason for a pass the account can't start (HostedPassBilling::refusal). A
     * key at its monthly cap and a blocked account are said as such; anything else is "out of
     * credits", as before.
     */
    public static function hostedStopReason(string $refusal): string
    {
        return in_array($refusal, ['key_cap', 'account_blocked'], true) ? $refusal : 'out_of_credits';
    }

    /** Hosted: key_cap when the pass met the gateway's "this key reached its cap" answer, else null. */
    public static function passLimitStop(\App\Lib\Harvester\Domain\Run $pass): ?string
    {
        return \App\Lib\Account\Edition::isHosted() && !empty($pass->summary['keyCapReached']) ? 'key_cap' : null;
    }
}
