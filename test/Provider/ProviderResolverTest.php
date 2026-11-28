<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Provider\ProviderResolver;
use App\Lib\Harvester\Provider\SerpProvider;
use PHPUnit\Framework\TestCase;

class ProviderResolverTest extends TestCase
{
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');   // expected warnings (pauses, fallbacks) stay out of the output
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->loggedTo);
    }

    private function catalog(): ProviderCatalog
    {
        return ProviderCatalog::fromArray([
            'instances' => [
                'ujeebu-prod' => ['type' => 'ujeebu', 'base_uri' => 'https://api.ujeebu.com', 'key_env' => 'UJEEBU_PROD_KEY', 'usd_per_1000_credits' => 1.0],
                'serper' => ['type' => 'serper', 'key_env' => 'SERPER_API_KEY', 'usd_per_1000_calls' => 1.0],
            ],
            'endpoints' => ['serp' => ['ujeebu-prod', 'serper'], 'scrape' => ['ujeebu-prod']],
        ]);
    }

    public function test_page_source_comes_from_the_scrape_chain(): void
    {
        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, '{"markdown":"# Page"}'));
        $providers = (new ProviderResolver($this->catalog(), $http, new CostMeter(), ['UJEEBU_PROD_KEY' => 'K']))->resolve([]);
        $this->assertSame('# Page', $providers->pages?->markdown('https://x.test/'));

        $none = (new ProviderResolver($this->catalog(), new ArrayHttpTransport(), new CostMeter(), []))->resolve([]);
        $this->assertNull($none->pages, 'no instance offers recipes/markdown without a key');
    }

    public function test_builds_fallback_in_job_selected_order_and_skips_unset_keys(): void
    {
        $http = (new ArrayHttpTransport())->on('/search', new HttpResponse(200, '{"organic":[{"title":"B","link":"https://b.test","position":1}]}'));
        $resolver = new ProviderResolver($this->catalog(), $http, new CostMeter(), ['SERPER_API_KEY' => 'K']);
        $providers = $resolver->resolve(['serp' => ['ujeebu-prod', 'serper']]);
        $this->assertInstanceOf(SerpProvider::class, $providers->serp);
        $rows = $providers->serp->search('q');
        $this->assertSame('https://b.test', $rows[0]['link']);   // ujeebu-prod skipped (no key) -> serper served
    }

    public function test_an_instance_the_install_does_not_have_is_left_out_as_one_with_no_key(): void
    {
        // A development setup's instance (ujeebu-qa, from providers.dev.yml) named by a template, the default chains or an
        // older search: a public install has no such instance, and the chain is what it has.
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, '{"organic_results":[{"title":"A","link":"https://a.test","position":1}]}'));
        $resolver = new ProviderResolver($this->catalog(), $http, new CostMeter(), ['UJEEBU_PROD_KEY' => 'K', 'UJEEBU_QA_KEY' => 'Q', 'UJEEBU_USE_QA' => '1']);
        $rows = $resolver->resolve(['serp' => ['ujeebu-prod', 'ujeebu-qa']])->serp->search('q');
        $this->assertSame('https://a.test', $rows[0]['link']);
        $this->assertCount(1, $http->requested);
    }

    public function test_job_referencing_unavailable_instance_throws(): void
    {
        $resolver = new ProviderResolver($this->catalog(), new ArrayHttpTransport(), new CostMeter(), ['UJEEBU_PROD_KEY' => 'K']);
        $this->expectException(\InvalidArgumentException::class);
        $resolver->resolve(['scrape' => ['serper']]);   // serper is in the catalog, but not for the 'scrape' endpoint
    }

    public function test_omitted_selection_uses_catalog_default_order(): void
    {
        $resolver = new ProviderResolver($this->catalog(), new ArrayHttpTransport(), new CostMeter(), ['UJEEBU_PROD_KEY' => 'K']);
        $providers = $resolver->resolve([]);
        $this->assertInstanceOf(SerpProvider::class, $providers->serp);
    }

    public function test_prod_leads_the_chain_qa_only_when_opted_in(): void
    {
        $catalog = ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml');
        foreach (['serp', 'scrape'] as $ep) {
            $this->assertSame('ujeebu-prod', $catalog->availableFor($ep)[0], "$ep chain leads with prod");
        }
        $this->assertSame([], $catalog->availableFor('extract'), 'pages are never read through /extract');
        // The opt-in instance as a development setup's providers.dev.yml adds it (the public catalog has none).
        $catalog = ProviderCatalog::fromArray(['instances' => [
            'ujeebu-prod' => ['type' => 'ujeebu', 'base_uri' => 'https://api.ujeebu.com', 'key_env' => 'UJEEBU_PROD_KEY', 'usd_per_1000_credits' => 1.0],
            'ujeebu-qa' => ['type' => 'ujeebu', 'base_uri' => 'http://qa.ujeebu.example', 'key_env' => 'UJEEBU_QA_KEY', 'opt_in_env' => 'UJEEBU_USE_QA', 'usd_per_1000_credits' => 1.0],
        ], 'endpoints' => ['serp' => ['ujeebu-prod', 'ujeebu-qa'], 'scrape' => ['ujeebu-prod', 'ujeebu-qa']]]);
        $serpBody = '{"organic_results":[{"title":"A","link":"https://a.test","position":1}]}';
        $keys = ['UJEEBU_PROD_KEY' => 'P', 'UJEEBU_QA_KEY' => 'Q'];
        // A dataset that still lists QA first: QA is ignored unless opted in.
        $legacy = ['serp' => ['ujeebu-qa', 'ujeebu-prod']];

        foreach ([[$keys, 'api.ujeebu.com'], [$keys + ['UJEEBU_USE_QA' => '0'], 'api.ujeebu.com']] as [$env, $host]) {
            $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(503, 'down'))->on('/serp', new HttpResponse(503, 'down'));
            try {
                (new ProviderResolver($catalog, $http, new CostMeter(), $env))->resolve($legacy)->serp->search('q');
            } catch (\RuntimeException) {
            }
            $this->assertCount(1, $http->requested, 'only prod is tried');
            $this->assertStringContainsString($host, $http->requested[0]);
        }

        // Opted in: prod first, QA joins after it.
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(503, 'down'))->on('/serp', new HttpResponse(200, $serpBody));
        $rows = (new ProviderResolver($catalog, $http, new CostMeter(), $keys + ['UJEEBU_USE_QA' => '1']))->resolve($legacy)->serp->search('q');
        $this->assertSame('https://a.test', $rows[0]['link']);
        $this->assertStringContainsString('api.ujeebu.com', $http->requested[0]);
        $this->assertStringContainsString('qa.ujeebu.example', $http->requested[1]);

        // Opted in without a QA key: QA stays out.
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $serpBody));
        (new ProviderResolver($catalog, $http, new CostMeter(), ['UJEEBU_PROD_KEY' => 'P', 'UJEEBU_USE_QA' => '1']))->resolve([])->serp->search('q');
        $this->assertCount(1, $http->requested);
    }
}
