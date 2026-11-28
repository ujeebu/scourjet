<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Harvester\Domain\Dataset;

/** Where a search's rate of AI dollars to credits comes from (hosted: its account's balance). */
interface CreditRates
{
    /** The rate for $ds's account now; null when it cannot be read (no guarded pass starts without one). */
    public function forDataset(Dataset $ds): ?CreditRate;
}
