<?php
namespace App\Test\Provider;

use App\Lib\Engine\Plan\ConfiguredProviders;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse};
use App\Lib\Harvester\Provider\{BuiltinFetchProvider, ProviderCatalog, ProviderResolver};
use App\Test\Support\{FakeSites, HostedEdition};
use PHPUnit\Framework\TestCase;

/**
 * The installed catalog's chains with every provider of the self-hosted edition: Serper and ScraperAPI at their base
 * addresses, the built-in fetcher keyless and last, only when Settings turn it on (SCOURJET_BUILTIN_FETCHER=1), and never
 * in a hosted pass. The planner's tool list (ConfiguredProviders) counts it as configured the same way.
 */
final class BuiltinChainTest extends TestCase
{
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        BuiltinFetchProvider::useTransport(null);
        putenv('SCOURJET_EDITION');
        ini_set('error_log', (string) $this->loggedTo);
    }

    private static function catalog(): ProviderCatalog
    {
        return ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml');
    }

    public function test_the_built_in_fetcher_reads_pages_only_when_turned_on_and_last(): void
    {
        $sites = (new FakeSites())->page('https://shops.test/a', FakeSites::html('A', 'Bakery A'));
        BuiltinFetchProvider::useTransport($sites);
        $off = (new ProviderResolver(self::catalog(), new ArrayHttpTransport(), new CostMeter(), []))->resolve([]);
        try {
            $off->scrape->fetch('https://shops.test/a');
            $this->fail('no page provider without a key or the fetcher');
        } catch (\RuntimeException $e) {
            $this->assertSame('no scrape providers configured', $e->getMessage());
        }

        $on = (new ProviderResolver(self::catalog(), new ArrayHttpTransport(), new CostMeter(), [BuiltinFetchProvider::ENV_ON => '1']))->resolve([]);
        $this->assertStringContainsString('Bakery A', $on->scrape->fetch('https://shops.test/a'));
        $this->assertNull($on->pages, 'no recipes or markdown: the page is read from its HTML');

        // With ScraperAPI too, ScraperAPI leads (at its base address) and the fetcher is its fallback.
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(500, 'down'));
        $both = (new ProviderResolver(self::catalog(), $http, new CostMeter(), ['SCRAPERAPI_KEY' => 'sk', BuiltinFetchProvider::ENV_ON => '1']))->resolve([]);
        $this->assertStringContainsString('Bakery A', $both->scrape->fetch('https://shops.test/a'));
        $this->assertStringStartsWith('https://api.scraperapi.com?api_key=sk&url=', $http->requested[0]);
    }

    public function test_serper_searches_at_its_base_address(): void
    {
        $catalog = ProviderCatalog::fromArray(['instances' => ['serper' => ['type' => 'serper', 'key_env' => 'SERPER_API_KEY', 'base_uri' => 'http://127.0.0.1:9/serper']],
            'endpoints' => ['serp' => ['serper']]]);
        $http = (new ArrayHttpTransport())->on('http://127.0.0.1:9/serper/search', new HttpResponse(200, '{"organic":[{"title":"A","link":"https://a.test","position":1}]}'));
        $rows = (new ProviderResolver($catalog, $http, new CostMeter(), ['SERPER_API_KEY' => 'k']))->resolve([])->serp->search('bakeries');
        $this->assertSame('https://a.test', $rows[0]['link']);
        $this->assertSame('https://google.serper.dev', self::catalog()->instance('serper')->baseUri);
    }

    public function test_a_hosted_pass_never_reads_with_the_built_in_fetcher(): void
    {
        HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        try {
            $sites = (new FakeSites())->page('https://shops.test/a', FakeSites::html('A', 'Bakery A'));
            BuiltinFetchProvider::useTransport($sites);
            $p = (new ProviderResolver(self::catalog(), new ArrayHttpTransport(), new CostMeter(), [BuiltinFetchProvider::ENV_ON => '1']))->resolve(['scrape' => ['builtin']]);
            $this->expectException(\RuntimeException::class);
            $p->scrape->fetch('https://shops.test/a');
        } finally {
            $this->assertSame([], $sites->asked());
            putenv('SCOURJET_EDITION');
        }
    }

    public function test_the_planners_tools_count_the_fetcher_when_on(): void
    {
        $p = ConfiguredProviders::of(self::catalog(), [], ['SERPER_API_KEY' => 'k', BuiltinFetchProvider::ENV_ON => '1']);
        $this->assertSame(['serper'], array_map(static fn($i) => $i->name, $p->search));
        $this->assertSame(['builtin'], array_map(static fn($i) => $i->name, $p->pages));
        $this->assertSame('Built-in fetcher', ConfiguredProviders::names($p->pages));

        $alone = ConfiguredProviders::of(self::catalog(), [], [BuiltinFetchProvider::ENV_ON => '1']);
        $this->assertSame([[], ['builtin']], [$alone->search, array_map(static fn($i) => $i->name, $alone->pages)], 'no search provider: pages the request names only');
        $this->assertSame('builtin', self::catalog()->lead('scrape', [], [BuiltinFetchProvider::ENV_ON => '1'])?->name);
    }
}
