<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Account\{CostDisplay, Dollars};
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, Run, SearchState};
use App\Lib\Harvester\Money\WorstCost;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Service\Spend\SpendPricing;

/**
 * A first look (docs/internal/superpowers/specs/2026-11-29-plan-clarity-design.md, part 2), taken only when the person asks for it
 * (the operator, 2026-11-29: "First look should still come (optionally, i.e. we ask the user) after we ask the clarification
 * questions"): the plan card of a new search's first run offers "Look first" beside Proceed, and the look is a small pass of the
 * search with tight limits (ROWS rows, CREDITS page credits, aiCapUsd() of AI, SECONDS seconds) taken before the run, so the person
 * judges the plan by real rows; it stops on whichever comes first, and the card states its bound as one figure in its own cost
 * words (limitsSaid), past which it never spends. Taking it approves nothing: the plan is approved by Proceed alone
 * (SearchLoop::launch). It is an ordinary pass of the search (SearchLoop), billed as any pass is (its AI under its own cap, never
 * held against its page credits: EngineRunExecutor),
 * numbered 0, before the run (RunCoordinator: its run is no run of its own, "First look" wherever runs are named, runName()); its
 * rows are ordinary rows of the search, marked as the look's in their notes (ROW_NOTE: its run's id), which the plan card shows
 * under "A first look" with Cut and the row's note. Proceed starts the run's first pass, which goes on from where the look stopped
 * (its frontier, its saved pages): the look's rows stay, and nothing is read twice. "Skip the look" lets the look's pass go on as
 * the run's first, and the run go on after it without waiting.
 *
 * What the search keeps of it (SearchState::$sample), with `looks` in each: the passes of the session that were looks, in order:
 *   offered  the plan card offers it (a new search's first run, the switch on, no look taken yet in the session)
 *   running  the look's pass runs (or waits to start); `review` is the plan-ready card's pending entry for the run after it, `at`
 *            the session's passes when it began (its pass is the one after them)
 *   shown    it ended: its rows wait on the plan card with Proceed (`run`: the look's pass)
 *   skipped  the person skipped it (or paused the search during it): its pass goes on as the run's first
 *
 * Before the run (beforeTheRun: the session ran nothing but looks) the search is as one that never ran: its plan is changed
 * and planned again as before any run (PlanWorkflow::canReplan), in the same session; the look's rows stay, judged again under
 * the new plan's checks (LookJudge), and no new look is offered (one look a session).
 *
 * A parked switch (SWITCH, app/Config/parked.json), off by default: off, nothing here acts and a search plans and runs as before.
 */
final class FirstLook
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'sample_rows';

    /** The look's limits: rows it stops at, the page credits it may spend, its time. */
    public const ROWS = 10;
    public const CREDITS = 100;
    public const SECONDS = 90;

    /**
     * The AI the look may spend, in US dollars: its pass's AI cap (aiCapUsd). Measured on 227 recorded first passes (2026-11-29),
     * the AI they spent within a look's limits (100 page credits, 90 s; no reconsideration or self-check, which a look never
     * makes): median $0.006, 90th percentile $0.028; battery arm A (2026-11-28) spent $0.0028 of AI a good row. A page reading
     * call holds at most WorstCost::readingCall (about $0.019 on the hosted reading model) and the pass keeps a fifth of its cap
     * for its end (EngineRunExecutor::passEndRoom), so this cap leaves room for two reading calls at their worst at once.
     */
    public const AI_USD = 0.05;

    /** Its states on the search (SearchState::$sample['state']). */
    public const OFFERED = 'offered';
    public const RUNNING = 'running';
    public const SHOWN = 'shown';
    public const SKIPPED = 'skipped';

    /** The run number a look's pass takes (Run::$cycle): it comes before the run, whose first pass is run 1. */
    public const CYCLE = 0;

    /** The key of a look's row's notes (DatasetRow::$notes): the look's pass, by its run id. */
    public const ROW_NOTE = 'sample';

    /** The key of a run's summary that marks the look's pass. */
    public const RUN_KEY = 'sample';

    /** The dataset's stats key set when the person skipped a look: the search takes none again (a Start over). */
    public const SKIPPED_KEY = 'first_look_skipped';

    /** What the reason of a look's row the new plan cut starts with (LookJudge): the plan changed after the look. */
    public const REPLANNED = 'Cut when the plan changed: ';

    public static function on(): bool
    {
        return Parked::on(self::SWITCH);
    }

    /**
     * Whether the plan card offers "Look first": the one rule. Only with the switch on ($on), on a search that has run nothing
     * yet, its first looks aside ($first: onlyLooks), and has taken no look in its session ($looked: one look a session; a
     * search planned again after its look shows that look's rows, judged again). A search made over the API never: it holds on
     * its own decision (hold_first_pass), with no card to offer it on.
     */
    public static function offers(bool $on, bool $first, bool $looked, bool $api = false): bool
    {
        return $on && $first && !$looked && !$api;
    }

    /** The plan card offers "Look first" now: the search waits on its plan-ready card with the look offered. */
    public static function offered(?SearchState $s): bool
    {
        return $s !== null && $s->status === 'waiting' && !empty($s->pending['review']) && (self::of($s)['state'] ?? null) === self::OFFERED;
    }

    /** The search's first look as it keeps it, null when it has none. @return ?array<string, mixed> */
    public static function of(?SearchState $s): ?array
    {
        return $s !== null && is_array($s->sample) && is_string($s->sample['state'] ?? null) ? $s->sample : null;
    }

    /** The look's pass runs, or waits to start: the session's pass after the ones it had when the look began, not skipped. */
    public static function running(?SearchState $s): bool
    {
        $look = self::of($s);
        return $s !== null && $s->status === 'running' && ($look['state'] ?? null) === self::RUNNING && $s->passes === (int) ($look['at'] ?? 0);
    }

    /** The passes of the search's session that were looks, in order (their run ids). @return list<string> */
    public static function looks(?SearchState $s): array
    {
        return array_values(array_filter(array_map('strval', (array) (self::of($s)['looks'] ?? [])), 'strlen'));
    }

    /**
     * Before the run: the search's session ran nothing but its first looks (no pass at all, or only looks). Its plan changes and
     * plans again then as before any run (PlanWorkflow::canReplan, the plan card's choices and its prompt).
     */
    public static function beforeTheRun(?SearchState $s): bool
    {
        if ($s === null || $s->passes === 0) { return true; }
        $looks = self::looks($s);
        return $s->passes === count($looks) && array_diff(array_map('strval', array_keys($s->passLog)), $looks) === [];
    }

    /** The search ran looks and nothing else yet (beforeTheRun, with at least one look). */
    public static function looked(?SearchState $s): bool
    {
        return $s !== null && $s->passes > 0 && self::beforeTheRun($s);
    }

    /** Every run of $runs is a look's pass (none at all included): the dataset has not run beyond its looks. @param list<Run> $runs */
    public static function onlyLooks(array $runs): bool
    {
        foreach ($runs as $r) { if (!self::isPass($r)) { return false; } }
        return true;
    }

    /** The look's mark on the search in $state, keeping the session's looks. @param array<string, mixed> $more @return array<string, mixed> */
    public static function mark(?SearchState $s, string $state, array $more = []): array
    {
        return ['state' => $state] + $more + (self::looks($s) !== [] ? ['looks' => self::looks($s)] : []);
    }

    /** The look's rows wait on the plan card with Proceed: the look's pass, by its run id; null otherwise. */
    public static function shownRun(?SearchState $s): ?string
    {
        $look = self::of($s);
        if ($s === null || $s->status !== 'waiting' || empty($s->pending['review']) || ($look['state'] ?? null) !== self::SHOWN) { return null; }
        return is_string($look['run'] ?? null) && $look['run'] !== '' ? $look['run'] : null;
    }

    /** shownRun() of a dataset's search. */
    public static function shownRunOf(Dataset $ds): ?string
    {
        return isset($ds->search['id'], $ds->search['status']) ? self::shownRun(SearchState::fromArray($ds->search)) : null;
    }

    /** The pass that starts now for $ds is its look: the search's look runs (running()), and it is no fill-only pass. */
    public static function passNow(Dataset $ds, bool $fillOnly = false): bool
    {
        return !$fillOnly && isset($ds->search['id'], $ds->search['status']) && self::running(SearchState::fromArray($ds->search));
    }

    /** The run is a look's pass (its number, CYCLE, or its summary: RunCoordinator marks it as it starts). */
    public static function isPass(Run $run): bool
    {
        return $run->cycle === self::CYCLE || !empty($run->summary[self::RUN_KEY]);
    }

    /** A run as it is named on screen: "First look" for a look's pass (its number, CYCLE), else "Run N". */
    public static function runName(int $cycle): string
    {
        return $cycle === self::CYCLE ? 'First look' : 'Run ' . $cycle;
    }

    /** The look's pass a row came from (its notes), null for a row of any other pass. */
    public static function runOf(DatasetRow $r): ?string
    {
        $v = $r->notes[self::ROW_NOTE] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * An engine pass budget with the look's limits over it: the row target at most ROWS, the credit cap at most CREDITS, the AI
     * cap at most aiCapUsd(), the deadline at most SECONDS; each the smaller of the look's and what the budget already holds.
     *
     * @param array<string, mixed> $budget @return array<string, mixed>
     */
    public static function passBudget(array $budget): array
    {
        $target = (int) ($budget['target_rows'] ?? 0);
        $credits = (int) ($budget['max_credits'] ?? 0);
        $ai = is_numeric($budget['max_llm_usd'] ?? null) ? (float) $budget['max_llm_usd'] : 0.0;
        $seconds = (int) ($budget['max_seconds'] ?? 0);
        $budget['target_rows'] = $target > 0 ? min($target, self::ROWS) : self::ROWS;
        $budget['max_credits'] = $credits > 0 ? min($credits, self::CREDITS) : self::CREDITS;
        $budget['max_llm_usd'] = $ai > 0 ? min($ai, self::aiCapUsd()) : self::aiCapUsd();
        $budget['max_seconds'] = $seconds > 0 ? min($seconds, self::SECONDS) : self::SECONDS;
        return $budget;
    }

    /**
     * The look's AI cap in US dollars: AI_USD, raised (to the cent) for a reading model so dear that AI_USD, less the room the
     * pass keeps for its end, would not hold two page reading calls at their worst ($readingWorst; null: this install's,
     * WorstCost::readingCall), so its first reading call is never refused. Hosted reads on its own model: AI_USD.
     */
    public static function aiCapUsd(?float $readingWorst = null): float
    {
        $two = 2 * max(0.0, $readingWorst ?? WorstCost::installed()->readingCall());
        // The smallest cap whose room after passEndRoom (a share of the cap, at most a set amount) holds two reading calls.
        $share = EngineRunExecutor::PASS_END_ROOM_SHARE;
        $need = $two * $share / (1 - $share) <= EngineRunExecutor::PASS_END_ROOM_USD ? $two / (1 - $share) : $two + EngineRunExecutor::PASS_END_ROOM_USD;
        return max(self::AI_USD, ceil(round($need * 100, 6)) / 100);
    }

    /**
     * The most a look may spend in the account's credits (hosted): its page credits and its AI cap at the account's rate
     * ($pricing, by Ujeebu's own rule: SpendPricing::aiCredits). Null self-hosted (its AI is the person's own bill, in dollars) or
     * without a price.
     */
    public static function creditsBound(SpendPricing $pricing): ?int
    {
        if (!$pricing->hosted) { return null; }
        $ai = $pricing->aiCredits(self::aiCapUsd());
        return $ai === null ? null : self::CREDITS + $ai;
    }

    /**
     * The look as the plan card shows it, from the search $s and its rows (the arrival order): offered (`offered`: "Look first"
     * beside Proceed); while it runs (`running`, with the card's estimate for the run after it, `ready`, made by $ready from its
     * pending entry); once it ended, the rows of the session's looks (`shown`: the latest look's first, at most ROWS of them as the
     * grid has them, a look's row the new plan cut struck with its reason; how many they found that are not cut, how many are cut,
     * what they spent in words from $spendOf). Null when the card says nothing of a look.
     *
     * @param list<DatasetRow> $rows
     * @param list<string> $columns @param list<string> $hidden
     * @param \Closure(list<string>): string $spendOf what passes spent, by their run ids, in the card's cost words
     * @param \Closure(array<string, mixed>): ?array<string, mixed> $ready
     * @return ?array<string, mixed>
     */
    public static function view(?SearchState $s, array $rows, array $columns, array $hidden, \Closure $spendOf, \Closure $ready): ?array
    {
        $look = self::of($s);
        if ($s === null || $look === null) { return null; }
        if (self::offered($s)) { return ['state' => self::OFFERED]; }
        if (self::running($s)) {
            return ['state' => self::RUNNING, 'ready' => is_array($look['review'] ?? null) ? $ready($look['review']) : null];
        }
        if (($run = self::shownRun($s)) !== null) {
            $looks = self::looks($s) !== [] ? self::looks($s) : [$run];
            $latestFirst = array_flip(array_reverse($looks));
            $mine = array_values(array_filter($rows, static fn(DatasetRow $r): bool => isset($latestFirst[self::runOf($r) ?? ''])));
            usort($mine, static fn(DatasetRow $a, DatasetRow $b): int => $latestFirst[self::runOf($a)] <=> $latestFirst[self::runOf($b)]);
            $cut = count(array_filter($mine, static fn(DatasetRow $r): bool => $r->reviewState === 'cut'));
            return ['state' => self::SHOWN, 'run' => $run, 'found' => count($mine) - $cut, 'cut' => $cut, 'spend' => $spendOf($looks),
                'rows' => array_map(static fn(DatasetRow $r): array => Workbook::gridRow($r, $columns, $hidden, false), array_slice($mine, 0, self::ROWS))];
        }
        return null;
    }

    /**
     * The look's bound as the card says it, in its cost words ($pricing): hosted one figure, its page credits and its AI cap at the
     * account's rate ("Up to 10 rows and 795 credits."; without a price, "Up to 10 rows and 100 credits plus AI, not priced yet.");
     * self-hosted its credits and its AI in dollars ("Up to 10 rows, 100 credits and $0.05 of AI."). The look never spends past it.
     */
    public static function limitsSaid(SpendPricing $pricing): string
    {
        if (!$pricing->hosted) {
            return 'Up to ' . self::ROWS . ' rows, ' . CostDisplay::credits(self::CREDITS) . ' and ' . Dollars::amount(self::aiCapUsd()) . ' of AI.';
        }
        $bound = self::creditsBound($pricing);
        return 'Up to ' . self::ROWS . ' rows and ' . ($bound !== null ? CostDisplay::credits($bound) . '.' : CostDisplay::credits(self::CREDITS) . ' plus AI, not priced yet.');
    }

    /** What the plan card says beside "Look first": its bound (limitsSaid). */
    public static function offerSaid(SpendPricing $pricing): string
    {
        return 'Look first: ' . lcfirst(self::limitsSaid($pricing));
    }
}
