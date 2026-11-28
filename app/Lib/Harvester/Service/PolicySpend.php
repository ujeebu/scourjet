<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Account\ActionDebits;
use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Policy\Verdict;

/**
 * Who pays for an allowed content check (decision 5 of the side-panel and guardrails spec; 5.1). Its
 * dollars are the API's usage priced by the one price table (the verdict's usd, ContentPolicy), never
 * an estimate. A refused check is never billed: ContentPolicy writes it to the ops ledger instead, and
 * a cached verdict cost nothing.
 *
 * - Before the search's first pass (no pass yet): a planning step of its own, charged at once (PlanningCharge, its step
 *   policy_<the check's id>: a Planning line, hosted its own debit), as the search's planning is, run or not. The check
 *   made as the search is created waits for its first planning step instead (PlanWorkflow::createFromPrompt).
 * - After it: an AI action of its own (as a steering note is: AiActions), its id policy_<the check's id>:
 *   a cost line of the search, op llm:policy (BudgetLedger::POLICY_OP, id ai_policy_<...>), said on
 *   Usage as "Assistant: content check", counted in the monthly LLM budgets, kept out of the AI per page
 *   that estimates a pass and out of the "ask before more AI" total; hosted, debited once under
 *   sj_ai_<search>_policy_<...> through its ActionDebits (written before its line, taken back unsent when its line
 *   could not be written), held while the action debits are (ujeebu.features.action_debits off), sent and retried with
 *   them after.
 */
final class PolicySpend
{
    /** Where a check before the first pass is charged, as a planning step (null: PlanningCharge over these records and ledger). */
    private readonly PlanningCharge $planning;

    public function __construct(private readonly DatasetRecords $records, private readonly BudgetLedger $ledger, private readonly ActionDebits $debits,
        ?PlanningCharge $planning = null)
    {
        $this->planning = $planning ?? new PlanningCharge($records, $ledger);
    }

    /** Where $v's dollars go for $datasetId (above). */
    public function charge(string $datasetId, Verdict $v): void
    {
        if (!($v->usd > 0.0) || $v->refused()) { return; }
        try {
            $ds = $this->records->get($datasetId);
            if (self::beforeFirstPass($ds)) {
                $this->planning->charge($datasetId, self::actionId($v->requestId), $v->usd);
            } else {
                $this->chargeAsAction($ds, $v);
            }
        } catch (\Throwable $e) {
            // Never fails the person's change: the check was made and allowed. Said with its dollars for staff.
            error_log('SJ policy: the cost of content check ' . $v->requestId . ' (' . $v->usd . ' USD) on ' . $datasetId . ' was not recorded: ' . $e::class);
        }
    }

    /**
     * After the first pass: its debit first (labelled as its Usage line is: "Assistant: content check: <the search>", review
     * item 15), then its line, then the debit sent, so a reader finds a held debit beside the line, never the line alone (a
     * step back). A line that could not be written takes its debit back unsent: the bill never holds what no spend shows.
     */
    private function chargeAsAction(Dataset $ds, Verdict $v): void
    {
        $actionId = self::actionId($v->requestId);
        $debit = $this->debits->record($ds, $actionId, CostSteps::ASSISTANT . ': ' . CostSteps::POLICY_LINE, $v->usd);
        try {
            $this->ledger->recordPolicySpend($ds->id, $actionId, $v->usd);
        } catch (\Throwable $e) {
            if ($debit !== null) { $this->debits->withdraw($ds, $debit); }
            error_log('SJ policy: the cost line of content check ' . $v->requestId . ' (' . $v->usd . ' USD) on ' . $ds->id . ' was not written, so it is not billed: ' . $e::class);
            return;
        }
        if ($debit !== null) { $this->debits->send($ds, $debit); }
    }

    /** The action id of check $requestId (pol_<hex>): policy_<hex>, its debit sj_ai_<search>_policy_<hex>. */
    public static function actionId(string $requestId): string
    {
        return 'policy_' . (string) preg_replace('/[^A-Za-z0-9_]/', '', (string) preg_replace('/^pol_/', '', $requestId));
    }

    /**
     * True while the search has run no pass: none noted (stats.first_pass, RunService::chargePlanning), no old record's
     * planning charged with one, and its search session has run none.
     */
    public static function beforeFirstPass(Dataset $ds): bool
    {
        if (isset($ds->stats['first_pass'])) { return false; }
        $p = $ds->stats['planning'] ?? null;
        if (is_array($p) && isset($p['pass'])) { return false; }
        return (int) ($ds->search['passes'] ?? 0) === 0;
    }
}
