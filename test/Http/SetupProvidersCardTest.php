<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\Settings\{ProviderIcons, RoutingStore, SettingsStore};

/**
 * A search's Setup tab, Providers (self-hosted): the install's routing, each role's connections in order, each with its
 * provider's icon before its name (an endpoint at a preset's address with that brand's); a role with none says none.
 */
class SetupProvidersCardTest extends ScourjetHttpTestCase
{
    /** The provider keys an install reads from the environment when Settings hold none: none here, whatever ran before. */
    private const KEYS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_BASE_URL', 'UJEEBU_PROD_KEY', 'SERPER_API_KEY', 'SCOURJET_BUILTIN_FETCHER'];

    /** @var array<string, string|false> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $k) { $this->keys[$k] = getenv($k); putenv($k); }
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        putenv('SCOURJET_STORAGE');
        foreach ($this->keys as $k => $v) { putenv($v === false ? $k : $k . '=' . $v); }
        parent::tearDown();
    }

    public function test_each_roles_connections_show_their_icons_before_their_names(): void
    {
        $store = new RoutingStore(new SettingsStore($this->tmpDir));
        $store->put('fetcher', ['adapter' => 'builtin']);
        $store->put('box', ['adapter' => 'compatible', 'label' => 'My box', 'base_url' => 'http://127.0.0.1:11434/v1', 'options' => ['reader_model' => 'qwen3.5:9b']]);
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);

        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $pane = $this->get('/datasets/' . $ds->id . '/details/setup')->assertOk()->getBody();
        $this->assertStringContainsString('<dt>Page reading</dt>' . "\n" . '      <dd><span class="pname">' . ProviderIcons::svg('builtin') . 'Built-in fetcher</span></dd>', $pane);
        $this->assertStringContainsString('<dt>AI reader</dt>' . "\n" . '      <dd><span class="pname">' . ProviderIcons::preset('Ollama') . 'My box</span></dd>', $pane, 'an endpoint at Ollama\'s address: Ollama\'s icon, its own name');
        $this->assertStringContainsString('<dt>Web search</dt>' . "\n" . '      <dd>none</dd>', $pane);
    }
}
