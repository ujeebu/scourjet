<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Domain\CostEntry;

/** Where the spend reads a dataset's cost lines from, and the token that says they changed (SpendLedger). */
interface CostLines
{
    /** @return list<CostEntry> the dataset's lines */
    public function lines(string $datasetId): array;

    /**
     * A token that moves each time a line of the dataset is written, leaving out run $exceptRun's lines ('' leaves none
     * out); null when there is no ledger at all (no lines either).
     */
    public function writeMark(string $datasetId, string $exceptRun = ''): ?string;
}
