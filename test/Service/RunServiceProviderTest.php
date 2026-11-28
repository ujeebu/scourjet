<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunService;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\RunServiceProvider;
use PHPUnit\Framework\TestCase;

final class RunServiceProviderTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/sj_rsp_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);

        // Isolate from any prior state
        RunServiceProvider::reset();
        // Override storage dir so resolve() doesn't write into the real storage tree
        putenv('SCOURJET_STORAGE=' . $this->tmp);
        // Ensure no LLM key is set for the no-key path test
        putenv('ANTHROPIC_API_KEY');
    }

    protected function tearDown(): void
    {
        RunServiceProvider::reset();
        putenv('SCOURJET_STORAGE');
        putenv('ANTHROPIC_API_KEY');
        // Clean up tmp dir
        $this->rmrf($this->tmp);
    }

    /**
     * resolve() with NO ANTHROPIC_API_KEY returns a working RunService
     * and non-LLM calls (templates / datasets) do not throw.
     */
    public function test_resolve_without_api_key_returns_working_service(): void
    {
        $svc = RunServiceProvider::resolve();

        $this->assertInstanceOf(RunService::class, $svc);

        // templates() must not throw and must return a non-empty list
        $templates = $svc->templates();
        $this->assertNotEmpty($templates);

        // datasets() for the default workspace must not throw
        $ctx = \App\Lib\Harvester\Domain\WorkspaceContext::default();
        $datasets = $svc->datasets($ctx);
        $this->assertIsArray($datasets);
    }

    /**
     * With no LLM key a home-screen prompt still saves a dataset, and its search ends
     * Stopped / llm_unavailable (retryable) instead of hanging in Planning or throwing.
     */
    public function test_prompt_without_api_key_stops_with_llm_unavailable(): void
    {
        $svc = RunServiceProvider::resolve();

        $ds = $svc->createFromPrompt(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'dentists in Rabat');

        $search = $svc->getDataset($ds->id)->search;
        $this->assertSame('stopped', $search['status']);
        $this->assertSame('planning_failed', $search['error']);
        $this->assertSame('llm_unavailable', $search['stopReason']);
    }

    /**
     * resolve() returns the same instance on repeated calls (singleton behaviour).
     */
    /**
     * Self-hosted, the web's AI is the install's routing: its AI roles' connections and models, here OpenAI then a local
     * endpoint as its fallback, no Anthropic key anywhere (a worker it starts reads the same saved routing: SelfHostedBoot).
     * An install set up before connections (the earlier Settings fields, its fallback side on) is read the same way.
     * reset() takes the AI back.
     */
    public function test_the_web_ai_is_the_installs_routing_on_its_own_connections(): void
    {
        $store = new \App\Lib\Settings\RoutingStore(new \App\Lib\Settings\SettingsStore($this->tmp));
        $this->assertNull($store->put('openai', ['adapter' => 'openai', 'key' => 'sk-oa-12345678']));
        $this->assertNull($store->put('box', ['adapter' => 'compatible', 'base_url' => 'http://127.0.0.1:9/v1',
            'options' => ['reader_model' => 'qwen3.5:9b', 'planner_model' => 'qwen3.5:27b', 'rates' => ['input' => 0, 'output' => 0]]]));
        $both = [['connection' => 'openai', 'model' => ''], ['connection' => 'box', 'model' => '']];
        $store->saveRoles(['planner' => $both, 'reader' => $both]);
        $legacy = ['llm' => ['mode' => 'hosted', 'provider' => 'OpenAI', 'key' => 'sk-oa-12345678',
            'fallback' => ['enabled' => true, 'mode' => 'local', 'endpoint' => 'http://127.0.0.1:9', 'localModel' => 'qwen3.5:9b']]];
        foreach (['connections' => null, 'legacy' => $legacy] as $case => $settings) {
            if ($settings !== null) {
                $this->rmrf($this->tmp);
                mkdir($this->tmp, 0777, true);
                (new \App\Lib\Settings\SettingsStore($this->tmp))->save('default', $settings);
            }
            try {
                RunServiceProvider::resolve();
                $this->assertInstanceOf(\App\Lib\Harvester\Llm\TaphraLlm::class, RunServiceProvider::llm(), $case);
                $routing = \App\Lib\Settings\Routing::current();
                $this->assertNotNull($routing, $case);
                $this->assertSame(['openai', $case === 'legacy' ? 'local' : 'box'], array_column($routing->aiRole('reader'), 'connection'), "$case: the fallback after it");
                $this->assertSame(['gpt-6-luna', 'gpt-6.2-sol'], [\App\Lib\Harvester\Llm\Models::fast(), \App\Lib\Harvester\Llm\Models::strong()], $case);
                $this->assertSame(\App\Lib\Harvester\Llm\TaphraLlm::ROUTED, \Taphra\Ai\AiConfig::defaultProvider(), $case);
                $this->assertSame('sk-oa-12345678', $routing->connection('openai')?->key, "$case: the key the install saved (a worker reads it there too)");
                $this->assertFalse(getenv('ANTHROPIC_API_KEY'), $case);
            } finally {
                RunServiceProvider::reset();
                foreach (['SJ_CONN_OPENAI_KEY', 'SJ_CONN_BOX_KEY', 'SJ_CONN_LOCAL_KEY', 'SJ_SETTINGS_ENV'] as $n) { putenv($n); }
                \Taphra\Ai\AI::reset();
            }
            $this->assertNull(\App\Lib\Settings\Routing::current(), 'reset() takes the AI back');
        }
    }

    public function test_resolve_returns_singleton(): void
    {
        $a = RunServiceProvider::resolve();
        $b = RunServiceProvider::resolve();

        $this->assertSame($a, $b);
    }

    /**
     * When set() was called with an injected instance, resolve() returns that instance
     * regardless of what the env contains.
     */
    public function test_set_instance_is_returned_by_resolve(): void
    {
        $injected = RunServiceFactory::fileBacked($this->tmp);
        RunServiceProvider::set($injected);

        // Even if a key were present, the injected instance must win
        putenv('ANTHROPIC_API_KEY=fake-key-should-not-be-used');

        $resolved = RunServiceProvider::resolve();

        $this->assertSame($injected, $resolved);
    }

    /**
     * reset() clears the singleton so the next resolve() builds a fresh instance.
     */
    public function test_reset_clears_singleton(): void
    {
        $first = RunServiceProvider::resolve();
        RunServiceProvider::reset();
        $second = RunServiceProvider::resolve();

        $this->assertNotSame($first, $second);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rmrf($path) : unlink($path);
        }
        rmdir($dir);
    }
}
