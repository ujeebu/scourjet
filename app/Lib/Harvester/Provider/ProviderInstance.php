<?php
namespace App\Lib\Harvester\Provider;

final class ProviderInstance
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,        // ujeebu | serper | scraperapi
        public readonly string $keyEnv,
        public readonly ?string $baseUri,    // ujeebu only
        public readonly string $costBasis,   // 'usd_per_1000_credits' | 'usd_per_1000_calls'
        public readonly float $costRate,
        public readonly ?string $optInEnv = null, // when set, the instance is used only if this env var is '1'
        public readonly string $label = '',  // its name in words (providers.yml `label`), '' for none
        /** Where its proxies read a page from when no country is asked (providers.yml `default_exit_country`, ISO2), null: not said. */
        public readonly ?string $defaultExitCountry = null,
    ) {}

    /** Its name in words: its label, else its type's. */
    public function display(): string
    {
        return $this->label !== '' ? $this->label : ucfirst($this->type);
    }
}
