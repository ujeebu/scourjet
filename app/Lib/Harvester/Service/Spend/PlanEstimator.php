<?php
namespace App\Lib\Harvester\Service\Spend;

/**
 * The seam of the plan card's estimate: what the run a plan starts is expected to take, the rows it expects, a row's
 * cost and what finishing takes, as one calculation. Every place that says that estimate while the plan waits says this
 * one's words (the card, the plan-ready line, the strip's run line: Workbook), so one estimator replaces them all
 * together. PlanEstimate is the default (SpendRoot::planEstimator); the large-datasets plan gives its own, with its
 * scaled limits.
 */
interface PlanEstimator
{
    /**
     * The estimate of a plan waiting for its OK, null without one: the price as the card says it ("About 3,217 credits
     * (about $0.77)") and with its "about" inside a sentence ("about 3,217 credits (about $0.77)"), its seconds, the rows
     * line, the finishing line ('' without), and the figures behind a row's cost (null without one).
     *
     * @param array<string,mixed> $pending the search's pending decision
     * @param array<string,mixed> $supply the plan's expected rows ['min' => int, 'max' => int], and 'share' (float, 1 when absent):
     *        the share of the estimate's work the run reads before its time limit, which those rows are the rows of
     * @return array{price: string, about: string, seconds: float, rows: string, finish: string, perRow: array{credits: int, low: float, high: float, over: string}|null}|null
     */
    public function card(SpendSummary $s, array $pending, array $supply): ?array;
}
