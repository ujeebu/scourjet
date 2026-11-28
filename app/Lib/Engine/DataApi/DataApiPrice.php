<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * What a call of one data API costs a search, as the edition prices it for the search's account (Edition\BillingLedger::
 * dataApiPrice, at its rate):
 * - self-hosted (own()): what the provider itself charges, nothing more: a free API nothing (its description's own
 *   credits_per_call, 0 for every shipped one, as before), a paid one its `cost.paid` price in the provider's own unit, on
 *   the person's own key, shown and counted in dollars when its unit is USD, never charged by ScourJet;
 * - hosted (credits()): credits a call and credits a record, the operator's premium over the provider's cost included
 *   (hosted config: a free API's call as a web search on every plan, a paid one's dollars times the premium factor at the
 *   customer's own plan price per credit).
 * The planner's tool list (ApiDescription::promptLines), the plan card's line (PlanSources), the estimate of a run
 * (DataApiEstimate) and the pass's meter (DataApiTool) all read this one price, through the search's DataApiPrices.
 */
final readonly class DataApiPrice
{
    private function __construct(
        /** Credits a call (a page of records, a detail call). */
        public int $creditsPerCall,
        /** Credits a record a call gives (an API paid by the record), rounded up once a call. */
        public float $creditsPerRecord,
        /** The provider's own price, in its unit (self-hosted only: what the person's key is billed); 0 for none. */
        public float $providerPrice,
        /** What that price is for: call or record ('' for none). */
        public string $providerPer,
        /** The provider's unit (USD, EUR...; '' for none). */
        public string $providerUnit,
        /** True for the provider's own cost (self-hosted): nothing is charged by the edition. */
        public bool $own,
    ) {}

    /** Self-hosted: the provider's own cost (its description's paid block; free: nothing). */
    public static function own(ApiDescription $api): self
    {
        $p = $api->paid();
        return new self($api->creditsPerCall(), 0.0, $p['price'] ?? 0.0, $p['per'] ?? '', $p['unit'] ?? '', true);
    }

    /** Hosted: $perCall credits a call and $perRecord a record. */
    public static function credits(int $perCall, float $perRecord = 0.0): self
    {
        return new self(max(0, $perCall), max(0.0, $perRecord), 0.0, '', '', false);
    }

    /** The credits of one call that gave $records records. */
    public function creditsFor(int $records): int
    {
        return $this->creditsPerCall + (int) ceil(round(max(0, $records) * $this->creditsPerRecord, 6));
    }

    /** The credits of one detail call (one that completes records): a call's; self-hosted, the detail's own (its spec's credits_per_call). */
    public function detailCredits(int $specCredits): int
    {
        return $this->own ? max(0, $specCredits) : $this->creditsPerCall;
    }

    /** The provider's dollars of one call that gave $records records, when its own price is in USD (self-hosted); else 0. */
    public function usdFor(int $records): float
    {
        if (!$this->own || strtoupper($this->providerUnit) !== 'USD' || $this->providerPrice <= 0.0) { return 0.0; }
        return round($this->providerPer === 'record' ? max(0, $records) * $this->providerPrice : $this->providerPrice, 6);
    }

    /** True when a call costs nothing: no credit and no price of the provider's. */
    public function free(): bool
    {
        return $this->creditsPerCall === 0 && $this->creditsPerRecord <= 0.0 && $this->providerPrice <= 0.0;
    }

    /** The price as the planner's tool list says it ("Free (no credit)", "5 credits a call", "$0.002 a call (the provider's own price)"). */
    public function words(): string
    {
        if ($this->free()) { return 'Free (no credit)'; }
        if ($this->own && $this->providerPrice > 0.0) { return $this->providerWords() . " (the provider's own price)"; }
        return $this->creditWords();
    }

    /** The price as the plan card's line says it after "data API" (free, "5 credits a call", "$0.002 a call, its own price"). */
    public function short(): string
    {
        if ($this->free()) { return 'free'; }
        if ($this->own && $this->providerPrice > 0.0) { return $this->providerWords() . ', its own price'; }
        return $this->creditWords();
    }

    private function creditWords(): string
    {
        $call = $this->creditsPerCall > 0 ? number_format($this->creditsPerCall) . ($this->creditsPerCall === 1 ? ' credit' : ' credits') . ' a call' : '';
        $record = $this->creditsPerRecord > 0.0 ? self::number($this->creditsPerRecord) . ($call !== '' ? ' a record' : ' credits a record') : '';
        return $call !== '' && $record !== '' ? $call . ' and ' . $record : $call . $record;
    }

    private function providerWords(): string
    {
        $n = self::number($this->providerPrice);
        $amount = strtoupper($this->providerUnit) === 'USD' ? '$' . $n : $n . ' ' . $this->providerUnit;
        return $amount . ' a ' . ($this->providerPer === 'record' ? 'record' : 'call');
    }

    /** A price as it is written: up to six decimals, no trailing zero (0.15, 0.002, 3). */
    private static function number(float $x): string
    {
        return rtrim(rtrim(number_format($x, 6, '.', ','), '0'), '.');
    }
}
