<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\Edition;
use App\Lib\Harvester\Domain\{Dataset, SearchState};
use App\Lib\Harvester\Money\{CreditRate, SearchMoney};
use App\Lib\Harvester\Service\{AiActions, PlanningCharge};

/**
 * The credits a search's credit limits count (spec item 23, the operator's decision of 2026-11-22), the one owner of that
 * basis: what its "ask me past" limit (ask_credits) and its credit cap (max_credits) are compared with, the limit a Go ahead
 * sets, and what a pass may spend before it asks.
 *
 * Hosted, credits include AI wherever they are shown, so the limits count them the same way: the page credits, and at the
 * account's rate the AI the search session spent on its runs (each pass's, the person's actions' and the content checks
 * paid apart), each debit rounded up as it is (CreditRate::credits). Its planning is not counted (since 2026-11-24):
 * it is charged when it is done, run or not, and shown in the spend (the header, the plan
 * card's "Planning used"), but the limits are the runs' ("Limits each time it starts"): the plan card shows run 1's estimate
 * against them, and what the person approves there runs with its room. Counted, a v2 planning (about 1,800 credits) passed
 * the default "ask me past" limit (1,000) before run 1 began, so Proceed handed run 1 nothing to read detail pages with, and
 * passed the default cap (800), so the search ended after run 1. The AI limit (ask_ai_usd) never counted it either. The
 * sums say the session's planning apart (LimitSums::$planning: PlanningCharge::sessionUsd), so the decision says its spent
 * is besides planning. An old record's drafting AI not charged yet goes with the next run, in its debit, as it was promised
 * when it was planned (and is counted with it, as it was). A pass is counted as the
 * header counts it, from its cost lines ($passDebits: SpendRoot::headerAi), when those hold at least what the search logged
 * of it (more: a stopped pass's checks debited after it was logged) or the search logged no AI figure of it (a worker that
 * died, a reaped pass); else as logged, so a pass given back still counts. The content checks are the header's lines of the
 * session ($checks), each a debit of its own; a held one counts already, as a held action does, so the gate never compares
 * less than will be charged. The sums say what of it is held ($held: LimitSums::$held), which the header leaves out until
 * Ujeebu confirms it, so the decision says the header's spent and the held credits apart. The figure may differ from the
 * header's by a credit per AI action past the first, since each is rounded up on its own on the bill and the session keeps
 * their total.
 *
 * Hosted without a rate (the balance cannot be read) the AI is not counted: the page credits, as before (release 63), since
 * an unreadable balance leaves the spend unpriced and never blocks a search; the sums say so (LimitSums::$withoutAi). A
 * search made over the API keeps the page credits too ($pageOnly): its allowance and its spend ceiling (API v2's
 * max_credits) count its AI through its spend guard, and its internal limits and API v2's figures stay as they were.
 * Self-hosted the AI is the person's own bill, in dollars, under a limit of its own (ask_ai_usd): the credit limits count
 * the page credits alone, and no AI is read.
 */
final class LimitCredits
{
    /**
     * @param ?\Closure(string): list<float> $passDebits the AI dollars of each debit of a pass (by its run id), as the header
     *        counts them, its planning included (null: each pass as logged, one with no AI figure its planning alone)
     * @param bool $pageOnly a search made over the API (SearchMoney::madeOverApi): the page credits, its guard counting its AI
     * @param ?\Closure(SearchState): list<float> $checks the AI dollars of each content check a search session paid apart, as
     *        the header counts them (null: none read)
     * @param ?\Closure(SearchState): list<float> $held the AI dollars of each debit of a search session held until Ujeebu
     *        confirms it, which the header leaves out until then (null: none read)
     */
    public function __construct(
        public readonly bool $hosted,
        private readonly ?CreditRate $rate,
        private readonly ?\Closure $passDebits = null,
        private readonly bool $pageOnly = false,
        private readonly ?\Closure $checks = null,
        private readonly ?\Closure $held = null,
    ) {}

    /**
     * The basis of $ds's search now: the edition, hosted the account's rate ($money: the search loop's), and how its passes,
     * content checks and held debits are read as the header reads them ($passDebits, $checks, $held).
     */
    public static function of(Dataset $ds, ?SearchMoney $money, ?\Closure $passDebits = null, ?\Closure $checks = null, ?\Closure $held = null): self
    {
        $hosted = Edition::isHosted();
        $api = $hosted && SearchMoney::madeOverApi($ds, self::stateOf($ds));
        return new self($hosted, $hosted && !$api ? $money?->rate($ds) : null, $passDebits, $api, $checks, $held);
    }

    /** Whether these credits hold the AI: hosted with a rate, a search not made over the API. */
    private function countsAi(): bool
    {
        return $this->hosted && $this->rate !== null && !$this->pageOnly;
    }

    /**
     * The rate these credits count the AI at, null when they count none: a pass's own credit cap then holds its AI with its
     * pages at it (EngineRunExecutor::useRunCreditLimit), so a run ends at or under its limit as the limits count it.
     */
    public function aiRate(): ?CreditRate
    {
        return $this->countsAi() ? $this->rate : null;
    }

    /**
     * What the search session $s spent as its credit limits count it: page credits, and hosted with a rate its AI (each
     * pass's, this session's actions' and its content checks') at the rate. Its planning is not in it (planning()).
     */
    public function spent(Dataset $ds, SearchState $s): float
    {
        if ($this->rate === null || !$this->countsAi()) { return $s->credits; }
        $ai = $this->rate->credits(AiActions::sessionUsd($ds, $s->id));
        foreach ($this->checks !== null ? ($this->checks)($s) : [] as $usd) { $ai += $this->rate->credits($usd); }
        foreach ($s->passLog as $runId => $pass) {
            foreach ($this->debitsOf($ds, (string) $runId, (array) $pass) as $usd) { $ai += $this->rate->credits($usd); }
        }
        return $s->credits + $ai;
    }

    /**
     * The credits of the search session $s's planning steps, each a debit rounded up on its own (PlanningCharge::sessionUsd):
     * shown in the spend, left out of what the limits count; 0 when the AI is not counted.
     */
    public function planning(Dataset $ds, SearchState $s): float
    {
        if ($this->rate === null || !$this->countsAi()) { return 0.0; }
        $credits = 0;
        foreach (PlanningCharge::sessionUsd($ds, $s) as $usd) { $credits += $this->rate->credits($usd); }
        return (float) $credits;
    }

    /**
     * The AI dollars of each debit of the pass $runId, $pass what the search logged of it: the header's (its cost lines, a debit
     * each) when they hold at least what was logged (its AI with an old record's planning charged with it) or nothing was logged of its AI;
     * else as logged, one debit, so a pass given back still counts. @param array<string, mixed> $pass @return list<float>
     */
    private function debitsOf(Dataset $ds, string $runId, array $pass): array
    {
        $logged = (float) ($pass['llm_usd'] ?? 0.0) + self::planningChargedWith($ds, $runId);
        $read = $this->passDebits !== null ? ($this->passDebits)($runId) : [];
        $header = $read !== [] && (!isset($pass['llm_usd']) || round(array_sum($read), 6) >= round($logged, 6));
        return $header ? $read : [$logged];
    }

    /** A run's estimate the same way: page credits, and hosted with a rate its AI at the rate. */
    public function estimate(float $pageCredits, float $aiUsd): float
    {
        return $pageCredits + ($this->rate !== null && $this->countsAi() ? $this->rate->credits($aiUsd) : 0);
    }

    /**
     * What the search spent so far against the limit $cap and with the run ($pageCredits, $aiUsd, and an old record's planning
     * not charged yet, which is charged with it): the sums a gate compares and the pending decision keeps.
     */
    public function sums(Dataset $ds, SearchState $s, float $pageCredits, float $aiUsd, float $cap): LimitSums
    {
        $spent = $this->spent($ds, $s);
        return new LimitSums($spent, $spent + $this->estimate($pageCredits, $this->withPlanning($ds, $aiUsd)), $cap,
            $this->hosted && $this->rate === null && !$this->pageOnly, $this->heldOf($s), $this->planning($ds, $s));
    }

    /** The credits of the session $s's spent whose debits are held until Ujeebu confirms them, each rounded up as its debit is; 0 when the AI is not counted. */
    private function heldOf(SearchState $s): float
    {
        if ($this->rate === null || !$this->countsAi() || $this->held === null) { return 0.0; }
        $credits = 0;
        foreach (($this->held)($s) as $usd) { $credits += $this->rate->credits($usd); }
        return (float) $credits;
    }

    /**
     * Whether a run ($pageCredits, $aiUsd, and an old record's planning not charged yet) fits in what the credit cap $cap leaves the
     * search session $s (null: a search not begun, nothing spent yet): what finishing takes, against the search's limits.
     */
    public function fitsCap(Dataset $ds, ?SearchState $s, float $pageCredits, float $aiUsd, float $cap): bool
    {
        return $this->estimate($pageCredits, $this->withPlanning($ds, $aiUsd)) <= max(0.0, $cap - ($s !== null ? $this->spent($ds, $s) : 0.0));
    }

    /** $aiUsd and, hosted with a rate, an old record's planning not charged yet (it goes with the next run); else as it is. */
    private function withPlanning(Dataset $ds, float $aiUsd): float
    {
        return $this->countsAi() ? $aiUsd + self::planningPending($ds) : $aiUsd;
    }

    /**
     * Where a run ($pageCredits of pages, $aiUsd of AI) takes the search session $s against its "ask me past" limit
     * (ask_credits): [crosses, the sums]. 'credits' when past it, null within it.
     *
     * @return array{0: ?string, 1: LimitSums}
     */
    public function crossing(Dataset $ds, SearchState $s, float $pageCredits, float $aiUsd): array
    {
        $sums = $this->sums($ds, $s, $pageCredits, $aiUsd, (float) $s->limits['ask_credits']);
        // A search whose credit limit the person lifted never asks about credits (SearchState::NO_CREDIT_LIMIT).
        return [SearchState::creditsLimited($s->limits) && $sums->past() ? 'credits' : null, $sums];
    }

    /** Whether the search session $s has spent its credit cap (max_credits). */
    public function capReached(Dataset $ds, SearchState $s): bool
    {
        return SearchState::creditsLimited($s->limits) && $this->spent($ds, $s) >= (float) $s->limits['max_credits'];
    }

    /**
     * What a pass of the search session $s may spend before the search asks: its "ask me past" limit less what it spent; null
     * with no credit limit (it never asks).
     */
    public function beforeAsking(Dataset $ds, SearchState $s): ?float
    {
        if (!SearchState::creditsLimited($s->limits)) { return null; }
        return (float) $s->limits['ask_credits'] - $this->spent($ds, $s);
    }

    /**
     * The "ask me past" limit a Proceed or a Go ahead sets: a credit past what the run ($pageCredits, $aiUsd) takes the search
     * to, in this basis, so the run it approves starts without asking again.
     */
    public function raisedPast(Dataset $ds, SearchState $s, float $pageCredits, float $aiUsd): int
    {
        return (int) ceil($this->sums($ds, $s, $pageCredits, $aiUsd, 0.0)->with) + 1;
    }

    /** $ds's search session as stored, null when it has none (or none that reads). */
    private static function stateOf(Dataset $ds): ?SearchState
    {
        if (!isset($ds->search['id'], $ds->search['status'])) { return null; }
        try { return SearchState::fromArray($ds->search); } catch (\Throwable) { return null; }
    }

    /** An old record's planning AI, in dollars, charged with the pass $runId (RunService::chargePlanning keeps it by pass). */
    private static function planningChargedWith(Dataset $ds, string $runId): float
    {
        $p = $ds->stats['planning'] ?? null;
        return max(0.0, (float) ($ds->stats['planning_charged'][$runId] ?? (is_array($p) && ($p['pass'] ?? null) === $runId ? ($p['usd'] ?? 0.0) : 0.0)));
    }

    /** An old record's planning AI, in dollars, not charged yet: the next pass carries it (stats.planning with no pass). */
    private static function planningPending(Dataset $ds): float
    {
        $p = $ds->stats['planning'] ?? null;
        return is_array($p) && !isset($p['pass']) ? max(0.0, (float) ($p['usd'] ?? 0.0)) : 0.0;
    }
}
