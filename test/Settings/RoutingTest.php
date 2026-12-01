<?php
namespace App\Test\Settings;

use App\Lib\Settings\{Adapters, Connection, Routing, RoutingStore, SettingsStore};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The install's routing (Settings\Routing): named connections (an adapter, an address, a key or the variable holding it,
 * options), several of one provider each with its own key; the six roles' ordered lists (web search, page reading,
 * JavaScript pages, crawl, AI planner, AI reader), their default order, entries a connection cannot hold left out and
 * said; the gap badges; a role that starts on a local model keeping to local ones; the capability matrix
 * (provider_adapters.json) agreeing with the planner's tool catalog; and the saved changes (RoutingStore).
 */
final class RoutingTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) { TestDir::remove($this->dir, 'sj_routing_'); }
    }

    /** @param array<string, array<string, mixed>> $connections @param array<string, mixed> $roles */
    private static function routing(array $connections, array $roles = [], array $env = []): Routing
    {
        return Routing::fromSettings(['connections' => $connections, 'roles' => $roles], $env);
    }

    public function test_the_default_order_puts_ujeebu_first_and_each_role_holds_only_what_can_serve_it(): void
    {
        $r = self::routing(['fetcher' => ['adapter' => 'builtin'], 'serper' => ['adapter' => 'serper', 'key' => 'srp-1234567'],
            'ujeebu' => ['adapter' => 'ujeebu', 'key' => 'ujb-1234567'], 'claude' => ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']], []);
        $this->assertSame(['ujeebu', 'serper'], $r->role('serp'));
        $this->assertSame(['ujeebu', 'fetcher'], $r->role('page'));
        $this->assertSame(['ujeebu'], $r->role('js_page'));
        $this->assertSame(['ujeebu'], $r->role('crawl'));
        $this->assertSame([['connection' => 'claude', 'model' => 'claude-sonnet-5-5']], $r->aiRole('planner'));
        $this->assertSame([['connection' => 'claude', 'model' => 'claude-haiku-5-5']], $r->aiRole('reader'));
        $this->assertSame(['serp' => ['ujeebu', 'serper'], 'scrape' => ['ujeebu', 'fetcher'], 'js' => ['ujeebu'], 'crawl' => ['ujeebu']], $r->selection());
        $this->assertSame([], $r->gaps(), 'Ujeebu serves every role');
    }

    public function test_the_page_and_search_apis_take_their_place_in_each_roles_default_order_and_read_plainly_first(): void
    {
        $c = ['fc' => ['adapter' => 'firecrawl', 'key' => 'fc-1234567'], 'zyte' => ['adapter' => 'zyte', 'key' => 'zy-1234567'],
            'bee' => ['adapter' => 'scrapingbee', 'key' => 'sb-1234567'], 'serpapi' => ['adapter' => 'serpapi', 'key' => 'sa-1234567'],
            'zr' => ['adapter' => 'zenrows', 'key' => 'zr-1234567'], 'sapi' => ['adapter' => 'scraperapi', 'key' => 'sc-1234567'],
            'brd' => ['adapter' => 'brightdata', 'key' => 'brd-1234567'], 'fetcher' => ['adapter' => 'builtin'], 'serper' => ['adapter' => 'serper', 'key' => 'srp-1234567'], 'claude' => ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']];
        $r = self::routing($c);
        $this->assertSame(['serper', 'serpapi', 'bee', 'fc', 'brd'], $r->role('serp'), 'the search APIs, then the page APIs that also search');
        $this->assertSame(['bee', 'zr', 'zyte', 'sapi', 'fc', 'brd', 'fetcher'], $r->role('page'), 'the page APIs, the built-in fetcher last');
        $this->assertSame(['bee', 'zr', 'zyte', 'sapi', 'fc', 'brd'], $r->role('js_page'));
        $this->assertSame(['search', 'maps', 'news', 'jobs', 'videos'], $r->searchTypes(), 'SerpApi serves what Serper lacks');
        $this->assertTrue($r->pagesStartPlain(), 'ScrapingBee renders a page only when it needs its JavaScript');
        $this->assertFalse(self::routing(['fc' => $c['fc']])->pagesStartPlain(), 'Firecrawl renders every page');
        $this->assertTrue(self::routing(['zyte' => $c['zyte']])->pagesStartPlain());
        $this->assertTrue(self::routing(['brd' => $c['brd']])->pagesStartPlain(), 'Bright Data renders a page when asked');
        $this->assertSame(['ujeebu', 'bee'], self::routing(['bee' => $c['bee'], 'ujeebu' => ['adapter' => 'ujeebu', 'key' => 'ujb-1234567']])->role('page'), 'Ujeebu first');
        // Each connection becomes a catalog instance of its type, priced as providers.yml prices that type.
        $cat = $r->catalog();
        $this->assertSame(['usd_per_1000_credits', 0.2533], [$cat->instance('bee')->costBasis, $cat->instance('bee')->costRate]);
        $this->assertSame(['usd_per_1000_calls', 0.44, 4.02], [$cat->instance('zyte')->costBasis, $cat->instance('zyte')->costRate, $cat->instance('zyte')->jsCostRate]);
        $this->assertSame(['usd_per_1000_calls', 25.0], [$cat->instance('serpapi')->costBasis, $cat->instance('serpapi')->costRate]);
        $this->assertSame('https://api.firecrawl.dev/v2', $cat->instance('fc')->baseUri);
        $this->assertSame(['usd_per_1000_calls', 1.5, ['zone' => 'web_unlocker1', 'serp_zone' => 'serp_api1']],
            [$cat->instance('brd')->costBasis, $cat->instance('brd')->costRate, $cat->instance('brd')->options], 'Bright Data: its default zones when the connection names none');
        $this->assertSame('sb-1234567', $r->env()[$cat->instance('bee')->keyEnv]);
        $built = (new \App\Lib\Harvester\Provider\ProviderResolver($cat, new \App\Lib\Harvester\Http\ArrayHttpTransport(), new \App\Lib\Harvester\CostMeter(), $r->env()))->resolve($r->selection());
        $this->assertInstanceOf(\App\Lib\Harvester\Provider\FallbackScrapeProvider::class, $built->scrape);
        $this->assertNull($built->pages, 'no markdown page source: pages are read as HTML');
    }

    public function test_saved_lists_keep_their_order_and_leave_out_what_cannot_serve_with_a_reason(): void
    {
        $r = self::routing(['serper' => ['adapter' => 'serper', 'key' => 'srp-1234567'], 'fetcher' => ['adapter' => 'builtin'],
            'ujeebu' => ['adapter' => 'ujeebu', 'key' => 'ujb-1234567'], 'gpt' => ['adapter' => 'openai', 'key' => 'sk-oa-1234567']],
            ['serp' => ['serper', 'ujeebu'], 'page' => ['fetcher', 'ujeebu', 'ghost'], 'js_page' => ['fetcher'], 'crawl' => [],
             'planner' => [['connection' => 'gpt', 'model' => 'gpt-6.1-terra']], 'reader' => [['connection' => 'gpt', 'model' => ''], ['connection' => 'serper', 'model' => '']]]);
        $this->assertSame(['serper', 'ujeebu'], $r->role('serp'));
        $this->assertSame(['fetcher', 'ujeebu'], $r->role('page'));
        $this->assertSame([], $r->role('js_page'), 'the built-in fetcher runs no JavaScript');
        $this->assertSame([], $r->role('crawl'), 'a role emptied by hand stays empty');
        $this->assertSame([['connection' => 'gpt', 'model' => 'gpt-6.1-terra']], $r->aiRole('planner'));
        $this->assertSame([['connection' => 'gpt', 'model' => 'gpt-6-luna']], $r->aiRole('reader'), 'the adapter\'s default reader model');
        $problems = implode(' ', $r->problems());
        $this->assertStringContainsString('Page reading: no connection ghost.', $problems);
        $this->assertStringContainsString('JavaScript pages: Built-in fetcher cannot', $problems);
        $this->assertStringContainsString('AI reader: Serper cannot', $problems);
        $this->assertSame(['js_page' => Routing::NO_JS, 'crawl' => Routing::NO_CRAWL], $r->gaps(), 'web search served by both, so no search type is missing');
    }

    public function test_gap_badges_name_what_is_unavailable_in_plain_words(): void
    {
        $r = self::routing(['serper' => ['adapter' => 'serper', 'key' => 'srp-1234567'], 'fetcher' => ['adapter' => 'builtin'], 'gpt' => ['adapter' => 'openai', 'key' => 'sk-oa-1234567']]);
        $this->assertSame(['search', 'maps', 'news'], $r->searchTypes());
        $this->assertSame(['serp_jobs' => 'Jobs search unavailable', 'serp_videos' => 'Videos search unavailable', 'js_page' => 'No JavaScript rendering: pages that draw their content with JavaScript may come back empty.',
            'crawl' => 'Crawl unavailable: a site is read page by page.'], $r->gaps());
        $none = self::routing(['fetcher' => ['adapter' => 'builtin'], 'gpt' => ['adapter' => 'openai', 'key' => 'sk-oa-1234567']]);
        $this->assertSame(Routing::NO_SEARCH, $none->gaps()['serp']);
        $this->assertSame([], $none->missing(), 'no web search still searches (the pages the request names)');
        $this->assertSame(['ai' => Routing::NEEDS_AI], self::routing(['fetcher' => ['adapter' => 'builtin']])->missing(), 'no AI: cannot run');
    }

    public function test_several_connections_of_one_provider_each_with_its_own_key(): void
    {
        $r = self::routing(['ujeebu-main' => ['adapter' => 'ujeebu', 'key' => 'ujb-main-123'], 'ujeebu-spare' => ['adapter' => 'ujeebu', 'key_env' => 'SPARE_UJEEBU_KEY'],
            'claude' => ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']], [], ['SPARE_UJEEBU_KEY' => 'ujb-spare-123']);
        $this->assertSame(['ujeebu-main', 'ujeebu-spare'], $r->role('serp'));
        $this->assertSame(['SJ_CONN_UJEEBU_MAIN_KEY' => 'ujb-main-123', 'UJEEBU_PROD_KEY' => 'ujb-main-123', 'SPARE_UJEEBU_KEY' => 'ujb-spare-123'], $r->env());
        $this->assertSame(['SJ_CONN_UJEEBU_MAIN_KEY', 'UJEEBU_PROD_KEY'], $r->settingsNames(), 'only what Settings gave');
        $catalog = $r->catalog();
        $this->assertSame(['ujeebu-main', 'ujeebu-spare'], $catalog->availableFor('serp'));
        $this->assertSame('$SPARE_UJEEBU_KEY', $r->connection('ujeebu-spare')?->keyPreview());
    }

    public function test_a_role_that_starts_on_a_local_model_never_falls_back_to_the_cloud(): void
    {
        $local = ['adapter' => 'compatible', 'base_url' => 'http://192.168.1.20:11434/v1', 'options' => ['reader_model' => 'qwen3.5:9b']];
        $cloud = ['adapter' => 'openai', 'key' => 'sk-oa-1234567'];
        $r = self::routing(['box' => $local, 'gpt' => $cloud], ['reader' => [['connection' => 'box'], ['connection' => 'gpt']], 'planner' => [['connection' => 'gpt'], ['connection' => 'box']]]);
        $this->assertSame(['box'], array_column($r->aiRole('reader'), 'connection'));
        $this->assertStringContainsString('AI reader: it starts on a model of your own network', implode(' ', $r->problems()));
        $this->assertSame(['gpt', 'box'], array_column($r->aiRole('planner'), 'connection'), 'cloud first, then local, is allowed');
        $this->assertSame([true, false], [$r->connection('box')?->isLocal(), $r->connection('gpt')?->isLocal()]);
    }

    public function test_which_connections_are_local(): void
    {
        $at = static fn(string $url): bool => (bool) Connection::fromArray('x', ['adapter' => 'compatible', 'base_url' => $url], [])?->isLocal();
        foreach (['http://localhost:11434/v1', 'http://127.0.0.1:1234/v1', 'http://10.0.0.5:8000/v1', 'http://gpu.lan:11434/v1', 'http://ollama:11434/v1', 'http://[::1]:8000/v1'] as $u) {
            $this->assertTrue($at($u), $u);
        }
        foreach (['https://openrouter.ai/api/v1', 'https://api.groq.com/openai/v1', 'http://8.8.8.8/v1'] as $u) { $this->assertFalse($at($u), $u); }
        $this->assertFalse((bool) Connection::fromArray('a', ['adapter' => 'anthropic', 'key' => 'k'], [])?->isLocal());
    }

    public function test_a_key_is_read_only_from_a_variable_named_for_a_key(): void
    {
        $env = ['OPENROUTER_API_KEY' => 'or-123', 'SJ_DB_PASSWORD' => 'secret', 'GROQ_TOKEN' => 'gq-123'];
        $this->assertSame('or-123', Connection::fromArray('a', ['adapter' => 'compatible', 'key_env' => 'OPENROUTER_API_KEY'], $env)?->key);
        $this->assertSame('gq-123', Connection::fromArray('a', ['adapter' => 'compatible', 'key_env' => 'GROQ_TOKEN'], $env)?->key);
        $this->assertSame('', Connection::fromArray('a', ['adapter' => 'compatible', 'key_env' => 'SJ_DB_PASSWORD'], $env)?->key, 'never another of the install\'s variables');
        $this->assertNull(Connection::fromArray('Bad Id', ['adapter' => 'openai'], []));
        $this->assertNull(Connection::fromArray('a', ['adapter' => 'brave'], []), 'an adapter ScourJet does not ship');
    }

    public function test_the_ai_models_the_code_names_go_to_the_role_and_model_the_install_chose(): void
    {
        $r = self::routing(['box' => ['adapter' => 'compatible', 'base_url' => 'http://localhost:11434/v1', 'options' => ['reader_model' => 'qwen3.5:9b', 'planner_model' => 'qwen3.5:27b']]]);
        $this->assertSame(['planner', 'reader'], [$r->roleOf('claude-opus-4-8'), $r->roleOf('claude-haiku-4-5')]);
        $this->assertSame(['qwen3.5:27b', 'qwen3.5:9b'], [$r->modelFor('claude-opus-4-8'), $r->modelFor('claude-haiku-4-5')]);
        $both = self::routing(['claude' => ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']]);
        $this->assertSame('claude-haiku-4-5', $both->modelFor('claude-haiku-4-5'), 'a model of the connection\'s own family, named by the code, is kept');
    }

    public function test_the_capability_matrix_agrees_with_the_planners_tools(): void
    {
        $catalog = (array) json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/tool_catalog.json'), true);
        $tools = array_keys((array) ($catalog['tools'] ?? $catalog));
        $serper = array_values(array_filter($tools, static fn(string $t): bool => str_starts_with($t, 'serper:')));
        $types = array_map(static fn(string $t): string => ['serper:serp' => 'search', 'serper:search' => 'search'][$t] ?? substr($t, 7), $serper);
        sort($types);
        $matrix = Adapters::searchTypes('serper');
        sort($matrix);
        $this->assertSame($matrix, $types, 'each search type the matrix gives Serper is a planner tool, and no other');
        $this->assertNotContains('jobs', Adapters::searchTypes('serper'));
        foreach (Adapters::names() as $a) {
            foreach (Adapters::ROLES as $role) {
                if (Adapters::serves($a, $role) && in_array($role, Adapters::AI_ROLES, true)) { $this->assertNotSame('', Adapters::defaultModel($a, $role) . ($a === 'compatible' ? 'x' : ''), "$a $role"); }
            }
        }
        $later = Adapters::later();
        foreach (['Brave Search', 'SearXNG'] as $l) { $this->assertContains($l, $later); }
        foreach (['ScraperAPI', 'Firecrawl', 'Zyte API', 'Bright Data'] as $l) { $this->assertNotContains($l, $later, $l . ' ships'); }
        foreach ($later as $l) { $this->assertFalse(Adapters::exists(strtolower(strtok($l, ' '))), 'no dead option: ' . $l); }
    }

    public function test_the_store_saves_connections_and_roles_and_keeps_a_key_left_blank(): void
    {
        $this->dir = TestDir::make('sj_routing_');
        $store = new RoutingStore(new SettingsStore($this->dir));
        $this->assertSame('Give the connection a name of lower-case letters, digits and dashes.', $store->put('Bad', ['adapter' => 'openai', 'key' => 'k']));
        $this->assertSame('Choose a provider ScourJet supports.', $store->put('x', ['adapter' => 'brave', 'key' => 'k']));
        $this->assertSame('OpenAI: add its key.', $store->put('gpt', ['adapter' => 'openai']));
        $this->assertNull($store->put('gpt', ['adapter' => 'openai', 'key' => 'sk-oa-1234567']));
        $this->assertNull($store->put('gpt', ['adapter' => 'openai', 'label' => 'Team OpenAI', 'key' => '']), 'a blank key keeps the saved one');
        $this->assertSame('A connection named gpt exists already, for another provider.', $store->put('gpt', ['adapter' => 'serper', 'key' => 'k']));
        $this->assertNull($store->put('fetcher', ['adapter' => 'builtin']));
        $this->assertSame(['Team OpenAI', 'sk-oa-1234567'], [$store->routing()->connection('gpt')?->label, $store->routing()->connection('gpt')?->key]);

        $store->saveRoles(['page' => ['fetcher', 'gpt'], 'reader' => [['connection' => 'gpt', 'model' => 'gpt-6.1-terra'], ['connection' => 'fetcher']]]);
        $this->assertSame(['fetcher'], $store->savedRoles()['page'], 'an entry its connection cannot hold is not saved');
        $this->assertSame([['connection' => 'gpt', 'model' => 'gpt-6.1-terra']], $store->savedRoles()['reader']);
        $this->assertSame('gpt-6.1-terra', $store->routing()->readerModel());
        $store->remove('gpt');
        $this->assertNull($store->routing()->connection('gpt'));
        $this->assertSame([], $store->savedRoles()['reader'], 'and from every role');
    }

    public function test_an_install_set_up_before_connections_keeps_what_it_ran_with_at_its_first_change(): void
    {
        $this->dir = TestDir::make('sj_routing_');
        $settings = new SettingsStore($this->dir);
        $settings->save('default', ['llm' => ['provider' => 'Anthropic', 'key' => 'sk-ant-1234567'], 'providers' => ['serper' => 'srp-1234567'], 'fetch' => ['builtin' => true]]);
        $store = new RoutingStore($settings);
        $this->assertNull($store->put('gpt', ['adapter' => 'openai', 'key' => 'sk-oa-1234567']));
        $r = $store->routing();
        $this->assertSame(['anthropic', 'fetcher', 'gpt', 'serper'], (static function (array $ids): array { sort($ids); return $ids; })(array_keys($r->connections())));
        $this->assertSame(['anthropic', 'gpt'], array_column($r->aiRole('reader'), 'connection'), 'the default order: Anthropic, then OpenAI');
    }
}
