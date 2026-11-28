<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Money\AccountRate;

/**
 * One search's data API prices, as the planner's tool list (Plan\Arsenal), the plan card (Service\PlanSources), the estimate
 * (DataApiEstimate) and a pass's meter (DataApiTool) read them: each API's DataApiPrice as the edition prices it
 * (Edition\BillingLedger::dataApiPrice) at the search's account's rate. The rate is read once, and only when a price needs it:
 * a free API's call is priced without it (hosted, a flat number of credits), a paid one's at the customer's own plan price per
 * credit. A paid API whose account's rate cannot be read has no price here (of(): null), so it is not offered to the search:
 * never priced on a guessed rate. Self-hosted every price is the provider's own and no rate is ever read.
 */
final class DataApiPrices
{
    /** @var array<string, ?DataApiPrice> api id => its price here (null: not offered at this rate) */
    private array $prices = [];

    /** @param AccountRate $rate the search's account's rate (a pass's: read once for the pass) */
    public function __construct(private readonly AccountRate $rate) {}

    /** The prices of $ds's search, at its account's rate read when a price first needs it (null $ds: no rate, a paid API unpriced). */
    public static function forSearch(?Dataset $ds): self
    {
        return new self(AccountRate::of($ds));
    }

    /** What a call of $api costs this search; null when it cannot be priced here (a paid API and no account rate): not offered. */
    public function of(ApiDescription $api): ?DataApiPrice
    {
        $id = $api->id();
        if (!array_key_exists($id, $this->prices)) {
            $billing = \App\Lib\Edition\Extensions::billing();
            // Priced without the rate when it needs none (a free call, the provider's own cost); a paid one at the account's.
            $this->prices[$id] = $billing->dataApiPrice($api) ?? (($rate = $this->rate->get()) !== null ? $billing->dataApiPrice($api, $rate) : null);
        }
        return $this->prices[$id];
    }

    /** True when $api can be priced here (else it is not offered to this search). */
    public function offers(ApiDescription $api): bool
    {
        return $this->of($api) !== null;
    }
}
