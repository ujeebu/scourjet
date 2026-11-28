<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\CostEntry;
use App\Lib\Harvester\Domain\CostLedger;

interface CostRepository
{
    public function record(CostEntry $e): void;

    /**
     * Build an aggregate ledger for a scope.
     *
     * @param string $scopeType  'dataset' or 'workspace'
     * @param string $scopeId    The dataset ID or workspace ID to aggregate over
     */
    public function ledger(string $scopeType, string $scopeId): CostLedger;

    /**
     * A token that changes each time a line of $datasetId is written, by any process ('' before the first), leaving out
     * the lines of run $exceptRun ('' leaves none out): a reader that keeps the lines (Spend\SpendLedger) reads them again
     * once it moves. It is written after the line, so lines read after the token are never older than it.
     */
    public function writeMark(string $datasetId, string $exceptRun = ''): string;
}
