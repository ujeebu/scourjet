<?php
namespace App\Test\Settings;

use App\Lib\Harvester\Llm\Models;
use App\Lib\Settings\{ProviderSetup, Routing, RoutingStore, SelfHostedBoot, SettingsStore};
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a self-hosted install can search with, from what its Settings saved and its environment: each shipped combination
 * of the AI (Anthropic, OpenAI, an OpenAI-compatible endpoint) with the pages (Ujeebu, the built-in fetcher) and the web
 * search (Ujeebu, Serper, none), as an install set up before connections saved it (the earlier Settings fields: Routing's
 * legacy reading) and as connections; what is missing in plain words; and the environment a process of it runs with
 * (SelfHostedBoot), a worker it starts reading the same Settings again.
 */
final class ProviderSetupTest extends TestCase
{
    private const ENV = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_BASE_URL', 'UJEEBU_PROD_KEY', 'SERPER_API_KEY', 'SCOURJET_BUILTIN_FETCHER',
        'SJ_SETTINGS_ENV', 'SJ_CONN_SERPER_KEY', 'SJ_CONN_UJEEBU_KEY'];

    private ?string $dir = null;

    protected function tearDown(): void
    {
        foreach (self::ENV as $n) { putenv($n); }
        SelfHostedBoot::use(null);
        if ($this->dir !== null) { TestDir::remove($this->dir, 'sj_setup_'); }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string, 3: ?string}> */
    public static function combinations(): array
    {
        $anthropic = ['provider' => 'Anthropic', 'key' => 'sk-ant-1234567'];
        $openai = ['provider' => 'OpenAI', 'key' => 'sk-oa-1234567'];
        $local = ['mode' => 'local', 'endpoint' => 'http://gpu.lan:11434', 'localModel' => 'qwen3.5:9b'];
        return [
            'Anthropic + Ujeebu' => [['llm' => $anthropic, 'providers' => ['ujeebu' => 'ujb-1234567']], 'anthropic', 'ujeebu', 'ujeebu'],
            'OpenAI + Serper + built-in fetcher' => [['llm' => $openai, 'providers' => ['serper' => 'srp-1234567'], 'fetch' => ['builtin' => true]], 'openai', 'builtin', 'serper'],
            'local + Serper + built-in fetcher' => [['llm' => $local, 'providers' => ['serper' => 'srp-1234567'], 'fetch' => ['builtin' => true]], 'compatible', 'builtin', 'serper'],
            'local + built-in fetcher, no search' => [['llm' => $local, 'fetch' => ['builtin' => true]], 'compatible', 'builtin', null],
            'OpenAI + Ujeebu' => [['llm' => $openai, 'providers' => ['ujeebu' => 'ujb-1234567']], 'openai', 'ujeebu', 'ujeebu'],
            'Anthropic + built-in fetcher, no search' => [['llm' => $anthropic, 'fetch' => ['builtin' => true]], 'anthropic', 'builtin', null],
            'connections: a gateway + Serper + built-in fetcher' => [['connections' => [
                'router' => ['adapter' => 'compatible', 'base_url' => 'https://openrouter.ai/api/v1', 'key' => 'or-1234567', 'options' => ['reader_model' => 'deepseek/deepseek-v3']],
                'serper' => ['adapter' => 'serper', 'key' => 'srp-1234567'], 'fetcher' => ['adapter' => 'builtin']]], 'compatible', 'builtin', 'serper'],
        ];
    }

    #[DataProvider('combinations')]
    public function test_each_shipped_combination_can_search(array $settings, string $ai, string $pages, ?string $search): void
    {
        $s = ProviderSetup::of($settings, []);
        $this->assertTrue($s->readyToSearch(), implode(' ', $s->missing()));
        $reader = $s->routing()->attempts('reader')[0][0] ?? null;
        $this->assertSame([$ai, $pages, $search], [$reader?->adapter, $s->pageProvider(), $s->searchProvider()]);
        $this->assertSame($search === null ? [ProviderSetup::NO_SEARCH] : [], $s->notes(), 'without a search provider, the note says what a search then does');
    }

    public function test_what_is_missing_is_said_in_plain_words(): void
    {
        $this->assertSame(['ai' => ProviderSetup::NEEDS_AI, 'pages' => ProviderSetup::NEEDS_PAGES], ProviderSetup::of([], [])->missing());
        $this->assertSame(['pages' => ProviderSetup::NEEDS_PAGES], ProviderSetup::of(['llm' => ['mode' => 'local'], 'providers' => ['serper' => 'srp-1234567']], [])->missing(),
            'search alone reads no page');
        $this->assertSame(['ai' => ProviderSetup::NEEDS_AI], ProviderSetup::of(['llm' => ['provider' => 'OpenAI'], 'providers' => ['ujeebu' => 'u1234567']], [])->missing(),
            'OpenAI chosen with no key');
    }

    public function test_the_environment_is_the_fallback_and_settings_win(): void
    {
        $env = ['OPENAI_API_KEY' => 'sk-oa-env', 'SERPER_API_KEY' => 'srp-env', 'SCOURJET_BUILTIN_FETCHER' => '1'];
        $s = ProviderSetup::of([], $env);
        $this->assertSame(['openai', 'builtin', 'serper'], [$s->routing()->attempts('reader')[0][0]->adapter, $s->pageProvider(), $s->searchProvider()]);
        $this->assertSame('sk-oa-env', $s->routing()->connection('openai')?->key);
        // Settings turned the fetcher off over an environment that turns it on.
        $off = ProviderSetup::of(['fetch' => ['builtin' => false]], $env);
        $this->assertNull($off->pageProvider());
        $this->assertFalse($off->exports()['SCOURJET_BUILTIN_FETCHER'], 'unset where it is inherited');
    }

    public function test_a_process_boots_on_the_settings_and_a_child_reads_them_again(): void
    {
        $this->dir = TestDir::make('sj_setup_');
        $store = new SettingsStore($this->dir);
        $store->save('default', ['llm' => ['provider' => 'OpenAI', 'key' => 'sk-oa-saved', 'model' => 'gpt-6.1-terra'], 'providers' => ['serper' => 'srp-saved'],
            'fetch' => ['builtin' => true]]);
        $state = SelfHostedBoot::apply($this->dir);
        $this->assertTrue($state->readyToSearch());
        $this->assertSame(['srp-saved', '1'], [getenv('SJ_CONN_SERPER_KEY'), getenv('SCOURJET_BUILTIN_FETCHER')], 'the data connections\' keys and the fetcher\'s switch');
        $this->assertFalse(getenv('OPENAI_API_KEY'), 'an AI key stays in the settings file: a worker reads it there');
        $this->assertSame('SJ_CONN_SERPER_KEY,SCOURJET_BUILTIN_FETCHER', getenv('SJ_SETTINGS_ENV'), 'the names Settings gave');
        $this->assertSame(['openai', 'gpt-6.1-terra', 'gpt-6.2-sol'], [Routing::current()?->attempts('reader')[0][0]->adapter, Models::fast(), Models::strong()]);

        // The person removes the Serper connection: a worker started later (inheriting this environment) has none.
        (new RoutingStore($store))->remove('serper');
        $child = SelfHostedBoot::apply($this->dir);
        $this->assertNull($child->searchProvider());
        $this->assertFalse(getenv('SJ_CONN_SERPER_KEY'), 'the inherited value was Settings\', never the environment\'s');
        $this->assertSame('1', getenv('SCOURJET_BUILTIN_FETCHER'));
    }
}
