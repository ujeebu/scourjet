<?php
namespace App\Lib\Harvester\Provider;

/**
 * What a page or search provider's call costs in US dollars, at the plan rates providers.yml gives for its type (each an
 * estimate from the provider's public prices until the person sets their own plan's):
 *  - CREDITS: the provider bills in credits of its own and says how many a call took (ScrapingBee's Spb-Cost, ZenRows'
 *    X-Request-Credits, Firecrawl's creditsUsed, ScraperAPI's sa-credit-cost): those credits at the price of a thousand;
 *  - CALLS: a price a call (Serper, SerpApi, Zyte API, Bright Data), the call that renders the page in a browser at its own
 *    price when the provider prices it apart (Zyte's browserHtml).
 * A provider's credits are never counted as Ujeebu credits (the pass's credit cap): only their dollars reach the meter.
 */
final class ProviderPrice
{
    public const CREDITS = 'credits';
    public const CALLS = 'calls';

    public function __construct(
        public readonly string $basis,
        /** US dollars for a thousand credits (CREDITS) or calls (CALLS). */
        public readonly float $per1000,
        /** US dollars for a thousand calls that render the page in a browser (CALLS only; null: the same as the others). */
        public readonly ?float $jsPer1000 = null,
    ) {}

    /** A price a call, at $per1000 dollars a thousand. */
    public static function calls(float $per1000, ?float $jsPer1000 = null): self
    {
        return new self(self::CALLS, max(0.0, $per1000), $jsPer1000 !== null ? max(0.0, $jsPer1000) : null);
    }

    /** A price a credit of the provider's own, at $per1000 dollars a thousand. */
    public static function credits(float $per1000): self
    {
        return new self(self::CREDITS, max(0.0, $per1000));
    }

    /**
     * The dollars of one answer: $units the credits it took (CREDITS), or 1 for a billed call and 0 for one the provider does
     * not bill (CALLS); $js whether it rendered the page in a browser.
     */
    public function usd(int $units, bool $js = false): float
    {
        $units = max(0, $units);
        if ($this->basis === self::CREDITS) { return $units * $this->per1000 / 1000; }
        return $units * (($js && $this->jsPer1000 !== null) ? $this->jsPer1000 : $this->per1000) / 1000;
    }
}
