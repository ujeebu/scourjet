<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Clock;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};

/**
 * Decides what a pass does next and why it stops: the round number, the limits every read is
 * checked against (credit cap, deadline and the discovery deadline before it, row target, the
 * search's approval threshold, the owner's halt), the stop reason before and after each round
 * (the plateau tolerance among them), and whether a closing gap fill runs.
 *
 * It looks at the meter, the pass's tally, the clock, the owner's halt signal and the frontier.
 * What it changes is its own: the round number, the halt once seen, the last checked round's
 * seed productivity, and the meter's mark at a round's start (the round's credits count from
 * there). It reads no page, writes no row or frontier, and emits no event.
 */
final class CampaignScheduler
{
    /** Share of a pass's time kept for the closing gap fill: discovery stops before it. */
    public const FILL_RESERVE = 0.10;

    /** Fewest pages the automatic gap fill may read in a round, however few discovery read. */
    public const GAP_FILL_MIN_READS = 2;

    /** Stop reasons after which the closing gap fill runs (discovery is over, the pass is not). */
    private const CLOSING_FILL = ['no_moves', 'target_rows', 'unproductive_sources', 'deadline'];

    /** The current round (0 before the first). */
    private int $round = 0;
    /** True once the owner halted the run (or the sink answered 'halted'). */
    private bool $halted = false;
    /** Absolute time discovery stops (null: no deadline). */
    private readonly ?int $discoveryDeadline;
    /** @var callable():int */
    private $clock;
    /** @var callable|null fn(): bool — the owner's halt signal */
    private $haltProbe;
    /** The cursors the last checked round read, and the dry ones' labels (seed productivity). */
    private int $roundRead = 0;
    /** @var list<string> */
    private array $roundDry = [];

    /**
     * @param ?int $deadline absolute unix time the pass stops (null: no time limit)
     * @param ?callable():int $clock defaults to time()
     * @param ?callable():bool $haltProbe the owner's halt signal
     * @param ?float $approvalAllowance credits the pass may spend before the search's approval threshold
     */
    public function __construct(
        private readonly CostMeter $meter,
        private readonly PassTally $tally,
        private readonly int $maxCredits,
        private readonly int $targetRows,
        private readonly int $roundCap,
        private readonly int $tolerancePct,
        private readonly ?int $deadline = null,
        ?callable $clock = null,
        ?callable $haltProbe = null,
        private readonly ?float $approvalAllowance = null,
        private readonly float $leadReserve = self::LEAD_RESERVE,
        private readonly float $candidateMultiple = self::CANDIDATES_PER_TARGET,
        private readonly float $storedMultiple = self::STORED_PER_TARGET,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
        $this->haltProbe = $haltProbe;
        $this->startedAt = ($this->clock)();
        // The pass's credit cap is held on its meter: every request's worst must fit what it leaves before it is sent (CostMeter::hold).
        $this->meter->capAt($this->maxCredits);
        // The last FILL_RESERVE of the pass's time is kept for the closing gap fill: discovery
        // (reads, searches, enrichment) stops at the discovery deadline, the fill at the deadline.
        $this->discoveryDeadline = $deadline === null ? null
            : (int) floor($deadline - max(0, $deadline - ($this->clock)()) * self::FILL_RESERVE);
    }

    /** @param array<string,mixed> $budget the job's budget (max_credits, target_rows, max_iterations, plateau_tolerance_pct) */
    public static function forBudget(array $budget, CostMeter $meter, PassTally $tally, ?int $deadline, ?callable $clock, ?callable $haltProbe, ?float $approvalAllowance): self
    {
        return new self($meter, $tally,
            (int) $budget['max_credits'],
            (int) ($budget['target_rows'] ?? 0),
            // A round visits every open cursor, so the round cap is the iteration cap.
            max(1, (int) $budget['max_iterations']),
            // Plateau tolerance (operator setting): the % of the cursors read in a round allowed to
            // add nothing before the pass halts as "unproductive".
            max(1, min(100, (int) ($budget['plateau_tolerance_pct'] ?? 30))),
            $deadline, $clock, $haltProbe, $approvalAllowance,
            // The share of the pass's credits and discovery time kept for confirming its leads (budget lead_reserve_share).
            max(0.0, min(0.9, (float) ($budget['lead_reserve_share'] ?? self::LEAD_RESERVE))),
            // Candidates (thin rows and leads) the pass collects, as a multiple of its row target, before it only fills them (0: no bound).
            max(0.0, (float) ($budget['candidates_per_target'] ?? self::CANDIDATES_PER_TARGET)),
            // Rows that do not count yet the pass stores on any one page step (budget stored_candidates_per_target; 0: no bound).
            max(0.0, (float) ($budget['stored_candidates_per_target'] ?? self::STORED_PER_TARGET)));
    }

    /** Rows that do not count yet a pass stores, as a multiple of its row target, held on every page step (candidateBound). */
    public const STORED_PER_TARGET = 3.0;

    /** Candidates a pass collects (thin rows and open leads), as a multiple of its row target, before it fills them instead. */
    public const CANDIDATES_PER_TARGET = 2.0;

    /** True while the pass's candidates in hand are at their bound (fillFirst). */
    private bool $filling = false;

    /**
     * The candidates in hand that wait to be made rows (the pass's thin rows not tried yet, and
     * the leads whose follow-up is queued) are CANDIDATES_PER_TARGET times its row target or more:
     * no new entries are collected, the follow-ups are read and the fill spends what is left on the
     * rows in hand. Once they are worked off (followed, tried) collecting goes on.
     */
    public function fillFirst(int $openLeads): bool
    {
        $this->filling = $this->targetRows > 0 && $this->candidateMultiple > 0
            && $this->tally->thin() + $openLeads >= $this->candidateMultiple * $this->targetRows;
        return $this->filling;
    }

    /**
     * The most rows a pass stores that do not count toward its row target yet (thin rows, rows
     * the pass end will cut): STORED_PER_TARGET times its row target, rounded up; 0 for no bound
     * (no row target, or the multiple 0). Held on every page step (Campaign\PagePipeline), so one
     * page that lists hundreds of entries stores no more than this: the rest wait as leads.
     * (fillFirst's bound is checked between steps; one step could overshoot it without this.)
     */
    public function candidateBound(): int
    {
        return $this->targetRows > 0 && $this->storedMultiple > 0 ? (int) ceil($this->storedMultiple * $this->targetRows) : 0;
    }

    /** The candidates were at their bound when last asked (fillFirst). */
    public function filling(): bool { return $this->filling; }

    /** The share of a pass's credits and discovery time kept for following its leads while any are open. */
    public const LEAD_RESERVE = 0.4;

    private int $startedAt = 0;

    /**
     * The pass has spent all but its lead reserve (of its credits, or of its discovery time): while
     * leads are open, only their follow-ups are read from here on.
     */
    public function inLeadReserve(): bool
    {
        if ($this->leadReserve <= 0.0) { return false; }
        if ($this->maxCredits > 0 && $this->meter->capSpent() >= (1 - $this->leadReserve) * $this->maxCredits) { return true; }
        return $this->discoveryDeadline !== null
            && $this->passed(\App\Lib\Harvester\Llm\TimeMarks::LEAD_RESERVE, ($this->clock)() >= $this->discoveryDeadline - $this->leadReserve * max(0, $this->discoveryDeadline - $this->startedAt));
    }

    /**
     * Whether the pass's clock passed a time mark, as its clock says; while the run is recorded or
     * replayed (Llm\TimeMarks), the recording keeps where the run passed it and a replay, which takes
     * no time, passes it at that same point.
     */
    private function passed(string $mark, bool $onClock): bool
    {
        $tape = \App\Lib\Harvester\Llm\ActiveLlmTape::get();
        return $tape instanceof \App\Lib\Harvester\Llm\TimeMarks ? $tape->passed($mark, $onClock) : $onClock;
    }

    public function round(): int { return $this->round; }

    public function tolerancePct(): int { return $this->tolerancePct; }

    /** Start the next round: its number, and the meter's per-round delta from here. */
    public function beginRound(): int
    {
        $this->meter->markIteration();
        return ++$this->round;
    }

    // ── Limits ────────────────────────────────────────────────────────────────

    /** Past the pass's deadline (the closing fill's limit). */
    public function outOfTime(): bool
    {
        return $this->deadline !== null && $this->passed(\App\Lib\Harvester\Llm\TimeMarks::OUT_OF_TIME, ($this->clock)() >= $this->deadline);
    }

    /** Past the discovery deadline: reads, searches and enrichment stop, the closing fill may run. */
    public function discoveryOver(): bool
    {
        return $this->discoveryDeadline !== null && $this->passed(\App\Lib\Harvester\Llm\TimeMarks::DISCOVERY_OVER, ($this->clock)() >= $this->discoveryDeadline);
    }

    /** Credits left under the pass's credit cap (less what requests out hold), or null when it has none. */
    public function creditsLeft(): ?float
    {
        return $this->maxCredits > 0 ? max(0.0, $this->maxCredits - $this->meter->capSpent() - $this->meter->held()) : null;
    }

    /**
     * Credits left for discovery's new searches (the parked budgeted_frontier's round share): of the pass's credit cap or
     * the search's approval threshold, whichever is lower (the one set, when only one is), all but the lead reserve, less
     * what the pass spent; never below 0. Null when the pass has neither.
     */
    public function discoveryCreditsLeft(): ?float
    {
        $caps = array_values(array_filter([$this->maxCredits > 0 ? (float) $this->maxCredits : null, $this->approvalAllowance], 'is_float'));
        return $caps === [] ? null : max(0.0, (1 - $this->leadReserve) * min($caps) - $this->meter->capSpent());
    }

    /** Rows still to reach the row target (0 once it is met), or null when the pass has none. */
    public function rowsLeft(): ?int
    {
        return $this->targetRows > 0 ? max(0, $this->targetRows - $this->tally->counted()) : null;
    }

    /** The row target is reached: discovery stops at once, not after the page or the query. */
    public function targetMet(): bool
    {
        return $this->targetRows > 0 && $this->tally->counted() >= $this->targetRows;
    }

    /**
     * The pass's credit cap is spent (the monthly cap within it; hosted its AI with its pages: CostMeter::countAi), or a
     * request did not fit what it leaves at its worst
     * (CostMeter::capRefused: never sent, so the pass never passes its cap), or its spend guard refused a step for its
     * allowance (a search with an allowance: what is left does not cover the next step's worst cost).
     */
    public function creditsSpent(): bool
    {
        return $this->meter->capSpent() >= $this->maxCredits || $this->meter->capRefused() || \App\Lib\Harvester\Money\ActiveSpendGuard::windDown();
    }

    /**
     * The owner halted the run (cancelled, or the monthly cap): the sink answered 'halted', or
     * the owner's probe says so. Nothing more is read, saved or changed in the frontier.
     */
    public function isHalted(): bool
    {
        if (!$this->halted && $this->haltProbe !== null && ($this->haltProbe)()) {
            $this->halted = true;
        }
        return $this->halted;
    }

    /** The halt as known, without asking the owner again. */
    public function haltSeen(): bool { return $this->halted; }

    /** The sink answered 'halted'. */
    public function halt(): void { $this->halted = true; }

    /** A round reads no further step: the discovery deadline, the row target, the credit cap or a halt. */
    public function stopNow(): bool
    {
        return $this->discoveryOver() || $this->targetMet() || $this->creditsSpent() || $this->isHalted();
    }

    /** The discoverer stops paginating mid-step at the credit cap (a request it refused too), the discovery deadline, the row target or a halt. */
    public function discoveryStop(): bool
    {
        return ($this->maxCredits > 0 && ($this->meter->capSpent() >= $this->maxCredits || $this->meter->capRefused()))
            || $this->discoveryOver() || $this->targetMet() || $this->isHalted();
    }

    /** Detail reads stop at the discovery deadline, the credit cap, a halt and the search's approval threshold. */
    public function detailStop(): bool
    {
        return $this->discoveryOver() || $this->creditsSpent() || $this->isHalted()
            || ($this->approvalAllowance !== null && $this->meter->capSpent() >= $this->approvalAllowance);
    }

    /** The gap fill stops at the deadline, the credit cap and a halt. */
    public function fillStop(): bool
    {
        return $this->outOfTime() || $this->creditsSpent() || $this->isHalted();
    }

    /** The pass is over for unresolved search links: a halt or the deadline. */
    public function passOver(): bool
    {
        return $this->isHalted() || $this->outOfTime();
    }

    /** Pages the automatic fill may read after a round whose discovery read $pages. */
    public function fillReads(int $pages): int
    {
        return max(self::GAP_FILL_MIN_READS, $pages);
    }

    // ── Stop reasons ──────────────────────────────────────────────────────────

    /** Why no further round starts (null: one may). */
    public function stopBeforeRound(): ?string
    {
        return match (true) {
            $this->isHalted() => 'halted',
            $this->discoveryOver() => 'deadline',
            $this->round >= $this->roundCap => 'max_iterations',
            $this->creditsSpent() => 'max_credits',
            default => null,
        };
    }

    /**
     * Why the pass stops after a round that read $pages pages (null: the next round may start,
     * and the checks before it name a deadline or credit cap). Plateau tolerance over the
     * round's cursors: a cursor that added no entity and filled nothing is dry; it is checked
     * only once every open cursor has been read at least once (breadth first). A round that
     * read nothing while nothing new is left to search stops on no moves.
     *
     * @param callable(Cursor):bool $eligible
     */
    public function stopAfterRound(int $pages, bool $evaluated, Frontier $frontier, callable $eligible): ?string
    {
        if ($this->isHalted()) { return 'halted'; }
        if ($this->targetRows > 0 && $this->tally->counted() >= $this->targetRows) { return 'target_rows'; }
        if ($this->stopNow()) { return null; }

        $read = $frontier->roundCursors();
        // A pass does not end as unproductive while leads wait to be followed and its budget lasts.
        if ($read !== [] && $frontier->breadthDone($eligible) && $frontier->openLeads($eligible) === 0) {
            $dry = array_values(array_filter($read, static fn(Cursor $c) => $c->roundNew + $c->roundMerged === 0 && !self::readOnward($c)));
            $this->roundRead = count($read);
            $this->roundDry = array_map(static fn(Cursor $c) => $c->value, $dry);
            if (count($dry) >= max(1, (int) ceil(count($read) * $this->tolerancePct / 100))) {
                return 'unproductive_sources';
            }
        }
        if ($pages === 0 && !$frontier->hasUnstartedQuery($eligible) && ($evaluated || $frontier->hasOpen($eligible))) {
            // Nothing could be read: everything left is paused, failing or blocked this pass
            // (e.g. the LLM budget is spent), even after the evaluator's new queries.
            return 'no_moves';
        }
        return null;
    }

    /**
     * A search whose results are rows (Maps places, job postings) read onward to a later page (search_result_rows) after
     * pages that added rows: a later page that adds nothing ends that search there, as a query searched once ends after its
     * first page. It is no dry source for the plateau rule above: before, a round that read only such a page ended the pass
     * as unproductive_sources before the evaluator could propose its follow-up queries.
     */
    private static function readOnward(Cursor $c): bool
    {
        return $c->isQuery() && $c->page > 2 && $c->newEntities + $c->merged > 0;
    }

    /** Why a fill-only pass ended. */
    public function fillOnlyStop(): string
    {
        return match (true) {
            $this->isHalted() => 'halted',
            $this->outOfTime() => 'deadline',
            $this->creditsSpent() => 'max_credits',
            default => 'fill_complete',
        };
    }

    /**
     * Discovery is over (nothing left to read, the row target is met, the sources ran dry, or the
     * discovery deadline came — the pass's last FILL_RESERVE of time is kept for this): one
     * closing fill round, unless the run is halted.
     */
    public function closingFill(string $stop): bool
    {
        return in_array($stop, self::CLOSING_FILL, true) && !$this->isHalted();
    }

    /** @return array{planned:int, dry:int, tolerance_pct:int, dry_seeds:list<string>} the last checked round, for the plateau halt's explanation */
    public function seedProductivity(): array
    {
        return ['planned' => $this->roundRead, 'dry' => count($this->roundDry), 'tolerance_pct' => $this->tolerancePct, 'dry_seeds' => array_slice($this->roundDry, 0, 12)];
    }
}
