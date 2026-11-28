<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Domain\{Dataset, Run};

/** A search's spend as its page says it, for a place that shows it outside the page (DatasetSpend; a list, Details, Runs). */
interface SearchSpend
{
    /** @param list<Run> $runs the dataset's runs, newest first */
    public function of(Dataset $ds, array $runs): SpendSummary;
}
