<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Service\RunService;

/**
 * The composition root of the spend: the one place that builds what prices it, what reads it and what estimates a plan,
 * for a render or a stream (Workbook takes them, these by default). Nothing else calls SpendPricing::current or builds
 * a SpendLedger.
 */
final class SpendRoot
{
    /** @return \Closure(): SpendPricing asked once a render: the edition and the signed-in account's balance */
    public static function pricing(): \Closure
    {
        return SpendPricing::current(...);
    }

    /** The plan card's estimate (the card, the plan-ready line and the strip's run line say its words): the one to swap. */
    public static function planEstimator(): PlanEstimator
    {
        return new PlanEstimate();
    }

    /** The service's cost lines, and hosted the outbox's held debits; kept as long as the ledger is (a request, a stream). */
    public static function ledger(RunService $svc): SpendLedger
    {
        return new SpendLedger(new ServiceCostLines($svc), (\App\Lib\Edition\Extensions::billing()->heldDebits() ?? new \App\Lib\Edition\SelfHosted\NoHeldDebits()));
    }

    /**
     * $datasetId's AI as its header counts it, in dollars (HeaderAi: each debit of a pass, each content check of a session), for
     * the credit limits' count of what the header says (LimitCredits). Read once, when first asked.
     */
    public static function headerAi(RunService $svc, string $datasetId): HeaderAi
    {
        return new HeaderAi($svc, $datasetId);
    }

    /**
     * Each search's spend as its page says it, for a request that shows many (a list of searches, Usage) or a run's (Details,
     * Runs); over the ledger and price the request already made, when it made them (Usage reads them itself too).
     */
    public static function datasets(RunService $svc, ?SpendLedger $ledger = null, ?SpendPricing $pricing = null): DatasetSpend
    {
        return new DatasetSpend($svc, $ledger ?? self::ledger($svc), $pricing ?? (self::pricing())());
    }
}
