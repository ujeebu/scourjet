<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Harvester\Provider\{ProviderCatalog, ProviderInstance};

/**
 * The provider instances a self-hosted search's chains are built from, as Provider\ProviderResolver builds them: its provider
 * routing (else providers.yml's chain), an instance only when its key is set (a keyless one, the built-in fetcher, when it
 * is opted in), an opt-in one only when its variable says 1 and after the others. When this process holds no key of any instance (a planner whose keys are not in its environment),
 * the keys cannot tell: each chain is its first instance (ProviderCatalog::lead), so such an install plans as before.
 * Hosted never asks: its searches go through Ujeebu production only (Account\HostedEnvironment).
 */
final class ConfiguredProviders
{
    /**
     * @param list<ProviderInstance> $search the search chain's instances @param list<ProviderInstance> $pages the page chain's
     * @param ?list<ProviderInstance> $crawl the crawl role's (the routing's; null: none named, the page chain's Ujeebu crawls)
     */
    private function __construct(public readonly array $search, public readonly array $pages, public readonly ?array $crawl = null) {}

    /**
     * @param array<string, list<string>> $selection the search's provider routing (endpoint => instances, in order; [] for the install's)
     * @param array<string, string> $env the keys an instance needs, by their variable
     */
    public static function of(ProviderCatalog $catalog, array $selection, array $env): self
    {
        $known = false;
        foreach ($catalog->instances() as $i) {
            if (self::usable($i, $env)) { $known = true; break; }
        }
        $chain = static function (string $endpoint) use ($catalog, $selection, $env, $known): array {
            $available = $catalog->availableFor($endpoint);
            $regular = [];
            $optIn = [];
            foreach ((array) ($selection[$endpoint] ?? $available) as $name) {
                if (!in_array($name, $available, true)) { continue; }
                $i = $catalog->instance((string) $name);
                if ($i->optInEnv !== null && (string) ($env[$i->optInEnv] ?? '') !== '1') { continue; }
                if ($known && !self::usable($i, $env)) { continue; }
                if ($i->optInEnv !== null) { $optIn[] = $i; } else { $regular[] = $i; }
            }
            $all = [...$regular, ...$optIn];
            return $known ? $all : array_slice($all, 0, 1);
        };
        $named = array_key_exists('crawl', $selection) || $catalog->availableFor('crawl') !== [];
        return new self($chain('serp'), $chain('scrape'), $named ? $chain('crawl') : null);
    }

    /**
     * True when the instance can be built with $env: its key is set, or it needs none (no key_env: the built-in fetcher) and
     * is opted in (its opt_in_env is 1). An opt-in instance with a key still needs its variable (checked by the chain).
     * @param array<string, string> $env
     */
    private static function usable(ProviderInstance $i, array $env): bool
    {
        if ($i->keyEnv === '') { return $i->optInEnv !== null && (string) ($env[$i->optInEnv] ?? '') === '1'; }
        return (string) ($env[$i->keyEnv] ?? '') !== '';
    }

    /** True when a Ujeebu instance is in the search chain: Ujeebu's search types. */
    public function ujeebuSearch(): bool
    {
        return self::anyUjeebu($this->search);
    }

    /** True when a Ujeebu instance is in the page chain: pages read as markdown, and the site guides' recipes and site searches. */
    public function ujeebuPages(): bool
    {
        return self::anyUjeebu($this->pages);
    }

    /** True when a site's section can be crawled: Ujeebu in the crawl role (the routing's), else in the page chain. */
    public function crawls(): bool
    {
        return self::anyUjeebu($this->crawl ?? $this->pages);
    }

    /** True when both chains are Ujeebu's alone: the tools are Ujeebu's, as the hosted edition's. */
    public function ujeebuOnly(): bool
    {
        foreach ([...$this->search, ...$this->pages, ...($this->crawl ?? [])] as $i) {
            if ($i->type !== 'ujeebu') { return false; }
        }
        return $this->search !== [] && $this->pages !== [] && ($this->crawl === null || $this->crawl !== []);
    }

    /** The instances' names in words ("Serper", "Ujeebu, Serper"), '' for none. @param list<ProviderInstance> $chain */
    public static function names(array $chain): string
    {
        return implode(', ', array_values(array_unique(array_map(static fn(ProviderInstance $i): string => $i->display(), $chain))));
    }

    /** @param list<ProviderInstance> $chain */
    private static function anyUjeebu(array $chain): bool
    {
        foreach ($chain as $i) {
            if ($i->type === 'ujeebu') { return true; }
        }
        return false;
    }
}
