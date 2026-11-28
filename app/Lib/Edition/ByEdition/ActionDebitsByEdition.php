<?php
namespace App\Lib\Edition\ByEdition;

use App\Lib\Account\ActionDebits;
use App\Lib\Edition\Extensions;
use App\Lib\Edition\SelfHosted\NoActionDebits;
use App\Lib\Harvester\Domain\Dataset;

/**
 * The debits of a person's actions (or, $planning, of a search's planning steps), as the edition makes them at each call:
 * the service is built once a process, and the edition is read when a debit is made, never when the service was built.
 */
final class ActionDebitsByEdition implements ActionDebits
{
    public function __construct(private readonly bool $planning = false) {}

    public function record(Dataset $ds, string $actionId, string $what, float $usd): ?string
    {
        return $this->debits()->record($ds, $actionId, $what, $usd);
    }

    public function send(Dataset $ds, string $id): void
    {
        $this->debits()->send($ds, $id);
    }

    public function withdraw(Dataset $ds, string $id): bool
    {
        return $this->debits()->withdraw($ds, $id);
    }

    private function debits(): ActionDebits
    {
        $b = Extensions::billing();
        return ($this->planning ? $b->planningDebits() : $b->actionDebits()) ?? new NoActionDebits();
    }
}
