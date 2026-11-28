<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{CostEntry, CostLedger};
use App\Lib\Harvester\Repository\CostRepository;
use App\Lib\Harvester\Repository\RunRepository;

/** The money of a search: what it spent, and the cost lines a run closes with. */
final class BudgetLedger
{
    /** The reading LLM's cost of one record read, in USD (a short page in, a record out). */
    /** The AI of one page read when the dataset has no history: $0.004 at the old estimate, x1.75 at the API's own count. */
    public const LLM_USD_PER_READ = 0.007;

    public function __construct(
        private readonly ?CostRepository $costRepo,
        private readonly RunRepository $runs,
        private readonly RunJournal $journal,
    ) {}

    public function cost(string $scopeType, string $scopeId): CostLedger
    {
        if ($this->costRepo === null) {
            throw new \RuntimeException('RunService: cost() requires a CostRepository.');
        }
        return $this->costRepo->ledger($scopeType, $scopeId);
    }

    /**
     * A token that moves each time a cost line of $datasetId is written, leaving out run $exceptRun's lines
     * (CostRepository::writeMark); null without a cost ledger.
     */
    public function costMark(string $datasetId, string $exceptRun = ''): ?string
    {
        return $this->costRepo?->writeMark($datasetId, $exceptRun);
    }

    /**
     * The data-provider credits the dataset spent this calendar month (UTC), the monthly cap's
     * measure. LLM spend is its own line, outside the credit caps.
     */
    public function creditsSpentThisMonth(string $datasetId): float
    {
        if ($this->costRepo === null) {
            return 0.0;
        }
        $month = gmdate('Y-m', Clock::now());
        $spent = 0.0;
        foreach ($this->costRepo->ledger('dataset', $datasetId)->entries as $e) {
            if ($e->provider !== 'LLM' && str_starts_with((string) $e->ts, $month)) {
                $spent += (float) $e->credits;
            }
        }
        return $spent;
    }

    /**
     * A halted run (cancelled, or stopped at the monthly cap) skips finalize, so the credits it
     * spent after its last event would be lost: the engine meter's tally minus what its events
     * carried is recorded once, as one closing cost line, and the run's summary takes the
     * tally. The caller holds the search lock (see RunCoordinator), so a pass already folded into
     * its search gets the shortfall added there, and one not yet folded is folded later from
     * the tally, never both.
     *
     * @return float|null the shortfall (0.0 when none), or null when the run's credits were recorded already
     */
    public function recordHaltShortfall(string $datasetId, string $runId, float $spentRun, float $tally, int $merged = 0, int $filled = 0): ?float
    {
        $run = $this->runs->find($runId);
        if ($run === null || isset($run->summary['credits'])) {
            return null;   // recorded already
        }
        $short = $tally - $spentRun;
        if ($short > 0.0 && $this->costRepo !== null) {
            $this->costRepo->record(new CostEntry(
                id:        bin2hex(random_bytes(8)),
                datasetId: $datasetId,
                runId:     $runId,
                provider:  'engine',
                op:        'discover:final',
                credits:   $short,
                ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            ));
        }
        // What the pass merged and filled counts as progress too (the search's rule 8).
        $this->runs->save($run->with(['summary' => $run->summary + ['credits' => max($tally, $spentRun), 'merged' => $merged, 'filled' => $filled]]));
        return max(0.0, $short);
    }

    /** The ops a pass's own AI is kept on: its reading and checks, and the parts of it said apart (PASS_AI_PARTS). */
    public const PASS_AI_OPS = ['llm:tokens', ...self::PASS_AI_PARTS];

    /** The parts of a pass's AI kept on lines of their own, so the spend breakdown says them (spend-parts.json). */
    public const PASS_AI_PARTS = [\App\Lib\Engine\Run\SourceSamples::OP];

    /**
     * Record a run's LLM token cost as its own provider line. Data-provider credits are metered
     * against the cap; LLM cost is surfaced on Costs (and checked by the LLM budget). $parts (op => credits, an op of
     * PASS_AI_PARTS: the judged samples' AI) are the parts of it said apart, each on a line of its own within the total;
     * the rest is the llm:tokens line. The total is the same either way.
     *
     * @param array<string, float> $parts
     */
    public function recordLlmSpend(string $datasetId, string $runId, float $llmCredits, array $parts = []): void
    {
        if ($this->costRepo === null || $llmCredits <= 0.0) {
            return;
        }
        $rest = $llmCredits;
        foreach ($parts as $op => $credits) {
            $credits = min($rest, max(0.0, (float) $credits));
            if (!in_array($op, self::PASS_AI_PARTS, true) || $credits <= 0.0) { continue; }
            $this->llmLine($datasetId, $runId, (string) $op, $credits);
            $rest -= $credits;
        }
        if ($rest > 0.0) { $this->llmLine($datasetId, $runId, 'llm:tokens', $rest); }
    }

    private function llmLine(string $datasetId, string $runId, string $op, float $credits): void
    {
        $this->costRepo?->record(new CostEntry(
            id:        bin2hex(random_bytes(8)),
            datasetId: $datasetId,
            runId:     $runId,
            provider:  'LLM',
            op:        $op,
            credits:   $credits,
            ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
        ));
    }

    /**
     * One planning step's AI, charged when the step was done (PlanningCharge): a cost line of no run, op llm:planning
     * ("Planning" on the Usage page), its id ai_<$actionId> (ai_planning_<step>: written again, it is the same line);
     * $absorbed: a step that failed on our side, hosted no one's bill (ABSORBED_OP).
     */
    public function recordPlanningStep(string $datasetId, string $actionId, float $usd, bool $absorbed = false): void
    {
        if ($this->costRepo === null || $usd <= 0.0) {
            return;
        }
        $this->costRepo->record(new CostEntry(
            id:        'ai_' . (string) preg_replace('/[^A-Za-z0-9_]/', '', $actionId),
            datasetId: $datasetId,
            runId:     '',
            provider:  'LLM',
            op:        $absorbed ? self::ABSORBED_OP . ':planning' : self::PLANNING_OP,
            credits:   $usd * 1000.0,   // $1 = 1000 ledger credits, as every AI line
            ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
        ));
    }

    /**
     * An old record's drafting AI (stats.planning, kept before planning was charged step by step), charged with the
     * search's next pass, as it was promised when it was planned (RunService::chargePlanning): a cost line of that pass,
     * op llm:planning.
     */
    public function recordPlanningSpend(string $datasetId, string $runId, float $usd): void
    {
        if ($this->costRepo === null || $usd <= 0.0) {
            return;
        }
        $this->costRepo->record(new CostEntry(
            id:        bin2hex(random_bytes(8)),
            datasetId: $datasetId,
            runId:     $runId,
            provider:  'LLM',
            op:        self::PLANNING_OP,
            credits:   $usd * 1000.0,   // $1 = 1000 ledger credits, as every AI line
            ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
        ));
    }

    /** The cost line of a search's drafting AI. */
    public const PLANNING_OP = 'llm:planning';

    /**
     * The cost lines of the AI a person's action used outside a pass (AiActions): op "llm:assist:<kind>", one line per
     * action, its id "ai_<action id>" (written again, it is the same line). LLM lines, so the monthly LLM budgets count them;
     * kept out of the AI per page read that estimates a pass (llmUsdPerPage).
     */
    public const ACTION_OP = 'llm:assist';

    /**
     * Hosted: the AI of an action whose answer could not be used (unreadable, cut at its output room, an error after the
     * model answered): ScourJet's own cost, never charged (AiActions). Op "llm:absorbed:<kind>", id "ai_<action id>": kept
     * for the record, out of every debit, budget, limit and Usage line.
     */
    public const ABSORBED_OP = 'llm:absorbed';

    /** True for the cost line of an action's AI no one is charged for (ABSORBED_OP). */
    public static function isAbsorbedOp(string $op): bool
    {
        return $op === self::ABSORBED_OP || str_starts_with($op, self::ABSORBED_OP . ':');
    }

    /** True for the cost line of an action's AI (ACTION_OP). */
    public static function isActionOp(string $op): bool
    {
        return $op === self::ACTION_OP || str_starts_with($op, self::ACTION_OP . ':');
    }

    /** The kind of action an action line is for (AiActions::KINDS), '' for any other line. */
    public static function actionKind(string $op): string
    {
        return self::isActionOp($op) ? (string) substr($op, strlen(self::ACTION_OP) + 1) : '';
    }

    /**
     * The AI of action $actionId of kind $kind: one LLM cost line, in ledger credits ($1 = 1000), the same line when written
     * again; $absorbed: no one is charged for it (ABSORBED_OP).
     */
    public function recordActionSpend(string $datasetId, string $actionId, string $kind, float $usd, string $runId = '', bool $absorbed = false): void
    {
        if ($this->costRepo === null || $usd <= 0.0) {
            return;
        }
        $this->costRepo->record(new CostEntry(
            id:        'ai_' . $actionId,
            datasetId: $datasetId,
            runId:     $runId,
            provider:  'LLM',
            op:        ($absorbed ? self::ABSORBED_OP : self::ACTION_OP) . ':' . $kind,
            credits:   $usd * 1000.0,
            ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
        ));
    }

    /**
     * The reading LLM's measured USD per page fetched (the dataset's runs), else LLM_USD_PER_READ. The AI of a person's
     * actions (ACTION_OP) reads no page: it is left out, so it never moves a pass's estimate.
     */
    public function llmUsdPerPage(string $datasetId): float
    {
        return $this->usdPerPage($datasetId, false);
    }

    /**
     * As llmUsdPerPage, the planning left out (PLANNING_OP): it drafted the search once and is charged once, with its first
     * run, so it never scales with the pages a run reads. The next run's estimate reads this (Estimates::nextRun); the
     * engine's own pass estimate keeps llmUsdPerPage.
     */
    public function readingUsdPerPage(string $datasetId): float
    {
        return $this->usdPerPage($datasetId, true);
    }

    private function usdPerPage(string $datasetId, bool $withoutPlanning): float
    {
        $pages = $this->journal->runHistory($datasetId)['pages'];
        if ($pages <= 0 || $this->costRepo === null) {
            return self::LLM_USD_PER_READ;
        }
        $credits = 0.0;
        foreach ($this->costRepo->ledger('dataset', $datasetId)->entries as $e) {
            // An action's AI and a content check read no page; an absorbed action is no one's bill.
            if ($e->provider !== 'LLM' || self::isActionOp($e->op) || self::isAbsorbedOp($e->op) || $e->op === self::POLICY_OP) { continue; }
            if ($withoutPlanning && $e->op === self::PLANNING_OP) { continue; }
            $credits += (float) $e->credits;
        }
        return $credits > 0 ? $credits / 1000.0 / $pages : self::LLM_USD_PER_READ;   // $1 = 1000 ledger credits
    }

    /**
     * The cost line of a content check on a search that has run (Policy\ContentPolicy, PolicySpend): op llm:policy, shown on
     * Usage as Assistant, counted in the monthly LLM budgets, never in the AI per page read (llmUsdPerPage).
     */
    public const POLICY_OP = 'llm:policy';

    /**
     * A content check's AI on $datasetId as an action of its own: $actionId is policy_<the check's id> (PolicySpend), the line's
     * id ai_<action id> as every action's, so Usage finds its debit (HostedActionBilling::debitId) and says when it is held.
     * Written again, it is the same line.
     */
    public function recordPolicySpend(string $datasetId, string $actionId, float $usd): void
    {
        if ($this->costRepo === null || $usd <= 0.0) {
            return;
        }
        $this->costRepo->record(new CostEntry(
            id:        'ai_' . (string) preg_replace('/[^A-Za-z0-9_]/', '', $actionId),
            datasetId: $datasetId,
            runId:     '',
            provider:  'LLM',
            op:        self::POLICY_OP,
            credits:   $usd * 1000.0,   // $1 = 1000 ledger credits, as every AI line
            ts:        gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
        ));
    }
}
