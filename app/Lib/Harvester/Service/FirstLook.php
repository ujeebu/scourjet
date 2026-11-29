<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, Run, SearchState};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Understanding\Assignment;

/**
 * A first look (docs/internal/superpowers/specs/2026-11-29-plan-clarity-design.md, part 2): when the request's reading is not
 * sure, a search's first pass is a small one, with tight limits (ROWS rows, CREDITS credits, SECONDS seconds), taken before its
 * plan card waits for Proceed, so the person judges the plan by real rows. It is an ordinary pass of the search (SearchLoop),
 * billed as any pass is; its rows are ordinary rows of the search, marked as the look's in their notes (ROW_NOTE: its run's id),
 * which the plan card shows under "A first look" with Cut and the row's note. Proceed starts the run's next pass, which goes on
 * from where the look stopped (its frontier, its saved pages): the look's rows stay its first rows, and nothing is read twice.
 * "Skip the look" lets the look's pass go on as the run's first, and the run go on after it without waiting.
 *
 * What the search keeps of it (SearchState::$sample), with `looks` in each: the passes of the session that were looks, in order:
 *   running  the look's pass runs (or waits to start); `review` is the plan-ready card's pending entry for the run after it, `at`
 *            the session's passes when it began (its pass is the one after them)
 *   shown    it ended: its rows wait on the plan card with Proceed (`run`: the look's pass)
 *   skipped  the person skipped it (or paused the search during it): its pass goes on as the run's first
 *   none     no look though the reading is not sure, said on the card (`why`: FUNDS)
 *
 * Before the run (beforeTheRun: the session ran nothing but looks) the search is as one that never ran: its plan is changed
 * and planned again as before any run (PlanWorkflow::canReplan), in the same session; the look's rows stay, judged again under
 * the new plan's checks (LookJudge), and whether a new look is taken is decided again (decide()).
 *
 * A parked switch (SWITCH, app/Config/parked.json), off by default: off, nothing here acts and a search plans and runs as before.
 */
final class FirstLook
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'sample_rows';

    /** The look's limits: rows it stops at, the credits it may spend (hosted, its AI counted in them), its time. */
    public const ROWS = 10;
    public const CREDITS = 100;
    public const SECONDS = 90;

    /** What decide() gives: take the look, no look (the reading is sure), no look (the account cannot cover it), not asked. */
    public const LOOK = 'look';
    public const SURE = 'sure';
    public const FUNDS = 'funds';
    public const OFF = 'off';

    /** Its states on the search (SearchState::$sample['state']). */
    public const RUNNING = 'running';
    public const SHOWN = 'shown';
    public const SKIPPED = 'skipped';
    public const NONE = 'none';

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
     * Whether a search takes a first look before its plan card waits for Proceed: the one rule. Never with the switch off, for a
     * search that has run before ($first false: a pass of a run, a look's aside; a search planned again after its look is decided
     * again), or one whose look the person skipped. Else a look when the reading is not sure (unsure()), unless the account cannot
     * cover it ($covers, asked only then): FUNDS.
     *
     * @param \Closure(): bool $covers whether the account covers a look of CREDITS credits now
     * @return self::LOOK|self::SURE|self::FUNDS|self::OFF
     */
    public static function decide(bool $on, bool $first, ?Assignment $reading, bool $skipped, \Closure $covers): string
    {
        if (!$on || !$first || $skipped) { return self::OFF; }
        if (!self::unsure($reading)) { return self::SURE; }
        return $covers() ? self::LOOK : self::FUNDS;
    }

    /**
     * The reading is not sure: its confidence is medium or low, or it made a choice of high impact the person did not make (an
     * assumption the person neither answered nor chose on the card). A search with no reading (planned from the request alone) is
     * as sure as it always was: no look.
     */
    public static function unsure(?Assignment $a): bool
    {
        if ($a === null) { return false; }
        if (in_array($a->confidence, ['medium', 'low'], true)) { return true; }
        foreach ($a->assumptions as $x) {
            if (($x['impact'] ?? 'low') === 'high' && ($x['by'] ?? 'guess') !== 'person') { return true; }
        }
        return false;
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

    /** The run is a look's pass (its summary says so: RunCoordinator marks it as it starts). */
    public static function isPass(Run $run): bool
    {
        return !empty($run->summary[self::RUN_KEY]);
    }

    /** The look's pass a row came from (its notes), null for a row of any other pass. */
    public static function runOf(DatasetRow $r): ?string
    {
        $v = $r->notes[self::ROW_NOTE] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * An engine pass budget with the look's limits over it: the row target at most ROWS, the credit cap at most CREDITS, the
     * deadline at most SECONDS; each the smaller of the look's and what the budget already holds.
     *
     * @param array<string, mixed> $budget @return array<string, mixed>
     */
    public static function passBudget(array $budget): array
    {
        $target = (int) ($budget['target_rows'] ?? 0);
        $credits = (int) ($budget['max_credits'] ?? 0);
        $seconds = (int) ($budget['max_seconds'] ?? 0);
        $budget['target_rows'] = $target > 0 ? min($target, self::ROWS) : self::ROWS;
        $budget['max_credits'] = $credits > 0 ? min($credits, self::CREDITS) : self::CREDITS;
        $budget['max_seconds'] = $seconds > 0 ? min($seconds, self::SECONDS) : self::SECONDS;
        return $budget;
    }

    /**
     * The look as the plan card shows it, from the search $s and its rows (the arrival order): while it runs (`running`, with the
     * card's estimate for the run after it, `ready`, made by $ready from its pending entry); once it ended, the rows of the session's
     * looks (`shown`: the latest look's first, at most ROWS of them as the grid has them, a look's row the new plan cut struck with
     * its reason; how many they found that are not cut, how many are cut, what they spent in words from $spendOf); no look said on the card (`none`, with its `why`).
     * Null when the card says nothing of a look.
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
        if (($look['state'] ?? null) === self::NONE && $s->status === 'waiting' && !empty($s->pending['review'])) {
            return ['state' => self::NONE, 'why' => (string) ($look['why'] ?? self::FUNDS)];
        }
        return null;
    }

    /** What the card says when the look's limits are named ("Up to 10 rows and 100 credits."). */
    public static function limitsSaid(): string
    {
        return 'Up to ' . self::ROWS . ' rows and ' . self::CREDITS . ' credits.';
    }

    /** What the card says when there is no look though the reading is not sure. */
    public static function noneSaid(string $why): string
    {
        return $why === self::FUNDS ? 'No first look: the credits left do not cover its ' . self::CREDITS . ' credits.' : '';
    }
}
