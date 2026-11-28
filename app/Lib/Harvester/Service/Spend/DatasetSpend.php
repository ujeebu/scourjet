<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Domain\{Dataset, Run};
use App\Lib\Harvester\Service\{RunService, Workbook};

/**
 * A search's spend as its page says it, for a place that shows it outside the page (a list of searches, Details, Runs):
 * the one spend truth (SpendSummary) over the ledger and the price the composition root gives (SpendRoot), with the
 * pass going on now followed from its own events (Workbook::livePass), as the command center follows it.
 */
final class DatasetSpend implements SearchSpend
{
    public function __construct(private readonly RunService $svc, private readonly SpendLedger $ledger, private readonly SpendPricing $pricing) {}

    /** @param list<Run> $runs the dataset's runs, newest first */
    public function of(Dataset $ds, array $runs): SpendSummary
    {
        $live = Workbook::livePass($ds, $runs);
        $events = $live !== null ? array_map(static fn($e): array => $e->toArray(), $this->svc->runEvents($live->id, 0)) : [];
        return SpendSummary::forDataset($this->ledger, $ds, $runs, $this->pricing, $events, $live?->id);
    }
}
