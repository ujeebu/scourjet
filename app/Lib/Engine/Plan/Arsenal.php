<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\SearchRecipe;
use App\Lib\Harvester\Knowledge\ToolCatalog;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Provider\{ProviderCatalog, ProviderInstance};

/**
 * The tools this install can run for a v2 plan (source-selection 3: the model is offered only the tools its install
 * has configured), with what each returns and costs, read from the tool catalog and the site guides (data, never a
 * list in code): the search types the API takes, the sites with their own search, and the hosts never to plan.
 *
 * Bound to one search (forSearch), the tools are its providers': hosted, Ujeebu production's, as always; self-hosted, the
 * ones the person configured (ConfiguredProviders: the search's routing and the keys set). Ujeebu in the search chain gives
 * its search types; another search provider its own tools in the catalog (`endpoint` its type: Serper's web search); Ujeebu
 * in the page chain gives markdown page reads and the site guides' recipes and site searches, another page provider its own
 * page reads. A search type no configured provider serves is not listed, and the plan check leaves out an action on a tool
 * that is not there (whyNot()). With the parked tools_relevant_sites on, the sites with their own search are the ones that
 * fit the search's request when there are more than plan.sites_listed_max (relevantSites()). With the parked planner_crawl
 * on, a crawl of a site's section is offered where the providers can crawl (crawls(): Ujeebu's /crawl, CrawlSite). With the parked
 * data_apis on, the data APIs described as data that fit the search are listed (dataApis(): Engine\DataApi, docs/data-apis.md).
 */
final class Arsenal
{
    /** Search types a list is built from: the API's others answer one posting, an answer or images, never a list. */
    private const LIST_TYPES = ['search', 'news', 'maps', 'jobs', 'videos'];

    /** The parked switch of the site list cut to the request's. */
    public const RELEVANT_SITES = 'tools_relevant_sites';

    public function __construct(
        private readonly ?UjeebuKnowledge $knowledge,
        private readonly ToolCatalog $catalog,
        /** The providers the search's install configured (self-hosted); null: Ujeebu's tools, as the hosted edition's. */
        private readonly ?ConfiguredProviders $providers = null,
        /** The search the plan is for: its request, sources and columns (the parked tools_relevant_sites); null: none bound. */
        private readonly ?Dataset $search = null,
        /** providers.yml, a search's providers are read from (forSearch); null: none, every search gets Ujeebu's tools. */
        private readonly ?ProviderCatalog $providerCatalog = null,
        /** The data APIs described (the parked data_apis: Engine\DataApi\DataApis); null: the bundled ones the edition offers (forEdition). */
        private readonly ?\App\Lib\Engine\DataApi\DataApis $dataApis = null,
    ) {}

    /** @var ?list<\App\Lib\Engine\DataApi\ApiDescription> the data APIs offered to the bound search (dataApis(), read once) */
    private ?array $offeredApis = null;

    /** The bound search's data API prices, at its account's rate (prices(), read once). */
    private ?\App\Lib\Engine\DataApi\DataApiPrices $prices = null;

    public static function installed(?UjeebuKnowledge $knowledge = null): self
    {
        $k = $knowledge ?? UjeebuKnowledge::installed();
        try {
            $providers = ProviderCatalog::installed();
        } catch (\Throwable) {
            $providers = null;
        }
        return new self($k, ToolCatalog::installed($k), null, null, $providers);
    }

    /**
     * This arsenal for one search: hosted, Ujeebu's tools as always; self-hosted, the tools of the providers its routing and
     * the keys set configure (ConfiguredProviders; both chains Ujeebu's alone: as hosted). The search is kept for the site list.
     *
     * @param ?array<string, string> $env the keys set, by their variable (null: this process's environment, where the
     *        Settings' keys are put: Harvester\Service\RunServiceProvider)
     */
    public function forSearch(Dataset $d, ?array $env = null): self
    {
        $providers = null;
        if ($this->providerCatalog !== null && !\App\Lib\Account\Edition::isHosted()) {
            $p = ConfiguredProviders::of($this->providerCatalog, \App\Lib\Edition\Extensions::keys()->providerSelection($d->providers), $env ?? (getenv() ?: []));
            $providers = $p->ujeebuOnly() ? null : $p;
        }
        return new self($this->knowledge, $this->catalog, $providers, $d, $this->providerCatalog, $this->dataApis);
    }

    /**
     * The data APIs a plan may read for the bound search (the parked data_apis; Engine\DataApi\DataApis::relevant): those whose fit
     * words its kind of row or its request hold and whose coverage its place is in, at most data_api.listed_max; one the edition
     * cannot price for it (hosted, a paid API whose account's rate cannot be read: prices()) is not. None with the switch off or
     * no search bound. A data API needs no provider of the install's: it is asked directly, anonymous or with its own key.
     *
     * @return list<\App\Lib\Engine\DataApi\ApiDescription>
     */
    public function dataApis(): array
    {
        if ($this->search === null || !\App\Lib\Engine\DataApi\DataApis::on()) { return []; }
        return $this->offeredApis ??= $this->apis()->relevant($this->search, max(1, (int) Thresholds::get('data_api.listed_max')), $this->prices());
    }

    /**
     * What each data API call costs the bound search, as the edition prices it at its account's rate (DataApiPrices: the rate
     * read once, only for a paid API): the tool list says it, and one it cannot price is not offered.
     */
    public function prices(): \App\Lib\Engine\DataApi\DataApiPrices
    {
        return $this->prices ??= \App\Lib\Engine\DataApi\DataApiPrices::forSearch($this->search);
    }

    /**
     * The data APIs that fit the bound search but whose own terms its ask does not (the parked data_api_terms; DataApis::
     * leftOutForTerms): sold while they forbid it, kept unrefreshed or repeated less often than their age limit. The planner is
     * told to read their records' own pages instead. None with either switch off or no search bound.
     *
     * @return list<array{api: \App\Lib\Engine\DataApi\ApiDescription, why: string}>
     */
    public function dataApisLeftOut(): array
    {
        if ($this->search === null || !\App\Lib\Engine\DataApi\DataApis::on()) { return []; }
        return $this->apis()->leftOutForTerms($this->search);
    }

    /** The data APIs this arsenal reads: the ones given, else the bundled ones the edition offers (Settings > Data sources, the approved list). */
    private function apis(): \App\Lib\Engine\DataApi\DataApis
    {
        return $this->dataApis ?? \App\Lib\Engine\DataApi\DataApis::forEdition();
    }

    /**
     * Why a data API this install describes is not offered to any search here, in words after its name: the edition does not
     * offer it ("it is off in Settings > Data sources, or its key is not set"); null when it is offered, or no such API.
     */
    public function dataApiOff(string $id): ?string
    {
        if ($this->dataApis !== null) { return null; }
        $all = \App\Lib\Engine\DataApi\DataApis::installed();
        if ($all->get($id) === null) { return null; }
        $here = \App\Lib\Engine\DataApi\DataApis::forEdition();
        $api = $here->get($id);
        if ($api === null) { return $here->offWords(); }
        if (!$api->available()) { return 'it needs its key, which is not set'; }
        // A paid API is priced at the account's own rate; one that could not be read is not offered (never a guessed price).
        return $this->search !== null && !$this->prices()->offers($api) ? 'its price in credits could not be read just now' : null;
    }

    /** The data API a plan may read for the bound search, by its id (null: none offered by that id). */
    public function dataApi(string $id): ?\App\Lib\Engine\DataApi\ApiDescription
    {
        foreach ($this->dataApis() as $a) { if ($a->id() === strtolower(trim($id))) { return $a; } }
        return null;
    }

    /** @return list<string> the search types a plan may use */
    public function searchTypes(): array
    {
        $api = $this->knowledge?->serpParams()['search_types'] ?? ['search'];
        $ujeebu = array_values(array_intersect(self::LIST_TYPES, array_map('strtolower', (array) $api)));
        $ujeebu = $ujeebu !== [] ? $ujeebu : ['search'];
        if ($this->providers === null) { return $ujeebu; }
        $served = [];
        foreach ($this->providers->search as $i) {
            array_push($served, ...($i->type === 'ujeebu' ? $ujeebu : array_keys($this->ownTools($i, 'search'))));
        }
        return array_values(array_intersect(self::LIST_TYPES, $served));
    }

    /** True when a site's own search can run: the site guides' recipes read it, through Ujeebu. */
    public function hasSiteSearches(): bool
    {
        return $this->providers === null || $this->providers->ujeebuPages();
    }

    /** True when a page can be read (a listing): a page provider is configured. */
    public function readsPages(): bool
    {
        return $this->providers === null || $this->providers->pages !== [];
    }

    /**
     * True when a plan may crawl a site's section (the parked planner_crawl, CrawlSite): the pass's crawl tool runs on Ujeebu's
     * /crawl, so the crawl tool must be on (crawl_tool) and Ujeebu in the search's page chain (hosted: always).
     */
    public function crawls(): bool
    {
        return CrawlSite::on() && \App\Lib\Harvester\Parked::on('crawl_tool') && ($this->providers === null || $this->providers->crawls());
    }

    /**
     * The crawl tool's knobs a planned crawl is sized by (Campaign\CrawlTool's, the catalog's `crawl` block over the tool's
     * defaults), and the credits a crawled page costs (the catalog's crawl: its quote's credits a page).
     *
     * @return array<string, int|float>
     */
    public function crawlSettings(): array
    {
        $s = \App\Lib\Harvester\Campaign\CrawlTool::settingsOver($this->catalog->crawlSettings());
        $perPage = $this->catalog->tool(\App\Lib\Harvester\Campaign\CrawlTool::TOOL)['credits_per_page'] ?? null;
        return ['page_credits' => is_numeric($perPage) && $perPage > 0 ? (float) $perPage : (float) $s['credits_per_page']] + $s;
    }

    /**
     * Why a tool of the plan is not there, in plain words, for the plan card's note: hosted (or Ujeebu configured), "not
     * available" as always; self-hosted, what this install's providers lack.
     */
    public function whyNot(string $tool): string
    {
        $p = $this->providers;
        if ($tool === SourcePlan::CRAWL_SITE && !\App\Lib\Harvester\Parked::on('crawl_tool')) { return 'site crawls are off on this install'; }
        if ($p === null) { return 'not available'; }
        if (isset(SourcePlan::SEARCH_TOOLS[$tool]) || $tool === SourcePlan::SITE_WEB_SEARCH) {
            return $p->search === [] ? 'no search provider is configured on this install'
                : 'not served by the search provider this install has (' . ConfiguredProviders::names($p->search) . ')';
        }
        if ($tool === SourcePlan::SITE_SEARCH) {
            return "a site's own search is read with Ujeebu's site recipes; " . ($p->pages === [] ? 'this install has no page provider'
                : "this install's page provider is " . ConfiguredProviders::names($p->pages));
        }
        if ($tool === SourcePlan::CRAWL_SITE) {
            return "a site is crawled with Ujeebu's crawl jobs; " . ($p->pages === [] ? 'this install has no page provider'
                : "this install's page provider is " . ConfiguredProviders::names($p->pages));
        }
        return 'no page provider is configured on this install';
    }

    /** The site's own search the guides describe, when it takes search words and the install can run it (null: none). */
    public function siteSearch(string $host): ?SearchRecipe
    {
        if (!$this->hasSiteSearches()) { return null; }
        $sr = $this->knowledge?->searchRecipeFor($host);
        return $sr !== null && ToolCatalog::queryParam($sr) !== null && !\App\Lib\Harvester\SearchEngineHosts::contains($sr->domain) ? $sr : null;
    }

    /** True when the guides mark the host blocked or behind a login: never planned. */
    public function offLimits(string $hostOrUrl): bool
    {
        $seed = preg_match('#^https?://#i', $hostOrUrl) ? $hostOrUrl : 'https://' . $hostOrUrl . '/';
        return $this->knowledge?->seedIsOffLimits($seed) ?? false;
    }

    /** The tools, in plain lines for the deciding model. */
    public function promptText(): string
    {
        $tools = [];
        $credits = true;
        foreach ($this->searchTypes() as $type) {
            [$t, $cost, $inCredits] = $this->searchTool($type);
            $credits = $credits && $inCredits;
            $tools[] = sprintf('- %s_search: %s (%s, %s)', $type === 'search' ? 'web' : $type, (string) ($t['what'] ?? $type . ' results'),
                (string) ($t['returns'] ?? 'links') === 'rows' ? 'its results are rows' : 'its results are pages to read', $cost);
        }
        $lines = [$credits ? 'SEARCH TOOLS (credits a call):' : 'SEARCH TOOLS (cost a call):', ...$tools];
        if ($this->hasSiteSearches()) {
            $lines[] = '- site_search: a site\'s own search, read by its recipe with no AI (only the sites listed below)';
        }
        if (in_array('search', $this->searchTypes(), true)) {
            $lines[] = '- site_web_search: a web search limited to one site (site: and the words)';
        }
        if ($this->readsPages()) {
            $lines[] = '- read_listing: one page that lists many rows, read and paged (a page read costs about ' . $this->pageCost() . ')';
        }
        if ($this->crawls()) {
            $lines[] = $this->crawlLine();
        }
        $apis = $this->dataApis();
        if ($apis !== []) {
            // The data APIs that fit the search (data_apis): what one record is, its coverage, its cost, its fields and its filters.
            $lines[] = '';
            $lines[] = 'DATA APIS (data_api: records of one kind, structured, read with no page and no AI; only these):';
            // Each with its call's price as the edition says it at the search's account's rate (DataApiPrices: hosted credits, self-hosted the provider's own).
            foreach ($apis as $a) { array_push($lines, ...$a->promptLines($this->prices()->of($a))); }
        }
        $leftOut = $this->dataApisLeftOut();
        if ($leftOut !== []) {
            // An API whose terms this search's use of the data does not fit (data_api_terms): its records' own pages instead.
            $lines[] = '';
            $lines[] = 'NOT FOR THIS SEARCH (data APIs whose terms its use of the data does not fit: read the same records\' own pages with the tools above instead):';
            foreach ($leftOut as $o) {
                $lines[] = '- ' . $o['api']->name() . ': ' . $o['api']->recordKind() . ', on ' . $o['api']->pageHost() . ' (' . $o['why'] . ')';
            }
        }
        $sites = $this->hasSiteSearches() ? $this->siteLines() : [];
        if ($sites !== []) {
            $lines[] = '';
            $lines[] = 'SITES WITH THEIR OWN SEARCH (site_search):';
            array_push($lines, ...$sites);
        }
        $blocked = $this->blockedHosts();
        if ($blocked !== []) {
            $lines[] = '';
            $lines[] = 'NEVER PLAN (blocked or behind a login): ' . implode(', ', $blocked);
        }
        return implode("\n", $lines);
    }

    /**
     * The tool a search type runs on, from the first instance of the search chain that serves it (hosted: Ujeebu's), with
     * its cost in words and whether that cost is in credits.
     *
     * @return array{0: ?array<string, mixed>, 1: string, 2: bool}
     */
    private function searchTool(string $type): array
    {
        foreach ($this->providers?->search ?? [] as $i) {
            if ($i->type === 'ujeebu') { break; }
            $own = $this->ownTools($i, 'search');
            if (isset($own[$type])) { return [$own[$type], self::usd($i, $own[$type]), false]; }
        }
        $t = $this->catalog->tool('serp:' . $type);
        return [$t, self::credits($t) . ' credits', true];
    }

    /** The crawl's line in the tool list (crawls()): what it reads, its credits a page and its pages a pass, and when it pays. */
    public function crawlLine(): string
    {
        $s = $this->crawlSettings();
        return '- crawl_site: a crawl of one site\'s section from a start page, each page whose address fits its pattern read once (about '
            . (0 + $s['page_credits']) . ' credits a page, at most ' . (int) $s['max_pages'] . ' pages a pass); it pays only for a site that holds many rows'
            . ' of this kind on its own pages, with no search of its own and no listing that shows them all; never for a site with a search or a few pages';
    }

    /** A page read's cost in words: Ujeebu's markdown read in credits, else the page provider's own read. */
    private function pageCost(): string
    {
        $first = $this->providers?->pages[0] ?? null;
        if ($first === null || $this->providers->ujeebuPages()) {
            return self::credits($this->catalog->tool('markdown')) . ' credits, its reading AI included in the estimate';
        }
        if ($first->type === 'builtin') {
            return 'nothing through the built-in fetcher (plain HTTP from this machine: no JavaScript, robots.txt kept to), plus its reading AI';
        }
        $own = $this->ownTools($first, 'page');
        return self::usd($first, $own !== [] ? reset($own) : null) . ' through ' . $first->display() . ', plus its reading AI';
    }

    /**
     * A provider's own tools in the catalog (the curated tools whose endpoint is its type: serper:search), by what follows
     * the type in their id; $kind search keeps those that return links or rows, page those that return a page.
     *
     * @return array<string, array<string, mixed>>
     */
    private function ownTools(ProviderInstance $i, string $kind): array
    {
        $out = [];
        foreach ($this->catalog->tools() as $id => $t) {
            if ((string) ($t['endpoint'] ?? '') !== $i->type || !str_starts_with((string) $id, $i->type . ':')) { continue; }
            $returns = (string) ($t['returns'] ?? '');
            if ($kind === 'search' ? !in_array($returns, ['links', 'rows'], true) : $returns !== 'page') { continue; }
            $out[substr((string) $id, strlen($i->type) + 1)] = $t;
        }
        return $out;
    }

    /**
     * The sites with their own search, as lines: every one the guides describe (a site search that takes search words, never
     * a web search engine nor a host off limits); with the parked tools_relevant_sites on and a search bound, the ones that
     * fit its request when there are more than plan.sites_listed_max.
     *
     * @return list<string>
     */
    private function siteLines(): array
    {
        $sites = [];
        foreach ($this->knowledge?->searchRecipes() ?? [] as $sr) {
            // A web search engine is never a site search: searching the web is the search tools' (as v1's planner holds it).
            if (ToolCatalog::queryParam($sr) === null || $this->offLimits($sr->domain) || \App\Lib\Harvester\SearchEngineHosts::contains($sr->domain)) { continue; }
            $sites[] = $sr;
        }
        $max = max(1, (int) Thresholds::get('plan.sites_listed_max'));
        if ($this->search !== null && count($sites) > $max && \App\Lib\Harvester\Parked::on(self::RELEVANT_SITES)) {
            $sites = $this->relevantSites($sites, $this->search, $max);
        }
        return array_map(static fn(SearchRecipe $sr): string => '- ' . $sr->domain . ($sr->category !== '' ? ' (' . $sr->category . ')' : ''), $sites);
    }

    /**
     * The site searches that fit the search, at most $max: the sites its request names (their domain, or their name: "upwork"
     * for upwork.com) first; then those of the guides' categories its kind of row fits (ToolCatalog::matches, best first;
     * none fits: every category the cheap match gives a score, best first), a site of the search's one country before a
     * generic one, the guides' order kept. A site whose domain names another country than the search's is left out unless
     * the request names it; a site of no fitting category too (a country's classifieds for a search of its startups).
     *
     * @param list<SearchRecipe> $sites
     * @return list<SearchRecipe>
     */
    private function relevantSites(array $sites, Dataset $d, int $max): array
    {
        $words = mb_strtolower(implode(' ', [$d->objective, $d->request, ...array_map('strval', (array) ($d->sources['seed_urls'] ?? []))]));
        $places = \App\Lib\Harvester\Service\QueryOrder::places($d->sources['serp_location'] ?? $d->sources['location'] ?? null);
        $country = count($places) === 1 ? strtolower((string) array_key_first($places)) : null;
        $fit = [];
        foreach ($this->catalog->matches($d->sources, (array) $d->schema) as $m) {
            if (str_starts_with($m['source'], 'category:')) { $fit[substr($m['source'], 9)] = max($fit[substr($m['source'], 9)] ?? 0.0, (float) $m['score']); }
        }
        if ($fit === []) {
            $row = $this->catalog->rowWords($d->sources);
            $columns = $this->catalog->schemaFields((array) $d->schema);
            foreach ($this->catalog->categories() as $name => $kind) {
                $score = (float) $this->catalog->fit($kind, $row, $columns)['score'];
                if ($score > 0) { $fit[(string) $name] = $score; }
            }
        }
        $ranked = [];
        foreach ($sites as $i => $sr) {
            $named = self::named($words, $sr->domain);
            $tld = ToolCatalog::countryOf($sr->domain);
            if (!$named && (($tld !== null && $tld !== $country) || !isset($fit[$sr->category]))) { continue; }
            $ranked[] = [$named ? 0 : 1, -($fit[$sr->category] ?? 0.0), $tld !== null ? 0 : 1, $i, $sr];
        }
        usort($ranked, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);
        return array_slice(array_column($ranked, 4), 0, $max);
    }

    /** True when the request's words name the site: its domain, or its name as a word (upwork.com: "upwork"). */
    private static function named(string $words, string $domain): bool
    {
        if (str_contains($words, $domain)) { return true; }
        $parts = explode('.', preg_replace('/^www\./', '', $domain) ?? $domain);
        array_pop($parts);
        if (count($parts) > 1 && in_array(end($parts), ['co', 'com', 'org', 'net', 'gov', 'ac', 'edu'], true)) { array_pop($parts); }
        $name = (string) end($parts);
        return mb_strlen($name) >= 3 && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u', $words) === 1;
    }

    /** @return list<string> */
    private function blockedHosts(): array
    {
        $out = [];
        foreach ($this->knowledge?->siteStatuses() ?? [] as $host => $status) {
            if (in_array($status, ['blocked', 'login_wall'], true)) { $out[] = (string) $host; }
        }
        sort($out);
        return $out;
    }

    private static function credits(?array $tool): string
    {
        $c = $tool['credits'] ?? null;
        if (is_numeric($c)) { return (string) (0 + $c); }
        if (is_array($c) && is_numeric($c['per_call'] ?? null)) { return (string) (0 + $c['per_call']); }
        return 'a few';
    }

    /**
     * A call's price in dollars: the instance's own rate (providers.yml), a price a call, or a price a credit of the provider's
     * own times the credits the catalog says such a call takes; else the catalog's figure. @param ?array<string, mixed> $tool
     */
    private static function usd(ProviderInstance $i, ?array $tool): string
    {
        $credits = $tool['provider_credits_per_call'] ?? null;
        $per1000 = match (true) {
            $i->costBasis === 'usd_per_1000_calls' && $i->costRate > 0 => $i->costRate,
            $i->costBasis === 'usd_per_1000_credits' && $i->costRate > 0 && is_numeric($credits) => $i->costRate * (float) $credits,
            default => (float) ($tool['usd_per_1000_calls'] ?? 0.0),
        };
        if ($per1000 <= 0) { return 'a few cents'; }
        return '$' . rtrim(rtrim(sprintf('%.4f', $per1000 / 1000), '0'), '.');
    }
}
