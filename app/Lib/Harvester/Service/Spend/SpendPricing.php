<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\{AiCredits, Balance, Edition};

/**
 * The price a search's spend is shown at. Hosted: the account's balance, whose price per credit and AI margin turn AI
 * dollars into credits by Ujeebu's own rule (AiCredits::fromBalance) and credits into money; without one, the AI is not
 * priced (never left out of a total in silence). Self-hosted: no price, the AI is the person's own bill in dollars.
 */
final class SpendPricing
{
    public function __construct(public readonly bool $hosted, public readonly ?Balance $balance) {}

    /**
     * The composition root's factory, called once a render (Workbook::state, a page, a stream's frame) and handed to what
     * prices spend; nothing else calls it. The edition, and hosted the signed-in account's balance as a page shows it
     * (BalanceCache::getOrLastKnown: the cached one, else the one last read when Ujeebu can't be read now, else none).
     */
    public static function current(): self
    {
        if (!Edition::isHosted()) { return new self(false, null); }
        $account = \App\Lib\Edition\Extensions::accounts()->accountId();
        $balance = null;
        if ($account !== null) {
            try {
                $balance = \App\Lib\Edition\Extensions::billing()->lastKnownBalance($account);
            } catch (\Throwable $e) {
                // any fault (a bad env edit, missing credentials): the AI is not priced, the page still renders
                error_log('SpendPricing: the balance could not be read (' . $e::class . ')');
            }
        }
        return new self(true, $balance);
    }

    /** $usd of AI as credits: hosted by the balance's price and margin (null without a price); self-hosted 0. No AI is 0. */
    public function aiCredits(float $usd): ?int
    {
        if (!$this->hosted || $usd <= 0.0) { return 0; }
        if ($this->balance === null) { return null; }
        try {
            return AiCredits::fromBalance($this->balance, $usd);
        } catch (\InvalidArgumentException) {
            return null;   // a margin Ujeebu's rule can't use: not priced, never a wrong figure
        }
    }

    /** $credits as US dollars at the balance's price per credit; null self-hosted or without a price. */
    public function money(int $credits): ?float
    {
        if (!$this->hosted || $this->balance === null || $this->balance->pricePerCreditUsd <= 0.0) { return null; }
        return $credits * $this->balance->pricePerCreditUsd;
    }
}
