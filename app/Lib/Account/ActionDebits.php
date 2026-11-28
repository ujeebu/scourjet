<?php
namespace App\Lib\Account;

use App\Lib\Harvester\Domain\Dataset;

/**
 * The debit of a person's action outside a pass (Service\AiActions, Service\PolicySpend): written before the action's cost
 * line, then sent, or taken back unsent when that line could not be written, so the bill never holds what no spend shows.
 * None of them throws: a billing failure never fails the person's action.
 */
interface ActionDebits
{
    /**
     * The action's debit written, not sent (held while the action debits are). Its id, or null when nothing is debited (no
     * edition that bills, no AI used, no account).
     */
    public function record(Dataset $ds, string $actionId, string $what, float $usd): ?string;

    /** The debit record() wrote, sent now (nothing while the action debits are held; one not confirmed is sent again later). */
    public function send(Dataset $ds, string $id): void;

    /**
     * The debit record() wrote, taken back before it is sent. True when no debit stands for it; false when it was sent or
     * is being sent (it stands and is billed).
     */
    public function withdraw(Dataset $ds, string $id): bool;
}
