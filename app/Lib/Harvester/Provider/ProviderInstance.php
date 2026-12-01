<?php
namespace App\Lib\Harvester\Provider;

final class ProviderInstance
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,        // an adapter's catalog type: ujeebu, serper, scraperapi, scrapingbee, zenrows, zyte, firecrawl, serpapi, brightdata, builtin
        public readonly string $keyEnv,
        public readonly ?string $baseUri,    // ujeebu only
        public readonly string $costBasis,   // 'usd_per_1000_credits' | 'usd_per_1000_calls'
        public readonly float $costRate,
        public readonly ?string $optInEnv = null, // when set, the instance is used only if this env var is '1'
        public readonly string $label = '',  // its name in words (providers.yml `label`), '' for none
        /** Where its proxies read a page from when no country is asked (providers.yml `default_exit_country`, ISO2), null: not said. */
        public readonly ?string $defaultExitCountry = null,
        /** The price of a thousand calls that render the page in a browser, when it differs (providers.yml `usd_per_1000_js_calls`). */
        public readonly ?float $jsCostRate = null,
        /** What the adapter is told besides its key and address (providers.yml or the connection's `options`): Bright Data's zones, zone and serp_zone. @var array<string, string> */
        public readonly array $options = [],
    ) {}

    /** What one of its calls costs in dollars, by its plan's rates. */
    public function price(): ProviderPrice
    {
        return new ProviderPrice($this->costBasis === 'usd_per_1000_credits' ? ProviderPrice::CREDITS : ProviderPrice::CALLS, $this->costRate, $this->jsCostRate);
    }

    /** Its name in words: its label, else its type's. */
    public function display(): string
    {
        return $this->label !== '' ? $this->label : ucfirst($this->type);
    }
}
