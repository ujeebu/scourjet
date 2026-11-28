<?php
namespace App\Test\Provider;

use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Provider\ProviderInstance;
use PHPUnit\Framework\TestCase;

class ProviderCatalogTest extends TestCase
{
    private function catalog(): ProviderCatalog
    {
        return ProviderCatalog::fromArray([
            'instances' => [
                'ujeebu-prod' => ['type' => 'ujeebu', 'base_uri' => 'https://api.ujeebu.com', 'key_env' => 'UJEEBU_PROD_KEY', 'usd_per_1000_credits' => 1.0],
                'serper' => ['type' => 'serper', 'key_env' => 'SERPER_API_KEY', 'usd_per_1000_calls' => 1.0],
            ],
            'endpoints' => ['serp' => ['ujeebu-prod', 'serper'], 'scrape' => ['ujeebu-prod'], 'extract' => ['ujeebu-prod']],
        ]);
    }

    public function test_lists_available_instances_per_endpoint_in_order(): void
    {
        $this->assertSame(['ujeebu-prod', 'serper'], $this->catalog()->availableFor('serp'));
        $this->assertSame(['ujeebu-prod'], $this->catalog()->availableFor('scrape'));
        $this->assertSame([], $this->catalog()->availableFor('crawl'));
    }

    public function test_instance_lookup_exposes_type_and_cost(): void
    {
        $i = $this->catalog()->instance('serper');
        $this->assertSame('serper', $i->type);
        $this->assertSame('SERPER_API_KEY', $i->keyEnv);
        $this->assertSame('usd_per_1000_calls', $i->costBasis);
        $this->assertSame(1.0, $i->costRate);
    }

    public function test_ujeebu_instance_exposes_base_uri_and_credit_basis(): void
    {
        $i = $this->catalog()->instance('ujeebu-prod');
        $this->assertSame('https://api.ujeebu.com', $i->baseUri);
        $this->assertSame('usd_per_1000_credits', $i->costBasis);
    }

    public function test_unknown_instance_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->catalog()->instance('nope');
    }

    public function test_instances_returns_all_configured_instances(): void
    {
        $instances = $this->catalog()->instances();
        $this->assertNotEmpty($instances);
        foreach ($instances as $inst) {
            $this->assertInstanceOf(ProviderInstance::class, $inst);
        }
        $this->assertCount(2, $instances);
    }
}
