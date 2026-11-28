<?php
namespace App\Lib\Edition\ByEdition;

use App\Lib\Edition\Extensions;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Money\PassBudgets;

/**
 * The budgets a pass is reserved on beside its search's own (an API key's), as the edition has them at each call. With
 * none, every answer is the one for a search no key made: nothing reserved, nothing refused, no budget left to say.
 */
final class PassBudgetsByEdition implements PassBudgets
{
    public function reserve(Dataset $ds, string $entryId, int $credits): ?string { return $this->budgets()?->reserve($ds, $entryId, $credits); }
    public function settle(Dataset $ds, string $entryId, int $guardCredits, string $outboxPassId): void { $this->budgets()?->settle($ds, $entryId, $guardCredits, $outboxPassId); }
    public function release(Dataset $ds, string $entryId): void { $this->budgets()?->release($ds, $entryId); }
    public function reaped(Dataset $ds, string $entryId, int $guardCredits): void { $this->budgets()?->reaped($ds, $entryId, $guardCredits); }
    public function reservedFor(Dataset $ds, string $entryId): ?int { return $this->budgets()?->reservedFor($ds, $entryId); }
    public function budgetLeft(Dataset $ds): ?int { return $this->budgets()?->budgetLeft($ds); }
    public function autoApprove(Dataset $ds, int $estCredits): ?int { return $this->budgets()?->autoApprove($ds, $estCredits); }
    public function refusal(Dataset $ds): ?string { return $this->budgets()?->refusal($ds); }

    private function budgets(): ?PassBudgets
    {
        return Extensions::billing()->passBudgets();
    }
}
