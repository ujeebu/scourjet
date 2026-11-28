<?php
namespace App\Lib\Account;

use App\Lib\Harvester\Service\AiActionRefused;

/**
 * What an account can fund of a person's action now (HostedActionBilling::funds). $balance is the
 * balance the decision stands on (read now, or the last one read: null when none ever was), less
 * $pendingCredits, the charges not taken from it yet. With $cover off (the action debits are not
 * sent: ujeebu.features.action_debits) a call is never refused for its cost: the account was refused
 * already if it can start nothing. With $cover on, each call at its worst must fit what is left; a
 * paid plan with overage covers any amount, as it does a pass. $stale: the balance is the last one
 * read because Ujeebu does not answer now, so a call it does not cover is "try again in a moment",
 * never "you need more credits".
 */
final class ActionFunds
{
    public function __construct(
        public readonly string $account,
        public readonly ?Balance $balance,
        public readonly int $pendingCredits,
        public readonly bool $cover,
        public readonly bool $stale = false,
        /** Read for an action under a search's lock (the marks at a pass's start): Ujeebu is never asked from here. */
        public readonly bool $underLock = false,
    ) {}

    /**
     * $usd of AI as this account's credits: Ujeebu's formula at the balance's price and margin, else Ujeebu's quote, asked
     * within the billing wait of a person's request (HostedActionBilling::SECONDS), never without a deadline. Null under a
     * search's lock with no price in the balance: no quote is asked there.
     * @throws \Throwable when the quote cannot be had in time
     */
    public function credits(float $usd): ?int
    {
        if ($usd <= 0.0) { return 0; }
        $c = $this->balance !== null ? AiCredits::fromBalance($this->balance, $usd) : null;
        if ($c !== null) { return $c; }
        if ($this->underLock) { return null; }
        return \App\Lib\Edition\Extensions::billing()->actionQuote($this->account, $usd);
    }

    /** The credits left for the action: the balance less what is pending, never below 0 (0 with no balance known). */
    public function left(): int
    {
        return max(0, ($this->balance?->credits ?? 0) - $this->pendingCredits);
    }

    /** True when a call bringing the action's AI to $usd may be made. */
    public function covers(float $usd): bool
    {
        if (!$this->cover || $this->balance === null || $this->balance->overageAllowed) { return true; }
        $c = $this->credits($usd);
        return $c === null || $c <= $this->left();   // no price under a lock: its pass was just checked against the balance
    }

    /** Why a call bringing the action's AI to $usd is refused (covers() false): what it needs and what is left, or try again. */
    public function refusal(float $usd): AiActionRefused
    {
        return $this->stale ? new AiActionRefused('unavailable') : new AiActionRefused('out_of_credits', $this->credits($usd), $this->left());
    }
}
