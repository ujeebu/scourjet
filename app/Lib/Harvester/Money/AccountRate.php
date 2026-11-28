<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Harvester\Domain\Dataset;

/**
 * The credit rate of one search's account, read once and only when something needs it (Edition\BillingLedger::creditRates:
 * hosted, the account's price per credit and AI margin from its balance; self-hosted, none). A pass, an estimate or a plan
 * card holds one: what it says in credits (an AI cost, a paid data API's price) is at the customer's own plan price. Null
 * when there is none or it cannot be read, and then nothing is said or priced in credits on a guessed rate.
 */
final class AccountRate
{
    private ?CreditRate $rate = null;
    private bool $read = false;

    /** @param \Closure(): ?CreditRate $reader */
    private function __construct(private readonly \Closure $reader) {}

    /** $ds's account's rate, read when first asked (null $ds: none). */
    public static function of(?Dataset $ds): self
    {
        return new self(static fn(): ?CreditRate => $ds !== null ? \App\Lib\Edition\Extensions::billing()->creditRates()?->forDataset($ds) : null);
    }

    /** A rate already read ($rate: null for none). */
    public static function known(?CreditRate $rate): self
    {
        return new self(static fn(): ?CreditRate => $rate);
    }

    /** The rate (read the first time), or null when there is none or it could not be read. */
    public function get(): ?CreditRate
    {
        if (!$this->read) {
            $this->read = true;
            try {
                $this->rate = ($this->reader)();
            } catch (\Throwable) {
                $this->rate = null;
            }
        }
        return $this->rate;
    }
}
