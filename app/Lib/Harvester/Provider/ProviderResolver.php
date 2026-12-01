<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Read\PageSource;

/**
 * Turns the catalog + a job's ordered per-endpoint selection into concrete Fallback providers.
 * Instances whose key_env is unset in $env are skipped (logged via error_log). Opt-in instances
 * (catalog `opt_in_env`, e.g. the Ujeebu QA gateway, the built-in fetcher) are used only when that
 * env var is '1', and then always after the regular instances, so a dataset that still lists them
 * first cannot make them lead the chain. An instance with no key_env needs no key (the built-in
 * fetcher), and is used only opted in; the built-in fetcher never in the hosted edition.
 */
final class ProviderResolver
{
    /** @param array<string,string> $env */
    public function __construct(
        private readonly ProviderCatalog $catalog,
        private readonly HttpTransport $http,
        private readonly CostMeter $meter,
        private readonly array $env,
        private readonly ?UjeebuKnowledge $knowledge = null,
        /** Ujeebu's render router is on (ujeebu.router_mode): told to the Ujeebu providers it builds. */
        private readonly bool $routerMode = false,
    ) {}

    /** @param array<string,list<string>> $selection job providers block (endpoint => instance names) */
    public function resolve(array $selection): Providers
    {
        // Hosted: Ujeebu production only, whatever the dataset lists (Account\HostedEnvironment).
        $selection = \App\Lib\Edition\Extensions::keys()->providerSelection($selection);
        // Pages (recipes, markdown) come from the scrape chain's instances that offer them, when the chain's first one does: a
        // page role that leads with another provider (the built-in fetcher before Ujeebu) reads pages through it first.
        $pages = $this->chainFor('scrape', $selection, PageSource::class);
        $scrapeChain = $this->chainFor('scrape', $selection, ScrapeProvider::class);
        if ($scrapeChain !== [] && !$scrapeChain[0] instanceof PageSource) { $pages = []; }
        // No search provider (a self-hosted install that reads only the pages its requests name): searches find nothing,
        // quietly, rather than failing each time. Hosted, as before.
        $serp = $this->chainFor('serp', $selection, SerpProvider::class);
        if ($serp === [] && !\App\Lib\Account\Edition::isHosted()) { $serp = [new NoSearchProvider()]; }
        // The JavaScript pages role's own chain when the routing names one (self-hosted: Settings\Routing), else none: a js
        // read goes to the page chain, as before.
        $js = array_key_exists('js', $selection) || $this->catalog->availableFor('js') !== [] ? $this->chainFor('js', $selection, ScrapeProvider::class) : null;
        return new Providers(
            serp: new FallbackSerpProvider($serp),
            scrape: new FallbackScrapeProvider($scrapeChain, $js),
            pages: $pages !== [] ? new FallbackPageSource($pages) : null,
        );
    }

    /** @return list<object> instances implementing $interface, in selected/default order, key present */
    private function chainFor(string $endpoint, array $selection, string $interface): array
    {
        $available = $this->catalog->availableFor($endpoint);
        $wanted = $selection[$endpoint] ?? $available;
        $chain = [];
        $optIn = [];
        foreach ($wanted as $name) {
            // An instance this install's catalog does not have at all (a development setup's, such as ujeebu-qa from
            // providers.dev.yml, named by a template, the default chains or an older search) is left out, as one with no
            // key is; one the catalog has but not for this endpoint is a mistake.
            if (!in_array($name, $available, true) && !$this->catalog->has($name)) {
                error_log("provider '{$name}' skipped: not in this install's catalog (providers.yml)");
                continue;
            }
            if (!in_array($name, $available, true)) {
                throw new \InvalidArgumentException("Job selected '{$name}' for endpoint '{$endpoint}', not available in the catalog.");
            }
            $inst = $this->catalog->instance($name);
            // An instance with no key_env needs no key (the built-in fetcher): it joins only when opted in.
            $key = $inst->keyEnv !== '' ? (string) ($this->env[$inst->keyEnv] ?? '') : '';
            if ($inst->keyEnv !== '' && $key === '') {
                error_log("provider '{$name}' skipped: env {$inst->keyEnv} is unset");
                continue;
            }
            if ($inst->optInEnv !== null && (string) ($this->env[$inst->optInEnv] ?? '') !== '1') {
                continue;
            }
            if ($inst->keyEnv === '' && $inst->optInEnv === null) {
                continue;   // keyless and never opted in: not a provider a chain may use
            }
            // The built-in fetcher is the self-hosted edition's: never a hosted pass's, whatever its environment says.
            if ($inst->type === 'builtin' && \App\Lib\Account\Edition::isHosted()) {
                continue;
            }
            $provider = $this->build($inst, $key);
            if ($provider instanceof $interface) {
                if ($inst->optInEnv !== null) {
                    $optIn[] = $provider;
                } else {
                    $chain[] = $provider;
                }
            }
        }
        return array_merge($chain, $optIn);
    }

    private function build(ProviderInstance $inst, string $key): object
    {
        return match ($inst->type) {
            'ujeebu' => new UjeebuProvider($this->http, $this->meter, $inst->name, (string) $inst->baseUri, 'ApiKey', $key, $inst->costRate, $this->knowledge, $this->routerMode),
            'serper' => new SerperProvider($this->http, $this->meter, $inst->name, $key, $inst->costRate, $inst->baseUri),
            'serpapi' => new SerpApiProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri),
            'scraperapi' => new ScraperApiProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri),
            'scrapingbee' => new ScrapingBeeProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri),
            'zenrows' => new ZenRowsProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri),
            'zyte' => new ZyteProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri),
            'firecrawl' => new FirecrawlProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri),
            'brightdata' => new BrightDataProvider($this->http, $this->meter, $inst->name, $key, $inst->price(), $inst->baseUri, $inst->options['zone'] ?? null, $inst->options['serp_zone'] ?? null),
            // Its own transport (plain HTTP to the sites, pinned and paced per site), never the pass's provider transport.
            'builtin' => BuiltinFetchProvider::forPass($this->env, $this->meter, $inst->name),
            default => throw new \InvalidArgumentException("Unknown provider type: {$inst->type}"),
        };
    }
}
