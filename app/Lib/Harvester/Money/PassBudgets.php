<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Harvester\Domain\Dataset;

/**
 * What the engine asks before and after a pass of a search that a budget other than the search's
 * own bounds (an API key's monthly budget: Api\Keys\KeyPassBudgets). Every method does nothing for
 * a search no such budget covers (one the UI made).
 */
interface PassBudgets
{
    /**
     * Reserves $credits (the pass's allowance) for pass $entryId before it starts, under the search lock:
     * null when reserved (or the search has no such budget), else why not: key_budget_exceeded, key_unusable.
     */
    public function reserve(Dataset $ds, string $entryId, int $credits): ?string;

    /** The pass ended: its guard's record is kept, booked once its debit is confirmed ($outboxPassId: the billing outbox's id of it). */
    public function settle(Dataset $ds, string $entryId, int $guardCredits, string $outboxPassId): void;

    /** The pass never started: its reservation is given back. */
    public function release(Dataset $ds, string $entryId): void;

    /** The pass was reaped (its worker died): it keeps its whole reservation until the account's usage or a day says more. */
    public function reaped(Dataset $ds, string $entryId, int $guardCredits): void;

    /** What pass $entryId holds reserved on the search's budget now (0: nothing reserved), or null when the search has none. */
    public function reservedFor(Dataset $ds, string $entryId): ?int;

    /** What the budget leaves this month, or null when the search has none. */
    public function budgetLeft(Dataset $ds): ?int;

    /** The allowance a decision of $estCredits may be approved with at once (the budget's "go ahead up to" covers it, inside what is left), or null: ask. */
    public function autoApprove(Dataset $ds, int $estCredits): ?int;

    /** Why no pass of the search may start whatever the amount (key_unusable: its key was revoked or expired), or null. */
    public function refusal(Dataset $ds): ?string;
}
