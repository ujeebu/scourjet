<?php
namespace App\Lib\Harvester\Service\Spend;

/** Hosted: the debits of a person's actions held until Ujeebu confirms their ids (SpendLedger::notCharged). */
interface HeldDebits
{
    /** @return array<string, true> the held debits' ids (HostedActionBilling::debitId); none while they are sent */
    public function held(): array;
}
