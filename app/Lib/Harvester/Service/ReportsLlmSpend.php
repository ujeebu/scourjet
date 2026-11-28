<?php
namespace App\Lib\Harvester\Service;

/**
 * A RunExecutor that can tell what the run spent on LLM calls so far, so the spend is recorded
 * even when the run fails before it returns its result.
 */
interface ReportsLlmSpend
{
    /** LLM spend so far, in ledger credits ($1 = 1000). */
    public function llmCreditsSoFar(): float;
}
