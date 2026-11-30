<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{CostEntry, WorkspaceContext};
use App\Lib\Settings\SettingsStore;

/**
 * The monthly LLM budget gates: the workspace ceiling (settings llm.budget_monthly_usd) and a
 * search's own cap (budget.llm_budget_monthly_usd). 0 means no budget. Spend is month-to-date
 * LLM credits from the cost ledger (LLM credits are USD x 1000).
 *
 * Used by the web actions that start runs and by ReviewWorkflow before it spends LLM calls at a
 * pass boundary (interpreting keep/cut marks).
 */
final class LlmBudget
{
    /** @var \Closure():int the current unix time */
    private readonly \Closure $clock;

    /**
     * @param \Closure(string, ?string): float|null $outside the AI spent this month outside the cost ledger, in USD, for a workspace
     *        (and given a search, that search's): self-hosted, the content check's refused checks (policySpend())
     */
    /**
     * @param ?\Closure(string): list<string> $deleted the workspace's deleted searches (Usage\DeletedSearches::ids): their
     *        cost lines stay, so what they spent this month still counts against the workspace's budget
     */
    public function __construct(
        private readonly DatasetRecords $records,
        private readonly BudgetLedger $ledger,
        private readonly SettingsStore $settings,
        ?\Closure $clock = null,
        private readonly ?\Closure $outside = null,
        private readonly ?\Closure $deleted = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /**
     * Self-hosted, a refused content check's AI is the install's own bill but goes in no search's cost lines (the ops ledger:
     * never billed, decision 5): the budgets count it (review item 13). Hosted it is ScourJet's own: no one's budget.
     * @return \Closure(string, ?string): float
     */
    public static function policySpend(): \Closure
    {
        return static function (string $workspace, ?string $dataset): float {
            if (\App\Lib\Account\Edition::isHosted()) { return 0.0; }
            try {
                return (new \App\Lib\Harvester\Policy\DecisionLog(\App\Lib\Harvester\Policy\ContentPolicy::storageDir()))->spentThisMonth($workspace, $dataset);
            } catch (\Throwable) {
                return 0.0;
            }
        };
    }

    /** 'llm_budget' (workspace), 'llm_budget_project' (this search) or null when under both. */
    public function reason(string $datasetId): ?string
    {
        try { $ws = $this->records->get($datasetId)->workspaceId; } catch (\Throwable) { return null; }
        if ($this->workspaceReached($ws)) { return 'llm_budget'; }
        if ($this->datasetReached($datasetId)) { return 'llm_budget_project'; }
        return null;
    }

    public function workspaceReached(string $workspaceId): bool
    {
        $budget = (float) ($this->settings->get($workspaceId)['llm']['budget_monthly_usd'] ?? 0);
        if ($budget <= 0) { return false; }
        $credits = 0.0;
        foreach ($this->records->all(new WorkspaceContext($workspaceId)) as $ds) {
            $credits += $this->monthLlmCredits($ds->id);
        }
        foreach ($this->deleted !== null ? ($this->deleted)($workspaceId) : [] as $id) {
            $credits += $this->monthLlmCredits((string) $id);
        }
        $usd = $this->outside !== null ? ($this->outside)($workspaceId, null) : 0.0;
        return ($credits / 1000.0) + $usd >= $budget;
    }

    public function datasetReached(string $datasetId): bool
    {
        try { $ds = $this->records->get($datasetId); } catch (\Throwable) { return false; }
        $cap = (float) ($ds->budget['llm_budget_monthly_usd'] ?? 0);
        if ($cap <= 0) { return false; }
        $usd = $this->outside !== null ? ($this->outside)($ds->workspaceId, $datasetId) : 0.0;
        return ($this->monthLlmCredits($datasetId) / 1000.0) + $usd >= $cap;
    }

    private function monthLlmCredits(string $datasetId): float
    {
        try { $led = $this->ledger->cost('dataset', $datasetId); } catch (\Throwable) { return 0.0; }
        // Cost lines are stamped in UTC: the month is the UTC month, whatever the server's zone.
        $monthStart = gmdate('Y-m-01', ($this->clock)());
        $sum = 0.0;
        foreach ($led->entries as $entry) {
            $e = $entry instanceof CostEntry ? $entry->toArray() : (array) $entry;
            if (($e['provider'] ?? '') !== 'LLM' || BudgetLedger::isAbsorbedOp((string) ($e['op'] ?? ''))) { continue; }   // ScourJet's own cost: no one's budget
            if (substr((string) ($e['ts'] ?? ''), 0, 10) < $monthStart) { continue; }
            $sum += (float) ($e['credits'] ?? 0);
        }
        return $sum;
    }
}
