<?php
namespace App\Lib\Harvester\Money;

/**
 * An approval (or a decline) that was not taken, and why: decision_stale (not the decision the
 * search waits on now), below_minimum (under the decision's min_credits), search_not_waiting (the
 * search waits on no such decision, or has no rate to convert at), search_busy (a pass is active), unavailable (hosted:
 * the account's balance cannot be read now, so nothing can be approved until it can; nothing was changed).
 */
final class ApprovalRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Approval refused: ' . $reason);
    }
}
