<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Provider\ProviderResolver;
use PHPUnit\Framework\TestCase;

class ProviderFallbackIntegrationTest extends TestCase
{
    public function test_runtime_failure_falls_over_and_served_provider_cost_is_metered(): void
    {
        // ujeebu-qa serp (/serp) returns 503; serper (/search) returns 200 with one result.
        $http = (new ArrayHttpTransport())
            ->on('/serp', new HttpResponse(503, '{"error":"no eligible proxy profile available"}'))
            ->on('/search', new HttpResponse(200, '{"organic":[{"title":"Dir","link":"https://b.test/d","snippet":"d","position":1}]}'));
        $meter = new CostMeter();
        $catalog = ProviderCatalog::fromArray([
            'instances' => [
                'ujeebu-qa' => ['type' => 'ujeebu', 'base_uri' => 'http://gw.test', 'key_env' => 'UJEEBU_QA_KEY', 'usd_per_1000_credits' => 1.0],
                'serper' => ['type' => 'serper', 'key_env' => 'SERPER_API_KEY', 'usd_per_1000_calls' => 2.0],
            ],
            'endpoints' => ['serp' => ['ujeebu-qa', 'serper'], 'scrape' => ['ujeebu-qa'], 'extract' => ['ujeebu-qa']],
        ]);
        // both keys present -> both instances live; the failover is a RUNTIME 503, not a skipped key
        $providers = (new ProviderResolver($catalog, $http, $meter, ['UJEEBU_QA_KEY' => 'K1', 'SERPER_API_KEY' => 'K2']))
            ->resolve(['serp' => ['ujeebu-qa', 'serper']]);

        $rows = $providers->serp->search('dentist Austin', ['location' => 'us']);

        $this->assertSame('https://b.test/d', $rows[0]['link'], 'served by serper after ujeebu-qa 503');
        $this->assertSame(0.002, round($meter->totalUsd(), 4), 'cost recorded = serper flat 2.0/1000');
        $this->assertArrayHasKey('serper', $meter->byInstance());
        $this->assertArrayNotHasKey('ujeebu-qa', $meter->byInstance(), '503 carried no Ujb-credits, so nothing recorded for it');
    }
}
