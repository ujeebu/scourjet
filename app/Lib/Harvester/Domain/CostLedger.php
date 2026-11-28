<?php
namespace App\Lib\Harvester\Domain;

final class CostLedger
{
    /**
     * @param float $balance  Remaining credits (total - used); 0 if total is 0
     * @param float $used     Credits consumed across all scoped entries
     * @param float $total    Budget cap (0 = unlimited)
     * @param float $monthly  Monthly cap (0 = unlimited)
     * @param array<string,float> $byProvider Credits consumed keyed by provider name
     * @param CostEntry[] $entries Raw entries in the scope
     */
    public function __construct(
        public readonly float $balance,
        public readonly float $used,
        public readonly float $total,
        public readonly float $monthly,
        public readonly array $byProvider,
        public readonly array $entries,
    ) {}
}
