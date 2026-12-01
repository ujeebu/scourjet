<?php

declare(strict_types=1);

namespace App\Test\Engine\Plan;

use App\Lib\Engine\Plan\{Arsenal, PlanCheck, SourcePlan};
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The planner's tool list is the tools this search can run: hosted, Ujeebu's, its text as it always was; self-hosted, the
 * providers the person configured (a search type no configured provider serves is not listed, and the plan check leaves
 * out an action on a tool that is not there, saying why). With the parked tools_relevant_sites on, the sites with their own
 * search are the ones that fit the request, at most plan.sites_listed_max.
 */
final class ArsenalTest extends TestCase
{
    use CommittedSwitches;

    private string|false $edition = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        // tools_relevant_sites (on as committed) lists only the sites that fit the request: off here, so the arsenal with
        // and without a search lists the same; its tests below turn it on.
        $this->parked([], ['tools_relevant_sites']);
        $this->edition = getenv('SCOURJET_EDITION');
        putenv('SCOURJET_EDITION=self-hosted');
    }

    protected function tearDown(): void
    {
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
        $this->restoreSwitches();
    }

    /** The arsenal of the bundled site guides and API description, with providers.yml. */
    private static function arsenal(): Arsenal
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        return new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'));
    }

    /** @param array<string, mixed> $sources @param list<array<string, mixed>> $schema @param array<string, list<string>> $providers */
    private static function search(string $request = 'Bakeries in Lille with name, phone and website', array $sources = [], array $schema = [], array $providers = []): Dataset
    {
        return Dataset::fromArray([
            'id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => $request, 'providers' => $providers, 'dedupKey' => [],
            'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => $schema !== [] ? $schema : [['name' => 'name', 'type' => 'text', 'required' => true], ['name' => 'phone', 'type' => 'phone']],
            'sources' => $sources + ['entity_type' => 'bakery', 'serp_lang' => 'fr', 'serp_location' => 'Lille', 'engine' => 'v2'],
            'budget' => ['max_credits' => 1000, 'max_rows' => 100],
        ]);
    }

    private const SERPER_AND_SCRAPERAPI = ['SERPER_API_KEY' => 's', 'SCRAPERAPI_KEY' => 'p'];

    public function test_hosted_the_tools_are_ujeebus_and_the_text_is_as_it_was(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        \App\Test\Support\FullKnowledge::need();
        putenv('SCOURJET_EDITION=hosted');
        $a = self::arsenal();

        $text = $a->forSearch(self::search(), self::SERPER_AND_SCRAPERAPI)->promptText();

        $this->assertSame($a->promptText(), $text, 'whatever keys the server holds, hosted plans with Ujeebu');
        $this->assertStringStartsWith("SEARCH TOOLS (credits a call):\n- web_search: Google web results", $text);
        $this->assertStringContainsString("\n- maps_search: Google Maps places as rows", $text);
        $this->assertStringContainsString("\n- read_listing: one page that lists many rows, read and paged (a page read costs about 10 credits, its reading AI included in the estimate)\n", $text);
        $this->assertStringContainsString("\nSITES WITH THEIR OWN SEARCH (site_search):\n- linkedin.com (social)\n", $text);
        $this->assertSame(['search', 'news', 'maps', 'jobs', 'videos'], $a->forSearch(self::search())->searchTypes());
    }

    public function test_self_hosted_with_ujeebu_configured_or_no_key_known_plans_as_before(): void
    {
        $a = self::arsenal();
        $this->assertSame($a->promptText(), $a->forSearch(self::search(), ['UJEEBU_PROD_KEY' => 'k'])->promptText());
        $this->assertSame($a->promptText(), $a->forSearch(self::search(), ['UJEEBU_PROD_KEY' => 'k', 'SERPER_API_KEY' => 's'])->promptText(), 'Serper after Ujeebu: a fallback');
        $this->assertSame($a->promptText(), $a->forSearch(self::search(), [])->promptText(), 'no key in this process: the chains\' first, Ujeebu');
    }

    public function test_self_hosted_with_serper_and_scraperapi_the_planner_is_told_their_tools_only(): void
    {
        $a = self::arsenal()->forSearch(self::search(), self::SERPER_AND_SCRAPERAPI);

        $text = $a->promptText();

        $this->assertStringStartsWith(implode("\n", [
            'SEARCH TOOLS (cost a call):',
            "- web_search: Google web results through Serper, with the user's own key (its results are pages to read, \$0.001)",
            '- news_search: Google News results through Serper: title, link, snippet, date (its results are pages to read, $0.001)',
            '- maps_search: Google Maps places through Serper as rows: name, address, phone, website, category, rating, reviews, coordinates (no opening hours) (its results are rows, $0.001)',
            '- site_web_search: a web search limited to one site (site: and the words)',
            '- read_listing: one page that lists many rows, read and paged (a page read costs about $0.0049 through ScraperAPI, plus its reading AI)',
        ]), $text);
        // Serper's own search types (the capability matrix: web, maps, news), and no other.
        foreach (['jobs_search', 'videos_search', 'site_search:', 'SITES WITH THEIR OWN SEARCH', 'credits'] as $absent) {
            $this->assertStringNotContainsString($absent, $text, $absent);
        }
        $this->assertSame(['search', 'news', 'maps'], $a->searchTypes());
        $this->assertNull($a->siteSearch('amazon.com'), 'a site search reads with a Ujeebu recipe');
    }

    public function test_self_hosted_with_serpapi_and_scrapingbee_the_planner_is_told_their_tools_and_prices(): void
    {
        // As Settings connect them (Settings\Routing): each connection an instance of the catalog, priced as providers.yml prices its type.
        $arsenal = static function (array $connections, array $roles): \App\Lib\Engine\Plan\Arsenal {
            $r = \App\Lib\Settings\Routing::fromSettings(['connections' => $connections, 'roles' => $roles], []);
            $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
            return (new \App\Lib\Engine\Plan\Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, $r->catalog()))
                ->forSearch(self::search(providers: $r->selection()), $r->env());
        };
        $a = $arsenal(['sapi' => ['adapter' => 'serpapi', 'key' => 'sa-1234567'], 'bee' => ['adapter' => 'scrapingbee', 'key' => 'sb-1234567']],
            ['serp' => ['sapi', 'bee'], 'page' => ['bee'], 'js_page' => ['bee'], 'crawl' => []]);

        $text = $a->promptText();

        $this->assertSame(['search', 'news', 'maps', 'jobs', 'videos'], $a->searchTypes(), 'SerpApi\'s search types');
        $this->assertStringStartsWith("SEARCH TOOLS (cost a call):\n- web_search: Google web results through SerpApi, with the user's own key (its results are pages to read, \$0.025)", $text);
        $this->assertStringContainsString("\n- jobs_search: Google Jobs postings through SerpApi as rows", $text);
        $this->assertStringContainsString('(a page read costs about $0.0013 through ScrapingBee, plus its reading AI)', $text, 'a rendered read at the plan\'s price a credit');
        $this->assertStringNotContainsString('site_search:', $text);

        $bee = $arsenal(['bee' => ['adapter' => 'scrapingbee', 'key' => 'sb-1234567'], 'fc' => ['adapter' => 'firecrawl', 'key' => 'fc-1234567']],
            ['serp' => ['bee'], 'page' => ['fc'], 'js_page' => ['fc'], 'crawl' => []]);
        $this->assertSame(['search', 'news'], $bee->searchTypes(), 'ScrapingBee\'s Google Search API: web and news');
        $this->assertStringContainsString('(a page read costs about $0.0038 through Firecrawl, plus its reading AI)', $bee->promptText());

        $brd = $arsenal(['brd' => ['adapter' => 'brightdata', 'key' => 'brd-1234567']], ['serp' => ['brd'], 'page' => ['brd'], 'js_page' => ['brd'], 'crawl' => []]);
        $this->assertSame(['search', 'news', 'maps', 'videos'], $brd->searchTypes(), 'Bright Data\'s SERP API: no jobs search');
        $this->assertStringContainsString("\n- maps_search: Google Maps places through Bright Data's SERP API as rows", $brd->promptText());
        $this->assertStringContainsString('(a page read costs about $0.0015 through Bright Data, plus its reading AI)', $brd->promptText());
    }

    public function test_serper_searches_and_ujeebu_pages_have_the_site_searches(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $a = self::arsenal()->forSearch(self::search(providers: ['serp' => ['serper'], 'scrape' => ['ujeebu-prod']]), ['SERPER_API_KEY' => 's', 'UJEEBU_PROD_KEY' => 'k']);

        $text = $a->promptText();

        $this->assertStringStartsWith("SEARCH TOOLS (cost a call):\n- web_search: Google web results through Serper", $text);
        $this->assertStringContainsString("\n- site_search: a site's own search, read by its recipe with no AI (only the sites listed below)\n", $text);
        $this->assertStringContainsString('(a page read costs about 10 credits, its reading AI included in the estimate)', $text);
        $this->assertStringContainsString("\nSITES WITH THEIR OWN SEARCH (site_search):\n", $text);
        $this->assertStringNotContainsString('jobs_search', $text);
        $this->assertNotNull($a->siteSearch('amazon.com'));
    }

    public function test_the_plan_check_leaves_out_what_the_configured_providers_do_not_serve_and_says_why(): void
    {
        $a = self::arsenal()->forSearch(self::search(), self::SERPER_AND_SCRAPERAPI);
        $check = new PlanCheck($a, 40);
        $plan = SourcePlan::fromAnswer(['one_row' => 'a bakery in Lille', 'named' => [], 'actions' => [
            ['tool' => 'jobs_search', 'query' => 'boulanger Lille', 'why' => 'hiring bakeries'],
            ['tool' => 'web_search', 'query' => 'boulangeries Lille', 'why' => 'pages'],
            ['tool' => 'site_search', 'site' => 'yellowpages.com', 'query' => 'bakery', 'why' => 'its search'],
            ['tool' => 'read_listing', 'site' => 'listing.test', 'url' => 'https://listing.test/bakeries/lille', 'why' => 'a listing'],
        ]]);

        $out = $check->check($plan, 'Bakeries in Lille');

        $this->assertSame(['web_search', 'site_web_search', 'read_listing'], array_column($out->actions, 'tool'));
        $this->assertContains('Left out jobs search "boulanger Lille": not served by the search provider this install has (Serper)', $out->notes);
        $this->assertContains("yellowpages.com's own search is not available (a site's own search is read with Ujeebu's site recipes; this install's page provider is ScraperAPI): searched on the web instead", $out->notes);
    }

    public function test_without_a_page_provider_no_listing_is_read_and_without_a_search_provider_no_search_is_added(): void
    {
        $plan = SourcePlan::fromAnswer(['one_row' => 'a bakery', 'named' => [], 'actions' => [
            ['tool' => 'web_search', 'query' => 'boulangeries Lille', 'why' => 'pages'],
            ['tool' => 'read_listing', 'site' => 'listing.test', 'url' => 'https://listing.test/bakeries/lille', 'why' => 'a listing'],
        ]]);

        $searchOnly = self::arsenal()->forSearch(self::search(), ['SERPER_API_KEY' => 's']);
        $this->assertStringNotContainsString('read_listing', $searchOnly->promptText());
        $out = (new PlanCheck($searchOnly, 40))->check($plan, 'Bakeries in Lille');
        $this->assertSame(['web_search'], array_column($out->actions, 'tool'));
        $this->assertContains('Left out reading listing.test: no page provider is configured on this install', $out->notes);

        $pagesOnly = self::arsenal()->forSearch(self::search(), ['SCRAPERAPI_KEY' => 'p']);
        $this->assertSame([], $pagesOnly->searchTypes());
        $this->assertStringNotContainsString('web_search', $pagesOnly->promptText());
        $out = (new PlanCheck($pagesOnly, 40))->check($plan, 'Bakeries in Lille');
        $this->assertSame(['read_listing'], array_column($out->actions, 'tool'), 'no plain web search is added: there is none');
        $this->assertContains('Left out web search "boulangeries Lille": no search provider is configured on this install', $out->notes);
    }

    public function test_hosted_the_plan_check_says_what_it_always_said(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        $a = self::arsenal()->forSearch(self::search(), self::SERPER_AND_SCRAPERAPI);
        $plan = SourcePlan::fromAnswer(['one_row' => 'a bakery', 'named' => [], 'actions' => [
            ['tool' => 'maps_search', 'query' => 'boulangerie Lille', 'why' => 'places'],
            ['tool' => 'jobs_search', 'query' => '', 'why' => 'no words'],
        ]]);

        $out = (new PlanCheck($a, 40))->check($plan, 'Bakeries in Lille');

        $this->assertSame(['maps_search', 'web_search'], array_column($out->actions, 'tool'));
        $this->assertSame(['Left out jobs search: not available', 'Added a plain web search'], $out->notes);
    }

    public function test_with_relevant_sites_on_a_jobs_request_lists_the_job_boards_not_the_shops(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $this->parked(['tools_relevant_sites']);
        $d = self::search('Remote Go developer jobs in Europe with company and salary', ['entity_type' => 'job posting', 'entity_terms' => ['job posting'], 'serp_lang' => 'en', 'serp_location' => 'Europe'],
            [['name' => 'title', 'type' => 'text'], ['name' => 'company', 'type' => 'text'], ['name' => 'salary', 'type' => 'text']]);

        $sites = self::sites(self::arsenal()->forSearch($d)->promptText());

        $this->assertContains('indeed.com (jobs)', $sites);
        $this->assertContains('remoteok.com (jobs)', $sites);
        $this->assertNotContains('amazon.com (ecommerce)', $sites);
        $this->assertNotContains('vinted.com (classifieds)', $sites);
        $this->assertLessThanOrEqual((int) \App\Lib\Engine\Thresholds::get('plan.sites_listed_max'), count($sites));
    }

    public function test_with_relevant_sites_on_a_shopping_request_in_germany_lists_its_shops_and_no_other_countrys(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $this->parked(['tools_relevant_sites']);
        $d = self::search('iPhone 15 offers in Germany with price and shop', ['entity_type' => 'offer', 'entity_terms' => ['iPhone offer'], 'serp_lang' => 'de', 'serp_location' => 'Germany'],
            [['name' => 'product', 'type' => 'text'], ['name' => 'price', 'type' => 'price'], ['name' => 'shop', 'type' => 'text']]);

        $sites = self::sites(self::arsenal()->forSearch($d)->promptText());

        $this->assertContains('amazon.de (ecommerce)', $sites);
        $this->assertContains('idealo.de (ecommerce)', $sites);
        $this->assertLessThan(array_search('amazon.com (ecommerce)', $sites, true), array_search('amazon.de (ecommerce)', $sites, true), "the search's country first");
        foreach (['amazon.co.jp (ecommerce)', 'amazon.es (ecommerce)', 'indeed.com (jobs)', 'olx.pl (classifieds)', 'vinted.com (classifieds)'] as $other) {
            $this->assertNotContains($other, $sites, "another country's shop, or another kind of site");
        }
    }

    public function test_with_relevant_sites_on_a_site_the_request_names_is_listed_first(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $this->parked(['tools_relevant_sites']);
        $d = self::search('Remote Go developer jobs, also the ones posted as gigs on Upwork', ['entity_type' => 'job posting', 'serp_lang' => 'en'],
            [['name' => 'title', 'type' => 'text'], ['name' => 'company', 'type' => 'text']]);

        $sites = self::sites(self::arsenal()->forSearch($d)->promptText());

        $this->assertSame('upwork.com (freelance)', $sites[0] ?? null);
    }

    public function test_with_relevant_sites_off_or_unbound_every_site_is_listed(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $all = self::sites(self::arsenal()->promptText());
        $this->assertGreaterThan(30, count($all));
        $d = self::search('Remote Go developer jobs', ['entity_type' => 'job posting']);
        $this->assertSame($all, self::sites(self::arsenal()->forSearch($d)->promptText()), 'off: every site, whatever the request');
    }

    /** @return list<string> the lines of the SITES WITH THEIR OWN SEARCH block, without their dash */
    private static function sites(string $text): array
    {
        $out = [];
        $in = false;
        foreach (explode("\n", $text) as $line) {
            if (str_starts_with($line, 'SITES WITH THEIR OWN SEARCH')) { $in = true; continue; }
            if ($in && !str_starts_with($line, '- ')) { break; }
            if ($in) { $out[] = substr($line, 2); }
        }
        return $out;
    }
}
