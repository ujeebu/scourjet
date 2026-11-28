<?php
namespace App\Test;

use App\Lib\Harvester\JobConfig;
use PHPUnit\Framework\TestCase;

class JobConfigProvidersTest extends TestCase
{
    public function test_providers_block_is_exposed(): void
    {
        $c = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [['name' => 'name', 'type' => 'string']],
            'providers' => ['serp' => ['serper', 'ujeebu-prod'], 'scrape' => ['ujeebu-prod']],
        ]);
        $this->assertSame(['serp' => ['serper', 'ujeebu-prod'], 'scrape' => ['ujeebu-prod']], $c->providers());
    }

    public function test_providers_defaults_to_empty(): void
    {
        $c = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']]]);
        $this->assertSame([], $c->providers());
    }
}
