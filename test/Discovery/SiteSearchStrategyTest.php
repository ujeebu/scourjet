<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Discovery\DiscoveryComposer;
use App\Lib\Harvester\Discovery\SiteSearchStrategy;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** Site search inputs: {site, search:{param: value}} → the site's url_template → its result recipe. */
class SiteSearchStrategyTest extends TestCase
{
    private function knowledge(): UjeebuKnowledge
    {
        return UjeebuKnowledge::fromDir(__DIR__ . '/../fixtures/knowledge/bundle');
    }

    private function config(array $sources = []): JobConfig
    {
        return JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'title', 'type' => 'string', 'role' => 'identity']], 'sources' => $sources]);
    }

    private function discoverer(FakePageReader $reader): Discoverer
    {
        $serp = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array { throw new \LogicException('a site search never calls the SERP'); }
        };
        $paginator = new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string { return null; }
        };
        $d = new Discoverer($serp, $reader, $paginator);
        $d->useKnowledge($this->knowledge());
        $d->useSchema($this->config()->schema());
        return $d;
    }

    public function test_strategy_yields_site_search_inputs_from_plan_and_sources(): void
    {
        $plan = Plan::fromArray(['seed_queries' => ['a query', ['site' => 'linkedin.com', 'search' => ['query' => 'data analyst']]]]);
        $config = $this->config(['site_searches' => [['site' => 'play.google.com', 'search' => ['query' => 'vpn']], 'junk']]);

        $inputs = iterator_to_array((new SiteSearchStrategy())->inputs($config, $plan, null), false);

        $this->assertCount(2, $inputs);
        $this->assertSame('site-search', $inputs[0]->kind);
        $this->assertSame(['site' => 'linkedin.com', 'search' => ['query' => 'data analyst']], $inputs[0]->params);
        $this->assertSame('play.google.com', $inputs[1]->params['site']);
        $this->assertStringContainsString('data analyst', $inputs[0]->value);
    }

    public function test_a_search_engine_stored_as_a_site_search_is_not_an_input(): void
    {
        // A plan approved before the planner dropped them still carries search engines.
        $plan = Plan::fromArray(['seed_queries' => [
            ['site' => 'google.com', 'search' => ['q' => 'x', 'tbm' => 'lcl']],
            ['site' => 'bing.com', 'search' => ['q' => 'x']],
            ['site' => 'linkedin.com', 'search' => ['query' => 'x']],
        ]]);

        $inputs = iterator_to_array((new SiteSearchStrategy())->inputs($this->config(), $plan, null), false);

        $this->assertSame(['linkedin.com'], array_map(static fn($i) => $i->params['site'], $inputs));
    }

    public function test_site_search_is_a_default_discovery_strategy(): void
    {
        $plan = Plan::fromArray(['seed_queries' => [['site' => 'linkedin.com', 'search' => ['query' => 'data analyst']]]]);

        $kinds = array_map(fn($i) => $i->kind, DiscoveryComposer::fromConfig($this->config())->compose($this->config(), $plan, null));

        $this->assertContains('site-search', $kinds);
    }

    public function test_site_search_builds_url_from_template_and_params(): void
    {
        $reader = new FakePageReader([FakePageReader::page([['title' => 'Data Analyst'], ['title' => 'Senior Data Analyst']])]);
        $disc = $this->discoverer($reader);

        $rows = $disc->discover([['site' => 'linkedin.com', 'search' => ['query' => '  data   analyst ', 'location' => 'Austin, Texas']]]);

        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=data%20analyst&location=Austin%2C%20Texas', $reader->calls[0]['url']);
        $this->assertSame('linkedin/listing', $reader->calls[0]['hints']['recipe'] ?? null, 'read with the result recipe');
        $this->assertSame('listing', $reader->calls[0]['mode']);
        $this->assertSame(['Data Analyst', 'Senior Data Analyst'], array_map(fn($r) => $r['data']['title'], $rows));
        $this->assertSame([], $disc->errors);
    }

    public function test_invalid_search_param_uses_default(): void
    {
        $reader = new FakePageReader([FakePageReader::page([['title' => 'Data Analyst']])]);
        $disc = $this->discoverer($reader);
        $events = [];
        $disc->onNotice(function (array $n) use (&$events): void { $events[] = $n['message']; });

        $disc->discover([['site' => 'linkedin.com', 'search' => ['query' => 'data analyst', 'posted' => 'fortnight']]]);

        // 'posted' falls back to its default (any time), which adds nothing to the url
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=data%20analyst&location=United%20States', $reader->calls[0]['url']);
        $this->assertCount(1, $events);
        $this->assertStringContainsString("invalid value 'fortnight' for search param 'posted'", $events[0]);
        $this->assertStringContainsString('linkedin.com', $events[0]);
    }

    public function test_site_search_missing_a_required_param_or_without_recipe_is_an_error_not_a_call(): void
    {
        $reader = new FakePageReader();
        $disc = $this->discoverer($reader);

        $disc->discover([
            ['site' => 'linkedin.com', 'search' => ['location' => 'Austin']],
            ['site' => 'afp.com', 'search' => ['query' => 'x']],
        ]);

        $this->assertSame([], $reader->calls);
        $this->assertCount(2, $disc->errors);
        $this->assertStringContainsString("missing required search param 'query'", $disc->errors[0]['error']);
        $this->assertStringContainsString('no site search', $disc->errors[1]['error']);
    }
}
