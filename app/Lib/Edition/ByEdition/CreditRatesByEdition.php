<?php
namespace App\Lib\Edition\ByEdition;

use App\Lib\Edition\Extensions;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Money\{CreditRate, CreditRates};

/** A search's rate of AI dollars to credits, as the edition has it at each call (none when AI is not charged in credits). */
final class CreditRatesByEdition implements CreditRates
{
    public function forDataset(Dataset $ds): ?CreditRate
    {
        return Extensions::billing()->creditRates()?->forDataset($ds);
    }
}
