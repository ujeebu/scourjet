<?php
namespace App\Test\Discovery;
use App\Lib\Harvester\Discovery\{DiscoveryComposer, DiscoveryInput, SeedUrlsStrategy, SerpQueriesStrategy};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use PHPUnit\Framework\TestCase;
class DiscoveryComposerTest extends TestCase {
    public function test_input_holds_kind_value_params(): void {
        $i = new DiscoveryInput('query', 'rtx 4070', ['search_type' => 'shopping']);
        $this->assertSame('query', $i->kind);
        $this->assertSame('rtx 4070', $i->value);
        $this->assertSame('shopping', $i->params['search_type']);
    }
    public function test_composes_seed_urls_first_then_queries_deduped(): void {
        $config = JobConfig::fromArray([
            'objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']],
            'sources' => ['seed_urls' => ['https://dir.example/list', 'https://dir.example/list']],   // dup
        ]);
        $plan = Plan::fromArray(['seed_queries' => ['q1', 'q2', 'q1'], 'steps' => []]);   // dup q1
        $composer = new DiscoveryComposer([new SeedUrlsStrategy(), new SerpQueriesStrategy()]);
        $out = $composer->compose($config, $plan, null);
        $kinds = array_map(fn($i) => $i->kind . ':' . $i->value, $out);
        $this->assertSame(['url:https://dir.example/list', 'query:q1', 'query:q2'], $kinds);   // urls first, deduped
    }
    public function test_from_config_defaults_to_seedurls_then_serpqueries(): void {
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']],
            'sources' => ['seed_urls' => ['https://a.example/x'], 'search_terms' => ['t1']]]);
        $composer = DiscoveryComposer::fromConfig($config);
        $out = $composer->compose($config, Plan::fromArray(['seed_queries' => [], 'steps' => []]), null);
        // plan has no queries -> SerpQueriesStrategy falls back to sources.search_terms
        $vals = array_map(fn($i) => $i->kind . ':' . $i->value, $out);
        $this->assertContains('url:https://a.example/x', $vals);
        $this->assertContains('query:t1', $vals);
    }
}
