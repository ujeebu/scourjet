<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Domain\{CostEntry, Dataset, Run, RunStatus};
use App\Lib\Harvester\Service\BudgetLedger;

/**
 * What a search spent, and each of its runs, read from the dataset's cost lines (and the live pass's own events), the
 * one source every spend figure on the page comes from. It only reads: billing, debits and caps are their own.
 *
 * The rules, in order:
 * 1. A line of a data provider (any provider but LLM) is page credits; an LLM line is credits / 1000 AI dollars.
 * 2. Hosted, a line no one is charged for (BudgetLedger::isAbsorbedOp) or one held until Ujeebu confirms it
 *    ($notCharged) counts nowhere. Self-hosted counts them: the person's own key paid.
 * 3. A run's AI is one group, as its debit is: every LLM line of the run that is not an action's or a content check's
 *    (its tokens, its pass end, an old record's planning charged with it). Each action or content check line is a group of
 *    its own.
 * 4. A run going on now: its page credits and AI are the larger of its lines and its events (the sum of their credits,
 *    the last credits_total and llm_usd), so the figure never waits on a line or dips when one lands.
 * 5. A run with no line at all that is not going on (before the ledger): its summary's credits and llmUsd, each one its
 *    summary lacks from what the search logged of the run when it folded it (passLog: a pass reaped before its summary,
 *    measured from its events), so every place that says a run's spend says it by this one rule.
 * 6. Hosted, credits are the rounded page credits plus each group's AI as credits (its dollars at the six places its
 *    debit is stored at, rounded up, as each debit is); a group that can't be priced adds nothing and marks the figure
 *    unpriced. A run's AI is as its debits are: none for a pass given back (failed before storing a row), and each debit
 *    its pass end made apart (the checks after a stop, what a pass end run again found left) a group of its own.
 *    Self-hosted, credits are the page credits.
 * 7. Lines of no run, or of a run no longer listed (Start over deleted it), are outside runs: a deleted run's lines are
 *    grouped as a run's (it was billed so), every other LLM line is a group of its own: each planning step's (charged when
 *    it was done, its own debit: PlanningCharge), each action's, each content check's.
 * 8. The search is the runs and outside runs together. An old record's planning not charged yet (stats.planning with no
 *    pass, kept from before planning was charged step by step) is in it self-hosted (paid already), and kept apart hosted
 *    (charged with the next pass, as it was promised).
 * 9. The next run's estimate, while the search waits with one (pending.est_credits) or takes its first look before its plan
 *    card waits (FirstLook: the card's entry for the run after it), and what finishing takes beside it
 *    when that says more than the next run does (pending.to_finish: more runs, or more credits); an estimate with no AI
 *    figure at all says so (aiUnknown), never a zero. A decision of a search with an allowance (pending.decision_id) is
 *    in credits with its AI in them already (SearchLoop::decisionPending): its AI is counted once, never added again,
 *    and the planning an old first decision held in its figures (planning_credits, made before planning was charged step
 *    by step) is left out, as the header says the planning as spent. A decision made since holds no planning.
 * 10. The run an old record's planning not charged yet goes with: the one going on now, else the one after the newest.
 * 11. Each run's spend and the search's by part (SpendParts: the label of each line's op), from the same lines priced the
 *     same way, so the parts add up to the figure to the credit: hosted, the rounded page credits shared over the page
 *     parts and each debit's credits over the AI parts of that debit (PartTally); self-hosted, the AI parts in dollars. A
 *     run going on is split by its events (each becomes a line of its op) and its AI beyond its lines is its reading so
 *     far. A run whose figure holds spend no line or event names (rule 5) has no parts: the search's parts hold it as one.
 *
 * The pass contract: a pass of any kind is counted with no change here when its RunExecutor reports every spend
 * through the $onEvent RunCoordinator gives it (PassEventLog: an event's credits become a cost line, its metrics
 * credits_total and llm_usd are the pass's running totals) and returns its credits and its llmCredits (AI dollars
 * times 1000), which RunCoordinator writes as the closing lines.
 */
final class SpendSummary
{
    /**
     * @param array<string, SpendFigure> $runs by run id
     * @param list<string> $fromSummaries the runs rule 5 read from their summaries (no line, not going on)
     * @param bool $runGoesOn a run goes on now (rule 10: an old record's planning not charged yet is charged with it)
     * @param array<string, ?list<SpendPart>> $runParts each run's parts (rule 11), null for a run that can't be split
     * @param list<SpendPart> $searchParts the search's parts (rule 11)
     * @param array<string, int> $runNumbers each run's number on screen (its cycle), by run id
     */
    public function __construct(
        public readonly SpendFigure $search,
        public readonly array $runs,
        public readonly SpendFigure $outsideRuns,
        public readonly ?SpendFigure $next,
        public readonly float $planningPendingUsd,
        public readonly ?int $planningPendingCredits,
        public readonly int $nextRun,
        public readonly ?SpendFigure $finish = null,
        private readonly array $fromSummaries = [],
        public readonly bool $runGoesOn = false,
        private readonly array $runParts = [],
        private readonly array $searchParts = [],
        private readonly array $runNumbers = [],
    ) {}

    /**
     * @param list<Run> $runs the dataset's runs
     * @param list<CostEntry> $lines the dataset's cost lines
     * @param list<array<string,mixed>> $liveEvents RunEvent::toArray() of the live run
     * @param list<string> $notCharged the ids of the lines held until Ujeebu confirms them
     */
    public static function compute(Dataset $ds, array $runs, array $lines, array $liveEvents, ?string $liveRunId, SpendPricing $p, array $notCharged = []): self
    {
        $byRun = [];
        foreach ($lines as $l) { $byRun[$l->runId][] = $l; }

        $figures = [];
        $fromSummaries = [];
        $newest = 0;
        $goingOn = null;
        $runParts = [];
        $numbers = [];
        foreach ($runs as $r) {
            $live = $r->id === $liveRunId && self::goesOn($r);
            [$figures[$r->id], $runParts[$r->id]] = self::runSpend($r, $byRun[$r->id] ?? [], $live ? $liveEvents : [], $live, $p, $notCharged, self::logged($ds, $r));
            $numbers[$r->id] = $r->cycle;
            $newest = max($newest, $r->cycle);
            if (self::goesOn($r)) { $goingOn = max($goingOn ?? 0, $r->cycle); }
            elseif (($byRun[$r->id] ?? []) === []) { $fromSummaries[] = (string) $r->id; }
        }

        $held = array_flip($notCharged);
        $outside = SpendFigure::zero($p->hosted);
        $outsideParts = [];
        foreach ($byRun as $runId => $own) {
            if (isset($figures[$runId])) { continue; }
            [$page, $passAi, $groups, $by] = self::tally($own, $p, $held, (string) $runId === '');
            $outside = $outside->plus(self::figure($p, $page, $passAi, $groups, false));
            $outsideParts[] = $by->split($p, $page, $passAi, [$passAi], $groups) ?? [];   // lines only: always split
        }

        $search = array_reduce($figures, static fn(SpendFigure $sum, SpendFigure $f): SpendFigure => $sum->plus($f), SpendFigure::zero($p->hosted))->plus($outside);
        $planning = $ds->stats['planning'] ?? null;
        $pendingUsd = is_array($planning) && !isset($planning['pass']) ? max(0.0, (float) ($planning['usd'] ?? 0.0)) : 0.0;
        if (!$p->hosted && $pendingUsd > 0.0) {
            $search = $search->plus(new SpendFigure(false, 0.0, $pendingUsd, 0, null, false, false));
            $outsideParts[] = [new SpendPart(SpendParts::labelOf(BudgetLedger::PLANNING_OP), 0, $pendingUsd)];
        }

        // Rule 11: the search's parts are its runs' and what it spent outside runs; a run that can't be split is one part.
        $all = [];
        foreach ($figures as $id => $f) {
            $own = $runParts[$id];
            $all[] = $own ?? ($f->isZero() ? [] : [new SpendPart(SpendParts::unsplit(), $f->credits, $f->aiUsd, $f->unpriced)]);
            if ($own !== null) { $runParts[$id] = self::ordered($own, $p->hosted); }
        }

        $next = self::next($ds, $p);
        return new self($search, $figures, $outside, $next, $pendingUsd, $p->aiCredits($pendingUsd), $goingOn ?? $newest + 1,
            $next !== null ? self::finish($ds, $p) : null, $fromSummaries, $goingOn !== null,
            $runParts, self::ordered(self::merged([...$all, ...$outsideParts]), $p->hosted), $numbers);
    }

    /**
     * The dataset's spend from $ledger as it stands (read again once a line is written or a run moves on), priced at $p:
     * both made by the composition root (SpendRoot) for this render or stream.
     *
     * @param list<Run> $runs the dataset's runs
     * @param list<array<string,mixed>> $liveEvents RunEvent::toArray() of the live run
     */
    public static function forDataset(SpendLedger $ledger, Dataset $ds, array $runs, SpendPricing $p, array $liveEvents = [], ?string $liveRunId = null): self
    {
        $lines = $ledger->lines($ds, $runs, $liveRunId);
        return self::compute($ds, $runs, $lines, $liveEvents, $liveRunId, $p, $ledger->notCharged($ds, $lines, $p->hosted));
    }

    /**
     * What every place on the page prints, as strings (templates print these, never a figure object), with the figures
     * behind them for the places that weigh them: the header's line, the short figure beside the status pill
     * (SpendCopy::short), the next run's estimate as its own line ("Run 1, estimated: ..." before the first run, else
     * "Next run: ..."), its price alone and with its "about" where it reads (nextAbout: "about 640 credits and $0.31 of
     * AI", never "about AI"), the same of what finishing takes ('' without), each run's figure (live: "so far"), the run
     * going on now (its figure the page follows live), the search's own figure and its cost a row over $rows rows kept
     * ('' before the first row), the legend of the edition's units (a line of the strip in every state), the breakdown
     * (rule 11: each run newest first with its new rows from $newRows, and the search's parts), and a signature that moves
     * when any of the words do.
     *
     * @param array<string, int> $newRows the rows each run added, by run id (a run not in it says none)
     * @return array{line: string, short: string, next: string, nextPrice: string, nextAbout: string, finishPrice: string,
     *   finishAbout: string, nextFigure: ?array{credits: int, aiUsd: float, money: ?float, unpriced: bool},
     *   runs: array<string, string>, liveRun: ?string, search: array{credits: int, aiUsd: float, money: ?float, unpriced: bool},
     *   searchText: string, perRow: string, legend: string, breakdown: array{runs: list<array{id: string, n: int, figure: string,
     *   rows: string, name: string, live: bool, parts: ?list<array{label: string, amount: string}>}>,
     *   parts: list<array{label: string, amount: string}>}, signature: string}
     */
    public function view(int $rows = 0, array $newRows = []): array
    {
        $runs = [];
        $liveRun = null;
        foreach ($this->runs as $id => $f) {
            $runs[(string) $id] = SpendCopy::figure($f, $f->live);
            if ($f->live && $liveRun === null) { $liveRun = (string) $id; }
        }
        $v = [
            'line'       => SpendCopy::header($this),
            'short'      => SpendCopy::short($this),
            'tiny'       => SpendCopy::tiny($this),
            'next'       => SpendCopy::next($this->next, $this->nextRun),
            'nextPrice'  => $this->next !== null ? SpendCopy::price($this->next) : '',
            'nextAbout'  => $this->next !== null ? SpendCopy::about($this->next) : '',
            'finishPrice' => $this->finish !== null ? SpendCopy::price($this->finish) : '',
            'finishAbout' => $this->finish !== null ? SpendCopy::about($this->finish) : '',
            'nextFigure' => $this->next !== null ? self::figureOf($this->next) : null,
            'runs'       => $runs,
            'liveRun'    => $liveRun,
            'search'     => self::figureOf($this->search),
            'searchText' => SpendCopy::figure($this->search, $this->search->live),
            'perRow'     => SpendCopy::perRow($this->search, $rows),
            'legend'     => SpendCopy::legend($this->search->hosted),
            'breakdown'  => $this->breakdown($newRows),
        ];
        $v['signature'] = md5((string) json_encode([$v['line'], $v['short'], $v['next'], $v['nextPrice'], $v['finishPrice'], $v['runs'], $v['liveRun'], $v['perRow'], $v['breakdown']]));
        return $v;
    }

    /**
     * Rule 11 in words: each run newest first (its number, its figure, its new rows, the name its line is read by, its parts:
     * null when it can't be split), and the search's parts.
     *
     * @param array<string, int> $newRows
     * @return array{runs: list<array{id: string, n: int, figure: string, rows: string, name: string, live: bool,
     *   parts: ?list<array{label: string, amount: string}>}>, parts: list<array{label: string, amount: string}>}
     */
    private function breakdown(array $newRows): array
    {
        $hosted = $this->search->hosted;
        $say = static fn(array $parts): array => array_map(static fn(SpendPart $x): array => ['label' => $x->label, 'amount' => SpendCopy::part($x, $hosted)], $parts);
        $runs = [];
        foreach ($this->runs as $id => $f) {
            $id = (string) $id;
            $n = (int) ($this->runNumbers[$id] ?? 0);
            $figure = SpendCopy::runFigure($f);
            $rows = array_key_exists($id, $newRows) ? SpendCopy::newRows((int) $newRows[$id]) : '';
            $parts = $this->runParts[$id] ?? null;
            $runs[] = ['id' => $id, 'n' => $n, 'figure' => $figure, 'rows' => $rows, 'name' => \App\Lib\Harvester\Service\FirstLook::runName($n) . ': ' . $figure . ($rows !== '' ? ', ' . $rows : ''),
                'live' => $f->live, 'parts' => $parts === null ? null : $say($parts)];
        }
        usort($runs, static fn(array $a, array $b): int => $b['n'] <=> $a['n']);
        // A search none of whose spend can be split says no parts: its total and its runs say it all.
        $split = array_filter($this->searchParts, static fn(SpendPart $x): bool => $x->label !== SpendParts::unsplit());
        return ['runs' => $runs, 'parts' => $split === [] ? [] : $say($this->searchParts)];
    }

    /** @return array{credits: int, aiUsd: float, money: ?float, unpriced: bool} */
    private static function figureOf(SpendFigure $f): array
    {
        return ['credits' => $f->credits, 'aiUsd' => $f->aiUsd, 'money' => $f->money, 'unpriced' => $f->unpriced];
    }

    /**
     * One run's spend (rules 1 to 6): $lines may hold other runs' lines, only its own are read.
     * @param list<CostEntry> $lines
     * @param list<array<string,mixed>> $events RunEvent::toArray() of the run, read when $live
     * @param list<string> $notCharged
     * @param array<string,mixed> $logged what the search logged of the run when it folded it (its passLog entry), read by rule 5
     */
    public static function forRun(Run $run, array $lines, array $events, bool $live, SpendPricing $p, array $notCharged = [], array $logged = []): SpendFigure
    {
        return self::runSpend($run, $lines, $events, $live, $p, $notCharged, $logged)[0];
    }

    /**
     * One run's figure (forRun) and its parts from the same tally at the same price (rule 11), null when they can't be split.
     * @param list<CostEntry> $lines @param list<array<string,mixed>> $events @param list<string> $notCharged
     * @param array<string,mixed> $logged
     * @return array{0: SpendFigure, 1: ?list<SpendPart>}
     */
    private static function runSpend(Run $run, array $lines, array $events, bool $live, SpendPricing $p, array $notCharged, array $logged): array
    {
        [$page, $passAi, $groups, $apart, $by, $passAiAll] = self::tallyRun($run, $lines, $events, $live, $p, $notCharged, $logged);
        return [self::figure($p, $page, $passAi, [...$groups, ...$apart], $live), $by->split($p, $page, $passAiAll, [$passAi, ...$apart], $groups)];
    }

    /**
     * The AI dollars of $run's own debits as forRun counts them (rules 3, 5 and 6: its tokens, its pass end and the planning
     * charged with it; none for a pass given back; each debit its pass end made apart on its own), its actions' lines left
     * out: for a reader that counts the actions by themselves (LimitCredits). A run that is not going on.
     *
     * @param list<CostEntry> $lines @param list<string> $notCharged @param array<string,mixed> $logged
     * @return list<float>
     */
    public static function passDebitsUsd(Run $run, array $lines, SpendPricing $p, array $notCharged = [], array $logged = []): array
    {
        [, $passAi, , $apart] = self::tallyRun($run, $lines, [], false, $p, $notCharged, $logged);
        return [$passAi, ...$apart];
    }

    /**
     * The AI dollars of each content check among $lines made at or after $since (epoch seconds: a search session's start), as
     * rule 3 counts each (a BudgetLedger::POLICY_OP line, a group of its own): for a reader that counts a session's checks by
     * themselves (LimitCredits). Held ones too: rule 2 leaves a held debit out of the header until Ujeebu confirms it, and the
     * credit limits count it then already, as they count a held action's (AiActions' session total).
     *
     * @param list<CostEntry> $lines
     * @return list<float>
     */
    public static function checksUsd(array $lines, int $since = 0): array
    {
        $out = [];
        foreach ($lines as $l) {
            if ($l->provider !== 'LLM' || $l->op !== BudgetLedger::POLICY_OP) { continue; }
            $at = strtotime($l->ts, \App\Lib\Clock::now());
            if ($since > 0 && $at !== false && $at < $since) { continue; }
            $out[] = $l->credits / 1000.0;   // $1 = 1000 ledger credits, as every AI line
        }
        return $out;
    }

    /**
     * The AI dollars of each debit among $lines held until Ujeebu confirms it ($notCharged: an action's or a content check's,
     * rule 2), made at or after $since (epoch seconds: a search session's start): what the header leaves out until then, for a
     * reader that counts it already and says it apart (LimitCredits, the limit decision).
     *
     * @param list<CostEntry> $lines @param list<string> $notCharged
     * @return list<float>
     */
    public static function heldUsd(array $lines, array $notCharged, int $since = 0): array
    {
        if ($notCharged === []) { return []; }
        $held = array_flip($notCharged);
        $out = [];
        foreach ($lines as $l) {
            if (!isset($held[$l->id]) || $l->provider !== 'LLM') { continue; }
            $at = strtotime($l->ts, \App\Lib\Clock::now());
            if ($since > 0 && $at !== false && $at < $since) { continue; }
            $out[] = $l->credits / 1000.0;
        }
        return $out;
    }

    /**
     * Rules 1 to 6 for one run: [page credits, its pass's AI dollars, each group of its own (actions, content checks), each
     * debit its pass end made apart, what they spent by part (rule 11), its pass's AI dollars before the bill gave any back
     * or took any apart].
     *
     * @param list<CostEntry> $lines @param list<array<string,mixed>> $events @param list<string> $notCharged @param array<string,mixed> $logged
     * @return array{0: float, 1: float, 2: list<float>, 3: list<float>, 4: PartTally, 5: float}
     */
    private static function tallyRun(Run $run, array $lines, array $events, bool $live, SpendPricing $p, array $notCharged, array $logged): array
    {
        $own = array_values(array_filter($lines, static fn(CostEntry $l): bool => $l->runId === $run->id));
        [$page, $passAi, $groups, $by] = self::tally($own, $p, array_flip($notCharged), false);
        if ($live) {
            $sum = 0.0; $total = 0.0; $ai = 0.0; $byEvent = [];
            foreach ($events as $e) {
                if (($e['runId'] ?? $run->id) !== $run->id) { continue; }
                $m = (array) ($e['metrics'] ?? []);
                $c = (float) ($e['credits'] ?? 0.0);
                $sum += $c;
                // An event's credits become a line of op <stage>:<type> (Pass\PassEventLog): its part is that line's.
                if ($c > 0.0) {
                    $label = SpendParts::labelOf((string) ($e['stage'] ?? '') . ':' . (string) ($e['type'] ?? ''));
                    $byEvent[$label] = ($byEvent[$label] ?? 0.0) + $c;
                }
                $total = max($total, (float) ($m['credits_total'] ?? 0.0));
                $ai = max($ai, (float) ($m['llm_usd'] ?? 0.0));
            }
            // Rule 11 while it goes on: its events name the page credits its lines don't hold yet, and the AI beyond its
            // lines is the pass's reading so far (its llm:tokens line once it ends: BudgetLedger::recordLlmSpend).
            if ($sum > $page) { $by->page = $byEvent; }
            if ($ai > $passAi) { $by->addPassAi(SpendParts::labelOf('llm:tokens'), $ai - $passAi); }
            $page = max($page, $sum, $total);
            $passAi = max($passAi, $ai);
        } elseif ($own === []) {
            $page = (float) ($run->summary['credits'] ?? $logged['credits'] ?? 0.0);
            $passAi = (float) ($run->summary['llmUsd'] ?? $logged['llm_usd'] ?? 0.0);
        }
        $apart = [];
        $all = $passAi;
        if ($p->hosted && !$live) { [$passAi, $apart] = self::asBilled($run, $passAi); }
        return [$page, $passAi, $groups, $apart, $by, $all];
    }

    /**
     * Rule 6, hosted: a run's AI as its debits are. A pass given back (it failed before storing a row:
     * HostedPassBilling::refunds) is billed no AI. The AI its pass end debited apart (a stopped pass's checks after its stop,
     * or what a pass end run again found left: HostedPassBilling::settleRemainder) is a group per debit, as each is rounded
     * up on its own (remainders). Never more apart than the run's AI. [the pass's AI, each debit apart].
     * @return array{0: float, 1: list<float>}
     */
    private static function asBilled(Run $run, float $passAi): array
    {
        if (self::refunded($run)) { return [0.0, []]; }
        $groups = [];
        foreach (self::remainders($run) as $usd) {
            $apart = min($passAi, $usd);
            if ($apart <= 0.0) { break; }
            $groups[] = $apart;
            $passAi -= $apart;
        }
        return [$passAi, $groups];
    }

    /**
     * The dollars of each debit the run's pass end made apart: summary.endFilters.debits_usd, one entry a debit, and what
     * their sum debited_usd holds beyond that list as one more (a run written before the list had the sum alone).
     * @return list<float>
     */
    private static function remainders(Run $run): array
    {
        $job = (array) ($run->summary['endFilters'] ?? []);
        $each = array_values(array_filter(array_map(static fn(mixed $u): float => (float) $u, (array) ($job['debits_usd'] ?? [])), static fn(float $u): bool => $u > 0.0));
        $rest = round(max(0.0, (float) ($job['debited_usd'] ?? 0.0)) - array_sum($each), 6);
        return $rest > 0.0 ? [...$each, $rest] : $each;
    }

    /** A run's figure; zero for a run this summary doesn't hold. */
    public function run(string $runId): SpendFigure
    {
        return $this->runs[$runId] ?? SpendFigure::zero($this->search->hosted);
    }

    /**
     * Rule 11: what the search spent by part ($runId null), or one run, largest first, a part with nothing spent left out.
     * Null for a run that can't be split (its figure is all it says); [] for a run this summary doesn't hold.
     *
     * @return ?list<SpendPart>
     */
    public function parts(?string $runId = null): ?array
    {
        if ($runId === null) { return $this->searchParts; }
        return array_key_exists($runId, $this->runParts) ? $this->runParts[$runId] : [];
    }

    /**
     * Rule 5's runs together: those with no cost line at all that don't go on (older than the ledger), read from their
     * summaries. A page that adds up cost lines (Usage) counts them by this, so it says what the command center says.
     */
    public function fromSummaries(): SpendFigure
    {
        return array_reduce($this->fromSummaries, fn(SpendFigure $sum, string $id): SpendFigure => $sum->plus($this->run($id)), SpendFigure::zero($this->search->hosted));
    }

    /** What the search spent on planning (rule 11's part of it: its steps, self-hosted an old record's not charged yet), or null. */
    public function planningPart(): ?SpendPart
    {
        $planning = SpendParts::labelOf(BudgetLedger::PLANNING_OP);
        foreach ($this->searchParts as $part) { if ($part->label === $planning && !$part->isZero($this->search->hosted)) { return $part; } }
        return null;
    }

    /**
     * The search spent something, and all of it on planning (its parts are planning alone: the steps charged so far, and
     * self-hosted an old record's planning not charged yet, paid already).
     */
    public function onlyPlanning(): bool
    {
        if ($this->search->isZero() || $this->searchParts === []) { return false; }
        $planning = SpendParts::labelOf(BudgetLedger::PLANNING_OP);
        foreach ($this->searchParts as $part) { if ($part->label !== $planning) { return false; } }
        return true;
    }

    /** @return array<string,mixed> the search's passLog entry of $r (rule 5), [] when it logged none */
    private static function logged(Dataset $ds, Run $r): array
    {
        $log = $ds->search['passLog'][$r->id] ?? null;
        return is_array($log) ? $log : [];
    }

    private static function goesOn(Run $r): bool
    {
        return $r->status === RunStatus::Running || $r->status === RunStatus::Queued;
    }

    /**
     * Rules 1 to 3 over some lines: [page credits, the pass's AI dollars, the AI dollars of each group of its own, what they
     * spent by part (rule 11)].
     * @param list<CostEntry> $lines
     * @param array<string, int> $held line ids not charged yet, as keys
     * @return array{0: float, 1: float, 2: list<float>, 3: PartTally}
     */
    private static function tally(array $lines, SpendPricing $p, array $held, bool $eachAiLineAlone): array
    {
        $page = 0.0; $passAi = 0.0; $groups = [];
        $by = new PartTally();
        foreach ($lines as $l) {
            if ($p->hosted && (BudgetLedger::isAbsorbedOp($l->op) || isset($held[$l->id]))) { continue; }
            $label = SpendParts::labelOf($l->op);
            if ($l->provider !== 'LLM') { $page += $l->credits; $by->addPage($label, $l->credits); continue; }
            $usd = $l->credits / 1000.0;   // $1 = 1000 ledger credits, as every AI line
            if ($eachAiLineAlone || BudgetLedger::isActionOp($l->op) || $l->op === BudgetLedger::POLICY_OP) { $groups[] = $usd; $by->groups[] = $label; }
            else { $passAi += $usd; $by->addPassAi($label, $usd); }
        }
        return [$page, $passAi, $groups, $by];
    }

    /** Rule 6. @param list<float> $groups */
    private static function figure(SpendPricing $p, float $page, float $passAi, array $groups, bool $live): SpendFigure
    {
        $aiUsd = $passAi + array_sum($groups);
        $credits = (int) round($page);
        if (!$p->hosted) { return new SpendFigure(false, $page, $aiUsd, $credits, null, false, $live); }
        $unpriced = false;
        foreach ([$passAi, ...$groups] as $usd) {
            $c = self::debitCredits($p, $usd);
            if ($c === null) { $unpriced = true; } else { $credits += $c; }
        }
        return new SpendFigure(true, $page, $aiUsd, $credits, $unpriced ? null : $p->money($credits), $unpriced, $live);
    }

    /**
     * Rule 6, hosted: the credits one debit of $usd of AI is billed at, as its debit is stored and billed
     * (BillingOutbox::record: six places), null without a price. A figure and its parts (PartTally) price each debit by it.
     */
    public static function debitCredits(SpendPricing $p, float $usd): ?int
    {
        return $p->aiCredits(round($usd, 6));
    }

    /**
     * Rule 11: the parts of the same label as one.
     * @param list<list<SpendPart>> $lists
     * @return list<SpendPart>
     */
    private static function merged(array $lists): array
    {
        $by = [];
        foreach ($lists as $parts) {
            foreach ($parts as $part) { $by[$part->label] = isset($by[$part->label]) ? $by[$part->label]->plus($part) : $part; }
        }
        return array_values($by);
    }

    /**
     * Rule 11: the parts to say, largest first (ties in SpendParts' order), a part with nothing spent left out. Hosted by
     * their credits, AI that can't be priced last; self-hosted the parts in credits first, then the AI ones by their
     * dollars (two bills, never weighed against each other).
     * @param list<SpendPart> $parts
     * @return list<SpendPart>
     */
    private static function ordered(array $parts, bool $hosted): array
    {
        $parts = array_values(array_filter($parts, static fn(SpendPart $x): bool => !$x->isZero($hosted)));
        usort($parts, static fn(SpendPart $a, SpendPart $b): int => ($a->credits === 0) <=> ($b->credits === 0)
            ?: $b->credits <=> $a->credits
            ?: ($hosted ? 0 : $b->aiUsd <=> $a->aiUsd)
            ?: SpendParts::rank($a->label) <=> SpendParts::rank($b->label)
            ?: strcmp($a->label, $b->label));
        return $parts;
    }

    /**
     * Rule 9: the pending entry the next run's estimate is said from: the one the search waits on, or, while its first look runs
     * (FirstLook), the plan card's for the run after it; [] for none.
     * @return array<string, mixed>
     */
    private static function pendingOf(Dataset $ds): array
    {
        $status = $ds->search['status'] ?? null;
        if ($status === 'waiting') { return is_array($ds->search['pending'] ?? null) ? $ds->search['pending'] : []; }
        if (\App\Lib\Harvester\Service\FirstLook::passNow($ds)) { return (array) ($ds->search['sample']['review'] ?? []); }
        return [];
    }

    /** Rule 9: the estimate the search waits on, its page credits and its AI (not estimated when it has no AI figure). */
    private static function next(Dataset $ds, SpendPricing $p): ?SpendFigure
    {
        $pending = self::pendingOf($ds);
        if (!isset($pending['est_credits'])) { return null; }
        if (self::allIn($pending)) { return self::inCredits($p, (float) $pending['est_credits'] - self::planningIn($pending), (float) ($pending['est_ai_usd'] ?? $pending['llm_usd'] ?? 0.0)); }
        return self::estimate($p, (float) $pending['est_credits'], $pending['est_ai_usd'] ?? $pending['llm_usd'] ?? null);
    }

    /**
     * Rule 9: what finishing takes beside the next run's estimate (pending.to_finish), null without it or when it says no
     * more than the next run does (one run, no more credits).
     */
    private static function finish(Dataset $ds, SpendPricing $p): ?SpendFigure
    {
        $pending = self::pendingOf($ds);
        $to = $pending['to_finish'] ?? null;
        if (!is_array($to) || !isset($to['credits'])) { return null; }
        if ((int) ($to['passes'] ?? 1) <= 1 && (float) $to['credits'] <= (float) ($pending['est_credits'] ?? 0) + 0.5) { return null; }
        if (self::allIn($pending)) { return self::inCredits($p, (float) $to['credits'] - self::planningIn($pending), (float) ($to['llm_usd'] ?? 0.0)); }
        return self::estimate($p, (float) $to['credits'], $to['llm_usd'] ?? null);
    }

    /**
     * An estimate made elsewhere in the next run's units (Retry's, a fill's): its page credits and its AI dollars, $aiUsd
     * null when it has no AI figure (said not estimated, never zero). Hosted, the AI is turned into credits by the price.
     */
    public static function priced(SpendPricing $p, float $pageCredits, ?float $aiUsd): SpendFigure
    {
        return self::estimate($p, $pageCredits, $aiUsd);
    }

    /** Rule 9: a decision of a search with an allowance, whose estimate is in credits with its AI in them already. */
    private static function allIn(array $pending): bool
    {
        return is_string($pending['decision_id'] ?? null) && $pending['decision_id'] !== '';
    }

    /** Rule 9: the planning credits an old first decision of an allowance holds in its figures (said in the header); 0 since. */
    private static function planningIn(array $pending): float
    {
        return max(0.0, (float) ($pending['planning_credits'] ?? 0));
    }

    /**
     * Rule 9: an estimate already in credits with its AI in them ($aiUsd, what of it is AI, said for the card only): its
     * credits as they are (never its AI again), its money at the price. Self-hosted, as any estimate (no allowance there).
     */
    private static function inCredits(SpendPricing $p, float $credits, float $aiUsd): SpendFigure
    {
        if (!$p->hosted) { return self::estimate($p, $credits, $aiUsd); }
        $all = (int) round($credits);
        $ai = $p->aiCredits(round(max(0.0, $aiUsd), 6)) ?? 0;
        return new SpendFigure(true, (float) max(0, $all - $ai), max(0.0, $aiUsd), $all, $p->money($all), false, false);
    }

    /** An estimate's figure: its page credits and its AI dollars, $aiUsd null when it has no AI figure (aiUnknown). */
    private static function estimate(SpendPricing $p, float $pageCredits, mixed $aiUsd): SpendFigure
    {
        $f = self::figure($p, $pageCredits, max(0.0, (float) ($aiUsd ?? 0.0)), [], false);
        return is_numeric($aiUsd) ? $f : new SpendFigure($f->hosted, $f->pageCredits, $f->aiUsd, $f->credits, $f->money, $f->unpriced, false, true);
    }

    /**
     * Whether $pass's AI is given back rather than charged: it failed before storing any row. Its AI and the planning charged
     * with it are then no one's bill (rule 6), in both editions (hosted, its debit is refunded: HostedPassBilling::refunds).
     */
    public static function refunded(\App\Lib\Harvester\Domain\Run $pass): bool
    {
        return $pass->status === \App\Lib\Harvester\Domain\RunStatus::Failed && (int) ($pass->summary['newRows'] ?? 0) === 0;
    }
}
