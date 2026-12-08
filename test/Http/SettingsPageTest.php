<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceProvider, RunServiceFactory};
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Controllers\SettingsController;
use App\Lib\Settings\{ProviderIcons, Routing, RoutingStore, SettingsStore};

class SettingsPageTest extends ScourjetHttpTestCase
{
    /** The provider keys an install reads from the environment when Settings hold none: none here, whatever ran before. */
    private const KEYS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_BASE_URL', 'UJEEBU_PROD_KEY', 'SERPER_API_KEY', 'SCOURJET_BUILTIN_FETCHER'];

    /** @var array<string, string|false> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $k) { $this->keys[$k] = getenv($k); putenv($k); }
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        // Point the settings store at the test's temp dir.
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);
    }

    protected function tearDown(): void
    {
        SettingsController::useModelTransport(null);
        putenv('SCOURJET_STORAGE');
        foreach ($this->keys as $k => $v) { putenv($v === false ? $k : $k . '=' . $v); }
        parent::tearDown();
    }

    public function test_settings_renders_tabs(): void
    {
        $this->get('/settings')->assertOk()
             ->assertSee('Settings')
             ->assertSee('Providers')
             ->assertSee('Routing')
             ->assertSee('AI limit')
             ->assertSee('Notifications');
    }

    public function test_settings_sections_sit_in_a_spaced_stack(): void
    {
        $this->get('/settings')->assertOk()->assertSee('id="sj-settings-form" class="sstack"');
        $this->get('/settings?tab=llm')->assertOk()->assertSee('id="sj-settings-form" class="sstack"');
    }

    /** The install's routing as saved now. */
    private function routing(): Routing
    {
        return Routing::forInstall($this->tmpDir, []);
    }

    public function test_a_connection_is_saved_its_key_never_shown_and_a_blank_key_keeps_it(): void
    {
        $secret = 'sk-ant-test-SECRET-7777';
        $this->post('/settings/connections', ['adapter' => 'anthropic', 'id' => 'claude', 'key' => $secret])->assertRedirect();
        $this->assertSame($secret, $this->routing()->connection('claude')?->key);
        $this->get('/settings?tab=providers')->assertOk()->assertDontSee($secret)->assertSee('sk-a…7777')->assertSee('Check (free)');
        $this->post('/settings/connections', ['adapter' => 'anthropic', 'id' => 'claude', 'label' => 'Team Claude', 'key' => ''])->assertRedirect();
        $this->assertSame([$secret, 'Team Claude'], [$this->routing()->connection('claude')?->key, $this->routing()->connection('claude')?->label]);
    }

    public function test_openai_with_a_model_for_one_role_and_the_default_for_the_other(): void
    {
        $this->post('/settings/connections', ['adapter' => 'openai', 'key' => 'sk-openai-123456', 'reader_model' => 'gpt-6.1-terra', 'planner_model' => ''])->assertRedirect();
        $r = $this->routing();
        $this->assertSame(['gpt-6.1-terra', 'gpt-6.2-sol'], [$r->readerModel(), $r->plannerModel()], 'an empty role is the provider\'s default');
        $this->assertSame([], $r->missing()['ai'] ?? [], 'OpenAI alone is an AI');
    }

    public function test_a_model_of_another_providers_family_is_refused(): void
    {
        $this->post('/settings/connections', ['adapter' => 'openai', 'reader_model' => 'claude-haiku-5-5', 'key' => 'sk-openai-123456'])
             ->assertOk()
             ->assertSee('That is not an OpenAI model. Leave it empty for its default (gpt-6-luna).');
        $this->assertSame([], $this->routing()->connections(), 'nothing saved');
    }

    public function test_an_openai_compatible_endpoint_needs_its_model_and_takes_its_rates_and_json_mode(): void
    {
        $this->post('/settings/connections', ['adapter' => 'compatible', 'id' => 'box', 'base_url' => 'http://localhost:11434/v1'])
             ->assertOk()->assertSee('Name the model that reads the pages');
        $this->post('/settings/connections', ['adapter' => 'compatible', 'id' => 'box', 'base_url' => 'http://localhost:11434/v1', 'reader_model' => 'qwen3.5:9b',
            'rate_in' => 'x', 'rate_out' => '1'])->assertOk()->assertSee('Give both rates in dollars per million tokens');
        $this->post('/settings/connections', ['adapter' => 'compatible', 'id' => 'router', 'base_url' => 'https://openrouter.ai/api/v1', 'key' => 'or-key-1234567',
            'reader_model' => 'deepseek/deepseek-v3', 'rate_in' => '0.15', 'rate_out' => '0.60', 'json' => 'object'])->assertRedirect();
        $c = $this->routing()->connection('router');
        $this->assertSame([[0.15, 0.6], 'object', 'deepseek/deepseek-v3', false], [$c?->rates(), $c?->jsonMode(), $c?->options['planner_model'] ?? null, $c?->isLocal()]);
        $this->post('/settings/connections', ['adapter' => 'compatible', 'id' => 'box', 'base_url' => 'http://localhost:11434/v1', 'reader_model' => 'qwen3.5:9b'])->assertRedirect();
        $this->assertNull($this->routing()->connection('box')?->rates(), 'no rates given: unknown, not 0');
        $this->post('/settings/connections', ['adapter' => 'compatible', 'id' => 'env', 'base_url' => 'https://api.groq.com/openai/v1', 'key_env' => 'SJ_DB_PASSWORD',
            'reader_model' => 'llama-4'])->assertOk()->assertSee('ends in _KEY or _TOKEN');
    }

    public function test_a_ujeebu_or_serper_key_from_the_onboarding_box_saves_a_connection(): void
    {
        $this->post('/settings/providers', ['ujeebu' => 'UJ-KEY-123'])->assertRedirect();
        $this->post('/settings/providers', ['provider' => 'serper', 'key' => 'serper-key-12345'])->assertRedirect();
        $this->assertSame(['UJ-KEY-123', 'serper-key-12345'], [$this->routing()->connection('ujeebu')?->key, $this->routing()->connection('serper')?->key]);
    }

    public function test_providers_tab_offers_the_shipped_providers_and_no_dead_option(): void
    {
        $html = $this->get('/settings?tab=providers')->assertOk()
             ->assertSee('Ujeebu')->assertSee('Serper')->assertSee('Built-in fetcher')->assertSee('Anthropic')->assertSee('OpenAI-compatible endpoint')
             ->assertSee('runs no JavaScript')
             ->assertDontSee('Coming in 1.1')
             ->getBody();
        foreach (['serpapi' => 'SerpApi', 'scrapingbee' => 'ScrapingBee', 'zenrows' => 'ZenRows', 'zyte' => 'Zyte API', 'scraperapi' => 'ScraperAPI', 'firecrawl' => 'Firecrawl',
                  'brightdata' => 'Bright Data'] as $a => $label) {
            $this->assertStringContainsString('<option value="' . $a . '">' . $label . ' · ', $html, $label);
        }
        $this->assertStringNotContainsString('<option value="brave"', $html);
        $this->assertStringContainsString('<input name="zone" value="" placeholder="web_unlocker1"', $html, 'Bright Data\'s zones, its default names shown');
        $this->assertStringContainsString('<input name="serp_zone" value="" placeholder="serp_api1"', $html);
        $this->assertStringContainsString('<option value="http://localhost:11434/v1">Ollama</option>', $html, 'the endpoint presets');
    }

    public function test_a_bright_data_connection_keeps_its_zones_and_a_pass_sends_its_requests_to_them(): void
    {
        $this->post('/settings/connections', ['adapter' => 'brightdata', 'id' => 'brightdata', 'key_env' => 'BRD_TOKEN', 'zone' => 'unlocker_eu', 'serp_zone' => ''])->assertRedirect();
        $c = $this->routing()->connection('brightdata');
        $this->assertSame(['BRD_TOKEN', ['zone' => 'unlocker_eu']], [$c?->keyEnv, $c?->options]);
        $inst = $this->routing()->catalog()->instance('brightdata');
        $this->assertSame(['brightdata', 'https://api.brightdata.com', ['zone' => 'unlocker_eu', 'serp_zone' => 'serp_api1'], 1.5],
            [$inst->type, $inst->baseUri, $inst->options, $inst->costRate], 'its own Web Unlocker zone, the default SERP zone, providers.yml\'s rate');
        $this->post('/settings/connections', ['adapter' => 'brightdata', 'id' => 'brightdata', 'key' => 'brd-key-1234567', 'zone' => 'not a zone!'])->assertOk()
            ->assertSee('Name the zone as Bright Data shows it');
        $this->assertSame(['zone' => 'unlocker_eu'], $this->routing()->connection('brightdata')?->options, 'nothing saved');
    }

    public function test_each_connection_and_the_provider_choice_show_the_providers_icon_beside_its_name(): void
    {
        $store = new RoutingStore(new SettingsStore($this->tmpDir));
        $store->put('ujeebu', ['adapter' => 'ujeebu', 'key' => 'uj-key-12345']);
        $store->put('fetcher', ['adapter' => 'builtin']);
        $store->put('router', ['adapter' => 'compatible', 'base_url' => 'https://openrouter.ai/api/v1', 'key' => 'or-key-1234567', 'options' => ['reader_model' => 'qwen/qwen3']]);
        $html = $this->get('/settings?tab=providers')->assertOk()->getBody();

        // A row each: the provider's icon in its square, its name written beside it; an endpoint at a preset's address shows that brand.
        preg_match_all('~<div class="logo-sq[^"]*">(.*?)</div>\s*<div class="mn">\s*<div><b>([^<]+)</b>~s', $html, $rows, PREG_SET_ORDER);
        $this->assertSame(['Ujeebu', 'Built-in fetcher', 'OpenAI-compatible endpoint'], array_column($rows, 2));
        $this->assertSame([ProviderIcons::svg('ujeebu', '', 18), ProviderIcons::svg('builtin', '', 18), ProviderIcons::preset('OpenRouter', 18)], array_column($rows, 1));

        // The provider choice: the chosen provider's icon beside the select (one per provider, the others hidden until chosen).
        $this->assertSame(1, preg_match('~<span class="pick-ic">(.*?)</span>\s*<select name="adapter"~s', $html, $pick));
        preg_match_all('~<span data-for="([a-z]+)"( hidden)?>(<svg .*?</svg>)</span>~s', $pick[1], $icons, PREG_SET_ORDER);
        $this->assertSame(\App\Lib\Settings\Adapters::names(), array_column($icons, 1));
        $this->assertSame(['ujeebu'], array_column(array_filter($icons, static fn(array $i): bool => $i[2] === ''), 1), 'only the chosen one shows');
        foreach ($icons as $i) { $this->assertSame(ProviderIcons::svg($i[1]), $i[3]); }
    }

    public function test_routing_shows_the_chosen_connections_icon_beside_each_choice_and_in_served_by(): void
    {
        $store = new RoutingStore(new SettingsStore($this->tmpDir));
        $store->put('fetcher', ['adapter' => 'builtin']);
        $store->put('claude', ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']);
        $html = $this->get('/settings?tab=routing')->assertOk()->getBody();

        $page = substr($html, (int) strpos($html, 'id="role-page"'));
        $this->assertSame(1, preg_match('~<span class="n">1</span>\s*<span class="pick-ic"><span data-conn="fetcher">(<svg .*?</svg>)</span></span>~s', $page, $m), 'the first choice: the fetcher, its icon shown');
        $this->assertSame(ProviderIcons::svg('builtin'), $m[1]);
        $this->assertSame(1, preg_match('~<span class="n">2</span>\s*<span class="pick-ic"><span data-conn="fetcher" hidden>~', $page), 'the second choice: none, no icon shown');

        // No connection can search the web: the providers that can, each with its icon before its name.
        $serp = substr($html, $at = (int) strpos($html, 'id="role-serp"'), (int) strpos($html, '</fieldset>', $at) - $at);
        $served = implode(', ', array_map(static fn(string $a, string $label): string => '<span class="pname">' . ProviderIcons::svg($a) . $label . '</span>',
            ['ujeebu', 'serper', 'serpapi', 'scrapingbee', 'firecrawl', 'brightdata'], ['Ujeebu', 'Serper', 'SerpApi', 'ScrapingBee', 'Firecrawl', 'Bright Data']));
        $this->assertStringContainsString('Served by ' . $served . ': add a connection', $serp);
    }

    public function test_what_is_missing_and_the_gap_badges_in_plain_words(): void
    {
        $store = new RoutingStore(new SettingsStore($this->tmpDir));
        $store->put('serper', ['adapter' => 'serper', 'key' => 'serper-key-123']);
        $store->put('fetcher', ['adapter' => 'builtin']);
        $this->get('/settings?tab=providers')->assertOk()->assertSee('New searches cannot start yet')->assertSee('Choose the AI')
            ->assertSee('Jobs search unavailable')->assertSee('No JavaScript rendering')->assertSee('Crawl unavailable')
            ->assertSee('Check (uses one credit)')->assertDontSee('a way to read pages');
        $store->put('gpt', ['adapter' => 'openai', 'key' => 'sk-openai-123456']);
        $store->remove('fetcher');
        $this->get('/settings?tab=providers')->assertOk()->assertSee('a way to read pages')->assertDontSee('Choose the AI');
    }

    public function test_ujeebu_covers_every_role_without_a_gap(): void
    {
        $store = new RoutingStore(new SettingsStore($this->tmpDir));
        $store->put('ujeebu', ['adapter' => 'ujeebu', 'key' => 'uj-key-12345']);
        $store->put('claude', ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']);
        $this->get('/settings?tab=providers')->assertOk()->assertDontSee('cannot start yet')->assertDontSee('unavailable')->assertDontSee('No JavaScript rendering');
    }

    public function test_the_roles_are_saved_in_order_each_offering_only_what_can_hold_it(): void
    {
        $store = new RoutingStore(new SettingsStore($this->tmpDir));
        $store->put('ujeebu', ['adapter' => 'ujeebu', 'key' => 'uj-key-12345']);
        $store->put('fetcher', ['adapter' => 'builtin']);
        $store->put('claude', ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']);
        $html = $this->get('/settings?tab=routing')->assertOk()->assertSee('Web search')->assertSee('JavaScript pages')->assertSee('AI planner')->getBody();
        $js = substr($html, (int) strpos($html, 'id="role-js_page"'), 1500);
        $this->assertStringNotContainsString('value="fetcher"', substr($js, 0, (int) strpos($js, '</fieldset>')), 'the built-in fetcher is not offered for JavaScript pages');

        $this->post('/settings/roles', ['roles' => ['page' => ['fetcher', 'ujeebu', ''], 'js_page' => ['fetcher', 'ujeebu'], 'crawl' => [''], 'serp' => ['ujeebu'],
            'planner' => ['claude'], 'reader' => ['claude']], 'models' => ['planner' => [''], 'reader' => ['claude-haiku-4-5']]])->assertRedirect();
        $r = $this->routing();
        $this->assertSame([['fetcher', 'ujeebu'], ['ujeebu'], []], [$r->role('page'), $r->role('js_page'), $r->role('crawl')]);
        $this->assertSame(['claude-sonnet-5-5', 'claude-haiku-4-5'], [$r->plannerModel(), $r->readerModel()]);
        $this->get('/settings?tab=routing')->assertOk()->assertSee('Crawl unavailable: a site is read page by page.');
        $this->post('/settings/connections/remove', ['id' => 'fetcher'])->assertRedirect();
        $this->assertSame(['ujeebu'], $this->routing()->role('page'), 'removed from every role');
    }

    public function test_the_model_fields_suggest_the_kept_lists_without_calling_a_provider(): void
    {
        $t = $this->modelTransport();
        (new RoutingStore(new SettingsStore($this->tmpDir)))->put('claude', ['adapter' => 'anthropic', 'key' => 'sk-ant-1234567']);
        $html = $this->get('/settings?tab=routing')->assertOk()->getBody();
        $this->assertStringContainsString('list="sj-models"', $html);
        $this->assertStringContainsString('<option value="claude-sonnet-4-6"></option>', $html, 'the built-in list');
        $this->get('/settings?tab=providers')->assertOk()->assertSee('list="sj-conn-models"', false);
        $this->assertSame([], $t->urls, 'opening Settings never waits on a provider');
    }

    public function test_the_ai_limit_is_saved(): void
    {
        $this->get('/settings?tab=llm')->assertOk()->assertSee('Monthly AI limit')->assertSee('capped by tokens');
        $this->post('/settings/llm', ['budget_monthly_usd' => '25'])->assertRedirect();
        $this->assertSame(25, (new SettingsStore($this->tmpDir))->get('default')['llm']['budget_monthly_usd']);
        $this->post('/settings/llm', ['budget_monthly_usd' => '-3'])->assertOk()->assertSee('Give an amount in dollars, like 10 or 2.50. 0 means no limit.');
    }

    public function test_the_ai_limit_takes_dollars_and_cents(): void
    {
        // A self-hosted install's limit was whole dollars only: $2.35 could not be set.
        $this->get('/settings?tab=llm')->assertOk()->assertSee('name="budget_monthly_usd" min="0" step="0.01" inputmode="decimal"');
        $this->post('/settings/llm', ['budget_monthly_usd' => '2.35'])->assertRedirect();
        $this->assertSame(2.35, (new SettingsStore($this->tmpDir))->get('default')['llm']['budget_monthly_usd']);
        $this->get('/settings?tab=llm')->assertOk()->assertSee('value="2.35"');
        $this->post('/settings/llm', ['budget_monthly_usd' => '2.5'])->assertRedirect();
        $this->get('/settings?tab=llm')->assertOk()->assertSee('value="2.50"');
        foreach (['2.355', 'ten', '1e3', '100001'] as $bad) {
            $this->post('/settings/llm', ['budget_monthly_usd' => $bad])->assertOk()->assertSee('Give an amount in dollars, like 10 or 2.50.');
            $this->assertSame(2.5, (new SettingsStore($this->tmpDir))->get('default')['llm']['budget_monthly_usd'], $bad . ': refused, the limit kept');
        }
    }

    public function test_badge_shows_community(): void
    {
        $this->get('/settings')->assertOk()->assertSee('Community');
    }

    // ── validation ─────────────────────────────────────────────────────────────

    public function test_invalid_notification_email_rerenders_with_error_and_does_not_save(): void
    {
        $this->post('/settings/notifications', ['email' => 'not-an-email', 'webhook' => ''])
             ->assertOk()                       // re-render, NOT a redirect
             ->assertSee('valid email address');
        // Nothing persisted on a validation failure.
        $stored = (new SettingsStore($this->tmpDir))->get('default');
        $this->assertSame('', $stored['notifications']['email'] ?? '');
    }

    public function test_provider_rejects_garbage_key(): void
    {
        $this->post('/settings/providers', ['ujeebu' => 'no spaces allowed'])
             ->assertOk()
             ->assertSee('does not look like a valid');
    }

    public function test_notification_email_persists_and_prepopulates(): void
    {
        // Community has no account email — the notification email is the contact
        // of record: it persists and prepopulates the field on the next visit.
        $this->post('/settings/notifications', ['email' => 'me@example.com'])->assertRedirect();
        $this->assertSame('me@example.com', (new SettingsStore($this->tmpDir))->get('default')['notifications']['email']);
        $this->get('/settings?tab=notifications')->assertOk()->assertSee('me@example.com');
    }

    public function test_email_channel_requires_an_address(): void
    {
        // Routing an event to email with no address on file prompts for one.
        $this->post('/settings/notifications', ['events' => ['run_complete' => ['email' => '1']], 'email' => ''])
             ->assertOk()
             ->assertSee('email address to receive email alerts');
    }

    // ── Email delivery (SMTP) ────────────────────────────────────────────────────

    public function test_email_delivery_saves_and_reloads_without_exposing_the_password(): void
    {
        $secret = 'smtp-SECRET-pw-4242';
        $this->get('/settings?tab=notifications')->assertOk()
             ->assertSee('Email delivery')->assertSee('name="host"')->assertSee('Send test email');

        $this->post('/settings/mail', [
            'host' => 'smtp.example.test', 'port' => '465', 'secure' => 'ssl', 'user' => 'alerts@example.test',
            'pass' => $secret, 'from_name' => 'Scour Alerts', 'from' => 'alerts@example.test',
        ])->assertRedirect();

        $mail = (new SettingsStore($this->tmpDir))->get('default')['mail'];
        $this->assertSame(['smtp.example.test', '465', 'ssl', 'alerts@example.test', $secret, 'Scour Alerts', 'alerts@example.test'],
            [$mail['host'], $mail['port'], $mail['secure'], $mail['user'], $mail['pass'], $mail['from_name'], $mail['from']],
            'kept in the settings store, beside the API keys');

        $page = $this->get('/settings?tab=notifications')->assertOk()->getBody();
        $this->assertStringNotContainsString($secret, $page, 'the password is never rendered back');
        $this->assertStringContainsString('value="smtp.example.test"', $page);
        $this->assertMatchesRegularExpression('#<option value="ssl" selected>TLS</option>#', $page);
        $this->assertMatchesRegularExpression('#<summary><span class="st done">Saved</span> <span class="textbtn">Replace</span></summary>\s*<input name="pass" type="password"#', $page);

        // Saving again with the password left blank keeps it; typing one replaces it.
        $this->post('/settings/mail', ['host' => 'smtp2.example.test', 'port' => '587', 'secure' => 'starttls', 'pass' => ''])->assertRedirect();
        $this->assertSame($secret, (new SettingsStore($this->tmpDir))->get('default')['mail']['pass']);
        $this->assertSame('smtp2.example.test', (new SettingsStore($this->tmpDir))->get('default')['mail']['host']);
    }

    public function test_email_delivery_validation_errors_do_not_echo_the_password(): void
    {
        $body = $this->post('/settings/mail', ['host' => 'smtp.example.test', 'port' => 'abc', 'from' => 'nope', 'pass' => 'pw-ECHO-check'])
            ->assertOk()->getBody();
        $this->assertStringContainsString('Enter a port number', $body);
        $this->assertStringContainsString('Enter a valid email address', $body);
        $this->assertStringNotContainsString('pw-ECHO-check', $body);
        $this->assertArrayNotHasKey('mail', json_decode((string) @file_get_contents($this->tmpDir . '/settings/default.json'), true) ?? []);
    }

    public function test_a_failed_test_send_shows_a_red_error(): void
    {
        // Loopback port 1 refuses at once: a real SMTP failure, no network.
        $log = ini_set('error_log', '/dev/null');
        try {
            $body = $this->post('/settings/mail/test', ['host' => '127.0.0.1', 'port' => '1', 'secure' => 'none', 'pass' => 'pw-NOT-SHOWN', 'test_to' => 'me@example.test'])
                ->assertOk()->getBody();
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertMatchesRegularExpression('#<p class="msg err" role="alert">The test email didn&\#039;t go out: [^<]+</p>#', $body);
        $this->assertStringNotContainsString('pw-NOT-SHOWN', $body);
    }

    public function test_a_test_send_needs_somewhere_to_go(): void
    {
        $this->post('/settings/mail/test', ['host' => 'smtp.example.test'])->assertOk()
             ->assertSee('Type an address to send the test to');
        $this->post('/settings/mail/test', ['host' => 'smtp.example.test', 'test_to' => 'nope'])->assertOk()
             ->assertSee('Enter a valid email address');
    }

    public function test_notification_routing_has_a_decision_row_and_no_in_app_column(): void
    {
        $body = $this->get('/settings?tab=notifications')->assertOk()->getBody();
        $this->assertStringContainsString('name="events[needs_decision][email]" value="1" checked', $body, 'emailed by default');
        $this->assertStringNotContainsString('[inapp]', $body);
        $this->assertStringContainsString('Every event also shows in the bell', $body);
    }

    // ── HTMX (AJAX) path ─────────────────────────────────────────────────────────

    public function test_htmx_save_returns_partial_not_full_page(): void
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            $resp = $this->post('/settings/connections', ['adapter' => 'anthropic', 'key' => 'sk-ant-xyz12345']);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
        $resp->assertOk()
             ->assertSee('sj-settings-form')   // the swappable partial
             ->assertDontSee('sj-sidebar');     // but NOT the full shell
        $this->assertSame('sk-ant-xyz12345', $this->routing()->connection('anthropic')?->key);
    }

    /** A model-list transport that records its calls and answers (or fails) as told. */
    private function modelTransport(?\Throwable $fail = null): HttpTransport
    {
        $t = new class($fail) implements HttpTransport {
            public array $urls = [];
            public function __construct(private ?\Throwable $fail) {}
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->urls[] = $url;
                if ($this->fail !== null) { throw $this->fail; }
                return new HttpResponse(200, json_encode(['data' => [['id' => 'claude-fresh-1'], ['id' => 'claude-fresh-2']]]));
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
        SettingsController::useModelTransport($t);
        return $t;
    }

    public function test_models_endpoint_refreshes_and_returns_the_fresh_options(): void
    {
        $t = $this->modelTransport();
        (new SettingsStore($this->tmpDir))->save('default', ['llm' => ['key' => 'sk-ant-test-1234']]);

        $body = $this->get('/settings/models?kind=hosted')->assertOk()->getBody();

        $this->assertStringContainsString('data-val="claude-fresh-1"', $body);
        $this->assertStringContainsString('data-val="claude-fresh-2"', $body);
        $this->assertStringContainsString('https://api.anthropic.com/v1/models', $t->urls[0]);
        $this->assertStringNotContainsString('<html', $body);
    }

    public function test_models_endpoint_falls_back_to_the_built_in_list_when_the_provider_fails(): void
    {
        $this->modelTransport(new \RuntimeException('timed out'));
        (new SettingsStore($this->tmpDir))->save('default', ['llm' => ['key' => 'sk-ant-test-1234']]);

        $logged = ini_set('error_log', '/dev/null');
        try {
            $body = $this->get('/settings/models?kind=hosted')->assertOk()->getBody();
        } finally {
            ini_set('error_log', (string) $logged);
        }

        $this->assertStringContainsString('data-val="claude-sonnet-4-6"', $body);
        $this->assertStringContainsString('data-val="gpt-6-luna"', $body);
    }

    public function test_a_key_field_is_masked_text_so_a_browser_fills_no_saved_sign_in_into_it(): void
    {
        $html = $this->get('/settings?tab=providers')->assertOk()->getBody();
        $this->assertSame(1, preg_match('~<input [^>]*name="key"[^>]*>~', $html, $key), 'the connection form\'s key');
        $this->assertStringContainsString('type="text" class="secret" autocomplete="off"', $key[0]);
        $this->assertStringNotContainsString('type="password"', $html, 'no password field: a password manager would fill the Name and the key with the sign-in');
    }
}
