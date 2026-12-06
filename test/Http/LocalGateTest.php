<?php

namespace App\Test\Http;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\Local\{DemoSearch, KeyChecks, LocalConfig, Maintenance, SessionList, SetupState};
use App\Controllers\SetupController;
use App\Lib\Settings\{Routing, SettingsStore};
use Taphra\Testing\TestResponse;

/**
 * The self-hosted gate through the app's own pipeline: the order of its checks (Host, then Origin and CSRF on every write,
 * then the signed and listed session), setup until it is done and never again, sign-in and sign-out, exact trusted
 * proxies and the Secure cookie, fail-closed state, maintenance, and the keys step's free checks and "Later". That none of
 * it is reachable in the hosted edition is the overlay's test (hosted/test/Http/LocalGateHostedTest).
 */
class LocalGateTest extends ScourjetHttpTestCase
{
    private const HOST = 'localhost:8080';
    private const ORIGIN = 'http://localhost:8080';
    private const PASSWORD = 'correct horse battery';

    /** @var array<string,string> the browser's cookies */
    private array $jar = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['SCOURJET_LOCAL_GATE=1', 'SCOURJET_PORT=8080', 'SCOURJET_APP_KEY=' . str_repeat('k', 40), 'SCOURJET_TRUSTED_PROXIES=172.30.0.1',
            'SCOURJET_PUBLIC_URL', 'SCOURJET_ALLOWED_HOSTS', 'ANTHROPIC_API_KEY', 'UJEEBU_PROD_KEY'] as $e) { putenv($e); }
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_FOR']);
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        KeyChecks::useTransport(null);
    }

    protected function tearDown(): void
    {
        foreach (['SCOURJET_LOCAL_GATE', 'SCOURJET_PORT', 'SCOURJET_APP_KEY', 'SCOURJET_TRUSTED_PROXIES', 'SCOURJET_PUBLIC_URL', 'SCOURJET_EDITION'] as $e) { putenv($e); }
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTPS']);
        KeyChecks::useTransport(null);
        \App\Lib\Account\Edition::setConfig(null);
        parent::tearDown();
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /** A browser request: the Host, its cookies, and on a write the same-origin Origin, unless $headers say otherwise. */
    private function browse(string $method, string $path, array $body = [], array $headers = []): TestResponse
    {
        $headers += ['Host' => self::HOST];
        if ($method !== 'GET' && !array_key_exists('Origin', $headers)) { $headers['Origin'] = self::ORIGIN; }
        $headers = array_filter($headers, static fn($v) => $v !== null);
        if ($this->jar !== []) { $headers['Cookie'] = implode('; ', array_map(static fn($k, $v) => $k . '=' . $v, array_keys($this->jar), $this->jar)); }
        $r = $this->dispatch($method, $path, $body, $headers);
        foreach ($r->getPsr7Response()->getHeader('Set-Cookie') as $c) {
            if (preg_match('/^((?:__Host-)?sj_local)=([^;]*)/', $c, $m)) {
                if ($m[2] === 'deleted') { unset($this->jar[$m[1]]); } else { $this->jar[$m[1]] = $m[2]; }
            }
        }
        return $r;
    }

    private static function csrf(TestResponse $r): string
    {
        return preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $r->getBody(), $m) === 1 ? $m[1]
            : (preg_match('/<meta name="csrf-token" content="([a-f0-9]{64})"/', $r->getBody(), $m) === 1 ? $m[1] : '');
    }

    private static function cookieLine(TestResponse $r): string
    {
        foreach ($r->getPsr7Response()->getHeader('Set-Cookie') as $c) { if (str_contains($c, 'sj_local=')) { return $c; } }
        return '';
    }

    /** Runs setup through its screens with a fresh token and returns the admin's CSRF token. */
    private function setUpInstall(): string
    {
        $token = SetupState::app()->mint(\App\Lib\Clock::now());
        $t = self::csrf($this->browse('GET', '/setup')->assertOk());
        $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token])->assertRedirect('/setup');
        $page = $this->browse('GET', '/setup')->assertOk()->assertSee('Choose the admin password');
        $this->browse('POST', '/setup/password', ['_csrf' => self::csrf($page), 'password' => self::PASSWORD, 'password_again' => self::PASSWORD])
            ->assertRedirect('/first-run/keys');
        return self::csrf($this->browse('GET', '/first-run/keys')->assertOk());
    }

    private function fakeProviders(int $anthropic, int $ujeebu, string $echo = ''): void
    {
        KeyChecks::useTransport(new class ($anthropic, $ujeebu, $echo) implements HttpTransport {
            /** @var list<array{0:string,1:array<string,string>}> */
            public array $calls = [];
            public function __construct(private int $a, private int $u, private string $echo) {}
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->calls[] = [$url, $headers];
                if (str_contains($url, 'anthropic.com')) {
                    return new HttpResponse($this->a, $this->a === 200 ? '{"data":[{"id":"claude-x"}]}' : (string) json_encode(['error' => ['message' => 'invalid x-api-key ' . $this->echo]]));
                }
                if (str_contains($url, 'openai.com')) {
                    return new HttpResponse($this->a, '{"data":[{"id":"gpt-6-luna"},{"id":"gpt-6.2-sol"}]}');
                }
                if (str_ends_with($url, '/v1/models')) {
                    return new HttpResponse(200, '{"object":"list","data":[{"id":"qwen3.5:9b"}]}');
                }
                return new HttpResponse($this->u, $this->u === 200 ? '{"plan":"Starter","used":200,"quota":5000}' : '{"message":"nope"}');
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse
            {
                $this->calls[] = [$url, $headers];
                return str_contains($url, 'serper.dev') ? new HttpResponse($this->u, '{"organic":[]}') : new HttpResponse(500, '');
            }
        });
    }

    // ── off, and the Host check first ─────────────────────────────────────────

    public function test_dev_mode_without_the_switch_is_left_as_it_was(): void
    {
        putenv('SCOURJET_LOCAL_GATE');
        $this->get('/')->assertOk();
        $this->assertSame(404, $this->get('/setup')->getStatus(), 'no setup without the gate');
        $this->assertSame(404, $this->get('/login')->getStatus());
    }

    public function test_an_unknown_host_is_refused_before_anything_else(): void
    {
        foreach (['evil.com', 'localhost:8081', 'localhost.evil.com:8080', '127.0.0.1.nip.io:8080'] as $host) {
            $this->assertSame(400, $this->browse('GET', '/', [], ['Host' => $host])->getStatus(), $host);
            $this->assertSame(400, $this->browse('GET', '/health', [], ['Host' => $host])->getStatus(), 'health too: ' . $host);
            $this->assertSame(400, $this->browse('POST', '/setup/token', ['token' => 'x'], ['Host' => $host, 'Origin' => 'http://' . $host])->getStatus(),
                'a write with a wrong Host gets the Host answer, not the Origin one: ' . $host);
        }
        $this->assertSame(400, $this->browse('GET', '/', [], ['Host' => 'evil.com', 'X-Forwarded-Host' => self::HOST])->getStatus(), 'a forwarded Host is never read');
        $this->assertSame(302, $this->browse('GET', '/', [], ['Host' => '127.0.0.1:8080'])->getStatus());
        // The request built from the server's variables can carry one Host twice; two that differ are refused.
        $this->assertSame(302, $this->browse('GET', '/', [], ['Host' => [self::HOST, self::HOST]])->getStatus());
        $this->assertSame(400, $this->browse('GET', '/', [], ['Host' => [self::HOST, 'evil.com']])->getStatus());
    }

    // ── before setup ─────────────────────────────────────────────────────────

    public function test_a_fresh_install_sends_everything_to_setup_but_health_and_privacy(): void
    {
        $this->browse('GET', '/')->assertRedirect('/setup');
        $this->browse('GET', '/searches')->assertRedirect('/setup');
        $this->browse('GET', '/login')->assertRedirect('/setup');
        $this->assertSame('/setup', $this->browse('GET', '/searches', [], ['HX-Request' => 'true'])->getHeader('HX-Redirect'));
        $this->assertSame(401, $this->browse('GET', '/searches/palette.json')->getStatus());
        $this->browse('GET', '/health')->assertOk();
        $this->browse('GET', '/privacy')->assertOk()->assertSee('What leaves this machine')->assertSee('No telemetry')
            // What installing downloads, as the installer does it (QA A-10): the source archive, checked, built here.
            ->assertSee("downloads the release's source archive from GitHub and checks it against the checksum it carries, then builds the ScourJet image on this machine", false)
            ->assertDontSee('downloads only the ScourJet image');
        $setup = $this->browse('GET', '/setup')->assertOk()->assertSee('ScourJet needs three things')->assertSee('An AI:')->assertSee('A web search:')->assertSee('A page reader:')->assertSee('ScrapingBee');
        $this->assertSame('no-store', $setup->getHeader('Cache-Control'));
        $this->assertStringContainsString('/js/setup.js', $setup->getBody());
        $this->assertNotSame('', self::csrf($setup), 'a pre-sign-in cookie carries the form\'s token');
    }

    public function test_every_write_needs_the_origin_then_the_csrf_token(): void
    {
        $token = SetupState::app()->mint(\App\Lib\Clock::now());
        $t = self::csrf($this->browse('GET', '/setup'));
        // A wrong Origin is refused outright, the right token or not; so is a cross-site request with none.
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => 'http://evil.com'])->getStatus());
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => 'null', 'Sec-Fetch-Site' => 'cross-site'])->getStatus());
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => 'https://localhost:8080'])->getStatus(), 'the scheme counts');
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => 'http://evil.com', 'Sec-Fetch-Site' => 'same-origin'])->getStatus());
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => null, 'Sec-Fetch-Site' => 'same-site'])->getStatus());
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => null])->getStatus(), 'no Origin and no fetch metadata');
        // The right Origin without the token, or with another session's: refused.
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['token' => $token])->getStatus());
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => str_repeat('a', 64), 'token' => $token])->getStatus());
        $this->assertSame(SetupState::UNINITIALIZED, SetupState::app()->state(), 'nothing refused touched the token');
        $this->assertTrue(SetupState::app()->status(\App\Lib\Clock::now())['token']['tries_left'] === 5);
        // No Origin but same-origin fetch metadata, with the token: accepted.
        $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => $token], ['Origin' => null, 'Sec-Fetch-Site' => 'same-origin'])->assertRedirect('/setup');
        $this->assertSame(SetupState::IN_PROGRESS, SetupState::app()->state());
    }

    // ── the setup flow ───────────────────────────────────────────────────────

    public function test_setup_runs_once_and_then_is_gone_for_good(): void
    {
        $token = SetupState::app()->mint(\App\Lib\Clock::now());
        $t = self::csrf($this->browse('GET', '/setup'));
        $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => 'https://x/setup#t=' . $token])->assertRedirect('/setup');   // the whole link pasted
        $cookie = self::cookieLine($this->browse('GET', '/setup'));
        $page = $this->browse('GET', '/setup')->assertOk()->assertSee('Step 1 of 3');
        $this->assertSame('', $cookie, 'the setup session already has its cookie');
        $t2 = self::csrf($page);
        $this->assertNotSame($t, $t2, 'the setup session has its own token');

        // Another browser with the same link: the code is used.
        $mine = $this->jar;
        $this->jar = [];
        $other = self::csrf($this->browse('GET', '/setup'));
        $this->assertStringEndsWith('/setup?e=none', $this->browse('POST', '/setup/token', ['_csrf' => $other, 'token' => $token])->getHeader('Location'));
        $this->assertSame(302, $this->browse('GET', '/')->getStatus());
        $this->jar = $mine;

        $this->browse('POST', '/setup/password', ['_csrf' => $t2, 'password' => 'short', 'password_again' => 'short'])->assertStatus(422)->assertSee('12 characters or more');
        $this->browse('POST', '/setup/password', ['_csrf' => $t2, 'password' => self::PASSWORD, 'password_again' => self::PASSWORD . 'x'])->assertStatus(422)->assertSee('not the same');
        $done = $this->browse('POST', '/setup/password', ['_csrf' => $t2, 'password' => self::PASSWORD, 'password_again' => self::PASSWORD]);
        $done->assertRedirect('/first-run/keys');
        $line = self::cookieLine($done);
        $this->assertMatchesRegularExpression('/^sj_local=[A-Za-z0-9_.-]+; Max-Age=1209600; Path=\/; HttpOnly; SameSite=Strict$/', $line, 'loopback http: no Secure, no Domain, 14 days');
        $this->assertSame(SetupState::INITIALIZED, SetupState::app()->state());
        $this->assertNotSame('', DemoSearch::app()->datasetId(), 'the demo is imported once setup is done');

        // Signed in; setup is not found, ever again, for this browser or any other.
        $admin = self::csrf($this->browse('GET', '/')->assertOk());
        $this->assertSame(404, $this->browse('GET', '/setup')->getStatus());
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t2, 'token' => $token])->getStatus(), 'the setup session\'s token is spent');
        $this->assertSame(404, $this->browse('POST', '/setup/token', ['_csrf' => $admin, 'token' => $token])->getStatus());
        $this->assertSame(404, $this->browse('POST', '/setup/password', ['_csrf' => $admin, 'password' => 'another password!', 'password_again' => 'another password!'])->getStatus());
        $this->jar = [];
        $this->assertSame(404, $this->browse('GET', '/setup')->getStatus());
        $this->browse('GET', '/')->assertRedirect('/login');
        try {
            SetupState::app()->mint(\App\Lib\Clock::now());
            $this->fail('a token after setup');
        } catch (\App\Lib\Local\SetupClosed) {
        }
    }

    public function test_the_keys_step_saves_privately_checks_and_later_keeps_searches_off(): void
    {
        $t = $this->setUpInstall();
        $keys = $this->browse('GET', '/first-run/keys')->assertOk();
        $keys->assertSee('Your searches\' text, queries, page addresses and page text go to these providers')
            ->assertSee('not a cap at your AI provider: set one there too')->assertSee('Get a free Ujeebu key')->assertSee('value="10"')
            ->assertSee('Recommended: Ujeebu and Anthropic')->assertSee('Choose providers')
            ->assertSee('Anthropic')->assertSee('OpenAI')->assertSee('An OpenAI-compatible endpoint')->assertSee('Serper (web, maps and news)')
            ->assertSee('The built-in fetcher (free)')->assertSee('robots.txt')->assertSee('Check (uses one credit)')->assertSee('Check (free)')
            ->assertSee('<option value="http://localhost:11434/v1">Ollama</option>', false)
            ->assertSee('ScraperAPI')->assertSee('ScrapingBee')->assertDontSee('Coming in 1.1');
        // Each provider's key link reads right whatever the name's first letter ("a key from Anthropic", never "a Anthropic key").
        $keys->assertSee('Get a key from Anthropic')->assertSee('Get a key from OpenAI')->assertDontSee('Get a Anthropic')->assertDontSee('Get a OpenAI');

        // Later: the finish step offers the demo, and new searches are off with the link to the keys.
        $finish = $this->browse('GET', '/first-run/finish')->assertOk();
        $finish->assertSee('Open the demo')->assertSee('/datasets/' . DemoSearch::app()->datasetId())
            ->assertSee('Planning spends a little AI before the plan card; passes spend nothing until Proceed.')
            ->assertSee('New searches start once you choose the AI and add a way to read pages.');
        $this->browse('GET', '/')->assertOk()->assertSee('New searches start once you choose the AI and add a way to read pages.')->assertSee('href="/first-run/keys"');
        $refused = $this->browse('POST', '/searches', ['_csrf' => $t, 'prompt' => 'Dentists in Casablanca']);
        $this->assertStringStartsWith('/?error=keys_missing', $refused->getHeader('Location'));
        $this->assertCount(1, glob($this->tmpDir . '/datasets/*.json'), 'nothing but the demo was made');

        // The checks, on click, with the typed key; the key never comes back. All free but Serper's, which says so.
        $key = 'sk-ant-api03-' . str_repeat('Z', 40);
        $this->fakeProviders(401, 200, $key);
        $bad = $this->browse('POST', '/first-run/check/anthropic', ['_csrf' => $t, 'anthropic' => $key], ['HX-Request' => 'true'])->assertOk();
        $bad->assertSee('Anthropic refused this key');
        $this->assertStringNotContainsString($key, $bad->getBody());
        $this->assertStringNotContainsString('ZZZZZZZZZZZZ', $bad->getBody(), 'not even a part of it');
        $this->browse('POST', '/first-run/check/ujeebu', ['_csrf' => $t, 'ujeebu' => 'ujb-key-12345678'], ['HX-Request' => 'true'])->assertOk()
            ->assertSee('Ujeebu accepts this key: 4,800 credits left.');
        $this->fakeProviders(429, 429);
        $this->browse('POST', '/first-run/check/anthropic', ['_csrf' => $t, 'anthropic' => $key], ['HX-Request' => 'true'])->assertSee('rate limit');
        $this->fakeProviders(200, 200);
        $this->browse('POST', '/first-run/check/openai', ['_csrf' => $t, 'openai' => 'sk-proj-12345678'], ['HX-Request' => 'true'])->assertOk()
            ->assertSee('OpenAI accepts this key.');
        $this->browse('POST', '/first-run/check/serper', ['_csrf' => $t, 'serper' => 'srp-12345678'], ['HX-Request' => 'true'])->assertOk()
            ->assertSee('Serper accepts this key (the check used one search credit).');
        foreach (['serpapi' => 'SerpApi', 'scrapingbee' => 'ScrapingBee', 'zenrows' => 'ZenRows', 'scraperapi' => 'ScraperAPI', 'firecrawl' => 'Firecrawl', 'brightdata' => 'Bright Data'] as $id => $name) {
            $this->browse('POST', '/first-run/check/' . $id, ['_csrf' => $t, $id => 'key-12345678'], ['HX-Request' => 'true'])->assertOk()->assertSee($name . ' accepts this key.');
        }
        $this->browse('POST', '/first-run/check/compatible', ['_csrf' => $t, 'endpoint' => 'http://127.0.0.1:11434/v1', 'reader_model' => 'qwen3.5:9b'], ['HX-Request' => 'true'])
            ->assertOk()->assertSee('The endpoint answers and has qwen3.5:9b.');
        $this->browse('POST', '/first-run/check/compatible', ['_csrf' => $t, 'endpoint' => 'http://127.0.0.1:11434/v1', 'reader_model' => 'llama9'], ['HX-Request' => 'true'])
            ->assertOk()->assertSee('does not list llama9. Pull or enable it there (Ollama: ollama pull llama9)');
        $this->assertSame(404, $this->browse('POST', '/first-run/check/brave', ['_csrf' => $t])->getStatus(), 'a provider ScourJet does not ship has no check');

        // Recommended, saved: mode 600, never shown back; new searches can start, every data role on Ujeebu, the AI on Anthropic.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'recommended', 'anthropic' => $key, 'ujeebu' => 'ujb-key-12345678', 'ai_limit' => '25'])
            ->assertRedirect('/first-run/finish');
        $file = $this->tmpDir . '/settings/default.json';
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0700, fileperms($this->tmpDir . '/settings') & 0777);
        $r = Routing::forInstall($this->tmpDir, []);
        $this->assertSame([$key, 'ujb-key-12345678', 25], [$r->connection('anthropic')?->key, $r->connection('ujeebu')?->key,
            (new SettingsStore($this->tmpDir))->get('default')['llm']['budget_monthly_usd']]);
        $this->assertSame([['ujeebu'], ['ujeebu'], ['ujeebu'], ['ujeebu'], 'anthropic'], [$r->role('serp'), $r->role('page'), $r->role('js_page'), $r->role('crawl'),
            $r->attempts('reader')[0][0]->id]);
        $again = $this->browse('GET', '/first-run/keys');
        $this->assertStringNotContainsString($key, $again->getBody());
        $again->assertSee('Saved. Paste a new key to replace it');
        $this->browse('GET', '/first-run/finish')->assertDontSee('New searches start once you add');
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'recommended', 'anthropic' => 'has space inside', 'ai_limit' => 'x'])->assertStatus(422)
            ->assertSee('does not look like an Anthropic key')->assertSee('Give an amount in dollars, like 10 or 2.50');
    }

    public function test_the_keys_step_shows_each_providers_icon_before_its_name(): void
    {
        $this->setUpInstall();
        $html = $this->browse('GET', '/first-run/keys')->assertOk()->getBody();
        $icon = static fn(string $a): string => \App\Lib\Settings\ProviderIcons::svg($a);
        // The choices: each provider's icon before its name, None without one.
        foreach ([['search', 'ujeebu', 'Ujeebu'], ['search', 'serper', 'Serper (web, maps and news)'], ['search', 'serpapi', 'SerpApi'],
                  ['search', 'scrapingbee', 'ScrapingBee'], ['search', 'firecrawl', 'Firecrawl'], ['search', 'brightdata', 'Bright Data'], ['pages', 'ujeebu', 'Ujeebu'],
                  ['pages', 'scrapingbee', 'ScrapingBee'], ['pages', 'zenrows', 'ZenRows'], ['pages', 'zyte', 'Zyte API'], ['pages', 'scraperapi', 'ScraperAPI'], ['pages', 'firecrawl', 'Firecrawl'],
                  ['pages', 'brightdata', 'Bright Data'], ['pages', 'builtin', 'The built-in fetcher (free)'],
                  ['ai', 'anthropic', 'Anthropic'], ['ai', 'openai', 'OpenAI'], ['ai', 'compatible', 'An OpenAI-compatible endpoint']] as [$name, $value, $label]) {
            $this->assertMatchesRegularExpression('~name="' . $name . '" value="' . $value . '"( checked)?> <span class="pname">' . preg_quote($icon($value), '~') . preg_quote($label, '~') . '</span></label>~', $html, "$name: $label");
        }
        $this->assertMatchesRegularExpression('~name="search" value="none"( checked)?> None</label>~', $html);
        $this->assertMatchesRegularExpression('~name="mode" value="recommended"( checked)?> Recommended: Ujeebu and Anthropic</label>~', $html, 'no icon inside the words of a choice');
        // The key blocks, Recommended's (Ujeebu, Anthropic) and the chosen providers': the icon before the name.
        foreach (['ujeebu' => 'Ujeebu', 'anthropic' => 'Anthropic', 'serper' => 'Serper', 'openai' => 'OpenAI', 'serpapi' => 'SerpApi', 'scrapingbee' => 'ScrapingBee',
                  'zenrows' => 'ZenRows', 'zyte' => 'Zyte API', 'scraperapi' => 'ScraperAPI', 'firecrawl' => 'Firecrawl', 'brightdata' => 'Bright Data'] as $a => $label) {
            $this->assertStringContainsString('<b class="pname">' . $icon($a) . $label . '</b>', $html, $label);
        }
        $this->assertSame(1, substr_count($html, 'id="key-scrapingbee"'), 'one ScrapingBee key, for search and pages alike');
        $this->assertSame(1, substr_count($html, 'id="key-brightdata"'), 'one Bright Data key too');
        $this->assertSame(2, substr_count($html, '<b class="pname">' . $icon('ujeebu') . 'Ujeebu</b>'), 'Recommended\'s block and Choose providers\' block');
        $this->assertStringContainsString('<b class="pname">' . $icon('compatible') . 'OpenAI-compatible endpoint</b>', $html);
    }

    public function test_a_model_on_your_own_hardware_needs_no_monthly_ai_limit(): void
    {
        $t = $this->setUpInstall();
        $page = $this->browse('GET', '/first-run/keys')->assertOk()->getBody();
        $this->assertStringContainsString('data-ai-limit', $page, 'the limit is the block the page hides for a free model');
        // A free model on this network, no limit field sent (the page hides it): saved, with the default limit kept for later.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'none', 'pages' => 'builtin', 'ai' => 'compatible',
            'endpoint' => 'http://gpu.lan:11434/v1', 'reader_model' => 'qwen3.5:9b', 'free' => '1'])->assertRedirect('/first-run/finish');
        $this->assertSame((float) SetupController::DEFAULT_AI_LIMIT, (float) ((new SettingsStore())->get('default')['llm']['budget_monthly_usd'] ?? -1),
            'a later paid AI starts with the default limit, not none');
        // A paid endpoint (not on your own hardware) still needs the limit.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'none', 'pages' => 'builtin', 'ai' => 'compatible',
            'endpoint' => 'https://openrouter.ai/api/v1', 'reader_model' => 'some/model'])->assertStatus(422)
            ->assertSee('Give an amount in dollars, like 10 or 2.50. 0 means no limit.');
    }

    public function test_the_keys_step_takes_each_shipped_combination(): void
    {
        $t = $this->setUpInstall();
        // Independent: Serper for search, the built-in fetcher for pages, OpenAI: no Anthropic or Ujeebu key at all.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'serper', 'serper' => 'srp-12345678', 'pages' => 'builtin',
            'ai' => 'openai', 'openai' => 'sk-proj-12345678', 'ai_limit' => '5'])->assertRedirect('/first-run/finish');
        $r = Routing::forInstall($this->tmpDir, []);
        $this->assertSame([['serper'], ['fetcher'], [], [], 'openai', 'sk-proj-12345678'], [$r->role('serp'), $r->role('page'), $r->role('js_page'), $r->role('crawl'),
            $r->attempts('reader')[0][0]->id, $r->connection('openai')?->key]);
        $this->browse('GET', '/first-run/finish')->assertOk()->assertDontSee('New searches start once')->assertDontSee('Add a search provider');
        // A page API the person already uses: ScrapingBee searches and reads pages, JavaScript pages included, on one key.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'scrapingbee', 'pages' => 'scrapingbee', 'scrapingbee' => 'sb-12345678',
            'ai' => 'openai', 'ai_limit' => '5'])->assertRedirect('/first-run/finish');
        $r = Routing::forInstall($this->tmpDir, []);
        $this->assertSame([['scrapingbee'], ['scrapingbee'], ['scrapingbee'], [], 'sb-12345678', true], [$r->role('serp'), $r->role('page'), $r->role('js_page'),
            $r->role('crawl'), $r->connection('scrapingbee')?->key, $r->pagesStartPlain()]);
        // SerpApi searches and Zyte API reads pages; a provider chosen with no key asks for it.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'serpapi', 'serpapi' => 'serp-12345678', 'pages' => 'zyte',
            'ai' => 'openai', 'ai_limit' => '5'])->assertStatus(422)->assertSee('Paste your Zyte API key, or choose another provider.');
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'serpapi', 'serpapi' => 'serp-12345678', 'pages' => 'zyte',
            'zyte' => 'zyte-12345678', 'ai' => 'openai', 'ai_limit' => '5'])->assertRedirect('/first-run/finish');
        $r = Routing::forInstall($this->tmpDir, []);
        $this->assertSame([['serpapi'], ['zyte'], ['zyte']], [$r->role('serp'), $r->role('page'), $r->role('js_page')]);
        // Bright Data for both, on one key: its Web Unlocker zone reads pages (JavaScript pages too), its SERP zone searches.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'brightdata', 'pages' => 'brightdata', 'brightdata' => 'brd-12345678',
            'ai' => 'openai', 'ai_limit' => '5'])->assertRedirect('/first-run/finish');
        $r = Routing::forInstall($this->tmpDir, []);
        $this->assertSame([['brightdata'], ['brightdata'], ['brightdata'], 'brd-12345678', true], [$r->role('serp'), $r->role('page'), $r->role('js_page'),
            $r->connection('brightdata')?->key, $r->pagesStartPlain()]);
        // Anthropic chosen with none saved and none typed: it asks for Anthropic's key.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'serper', 'pages' => 'builtin', 'ai' => 'anthropic', 'ai_limit' => '5'])
            ->assertStatus(422)->assertSee('Paste your Anthropic key, or choose another provider.');

        // URL only: an OpenAI-compatible endpoint on this network and the built-in fetcher, no web search, no key at all.
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'none', 'pages' => 'builtin', 'ai' => 'compatible',
            'endpoint' => 'http://gpu.lan:11434/v1', 'reader_model' => 'qwen3.5:9b', 'free' => '1', 'ai_limit' => '0'])->assertRedirect('/first-run/finish');
        $r = Routing::forInstall($this->tmpDir, []);
        $reader = $r->attempts('reader')[0][0];
        $this->assertSame([[], 'compatible', 'qwen3.5:9b', 'qwen3.5:9b', [0.0, 0.0], true], [$r->role('serp'), $reader->adapter, $r->readerModel(), $r->plannerModel(),
            $reader->rates(), $reader->isLocal()]);
        $finish = $this->browse('GET', '/first-run/finish')->assertOk()->assertDontSee('New searches start once');
        $finish->assertSee('a search reads only the pages its request names')->assertSee('Add a search provider');
        $this->browse('POST', '/first-run/keys', ['_csrf' => $t, 'mode' => 'choose', 'search' => 'none', 'pages' => 'builtin', 'ai' => 'compatible',
            'endpoint' => 'ftp://x', 'reader_model' => '', 'ai_limit' => '0'])->assertStatus(422)
            ->assertSee('Type the endpoint&#039;s address')->assertSee('Name the model that reads the pages');
    }

    public function test_settings_rotate_a_key_with_the_header_token_htmx_sends(): void
    {
        $t = $this->setUpInstall();
        $this->assertSame(403, $this->browse('POST', '/settings/providers', ['provider' => 'ujeebu', 'key' => 'ujb-rotated-12345678'], ['HX-Request' => 'true'])->getStatus());
        $saved = $this->browse('POST', '/settings/providers', ['provider' => 'ujeebu', 'key' => 'ujb-rotated-12345678'], ['HX-Request' => 'true', 'X-CSRF-Token' => $t]);
        $this->assertContains($saved->getStatus(), [200, 302], 'saved (the in-place answer, or the no-JS redirect)');
        $this->assertSame('ujb-rotated-12345678', Routing::forInstall($this->tmpDir, [])->connection('ujeebu')?->key);
        $this->assertSame(0600, fileperms($this->tmpDir . '/settings/default.json') & 0777);
    }

    /**
     * Every write route routes.yml declares (and the any-method ones, sent as POST) refuses a signed-in request without its
     * token: a route added later is covered without anyone listing it.
     */
    public function test_every_write_route_refuses_a_request_without_the_token(): void
    {
        $this->setUpInstall();
        $yml = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 2) . '/app/Config/routes.yml');
        $routes = [];
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
            foreach (array_keys((array) ($yml[$m] ?? [])) as $r) { $routes[] = [$m, (string) $r]; }
        }
        foreach (array_keys((array) ($yml['all'] ?? [])) as $r) { $routes[] = ['POST', '/' . ltrim((string) $r, '/')]; }
        $this->assertGreaterThan(50, count($routes));
        $open = [];
        foreach ($routes as [$m, $r]) {
            $path = (string) preg_replace('/\{[^}]+\}/', 'x1', $r);
            $status = $this->browse($m, $path, ['_csrf' => 'not-the-token'])->getStatus();
            if ($status !== 403) { $open[] = $m . ' ' . $r . ' answered ' . $status; }
        }
        $this->assertSame([], $open);
    }

    // ── sign-in and sessions ─────────────────────────────────────────────────

    public function test_sign_in_rotates_the_session_and_sign_out_ends_it_for_good(): void
    {
        $this->setUpInstall();
        $setupJar = $this->jar;
        $this->jar = [];
        $this->browse('GET', '/settings')->assertRedirect('/login?next=%2Fsettings');
        $t = self::csrf($this->browse('GET', '/login')->assertOk()->assertSee('Sign in to ScourJet'));
        $this->browse('POST', '/login', ['_csrf' => $t, 'password' => 'not it at all'])->assertStatus(401)->assertSee('That password is not right.');
        $in = $this->browse('POST', '/login', ['_csrf' => $t, 'password' => self::PASSWORD, 'next' => '/settings']);
        $in->assertRedirect('/settings');
        $this->assertNotSame($setupJar['sj_local'], $this->jar['sj_local'], 'a new session');
        $home = $this->browse('GET', '/')->assertOk();
        $this->assertStringContainsString('action="/logout"', $home->getBody());
        $this->assertNotSame($t, self::csrf($home), 'the session has its own token');
        $this->browse('GET', '/login')->assertRedirect('/');
        $this->assertSame('/', $this->browse('POST', '/login', ['_csrf' => self::csrf($home), 'password' => self::PASSWORD, 'next' => '//evil.com/x'])->getHeader('Location'), 'next stays on this site');

        // Sign out: the old cookie no longer opens anything, though its signature is good.
        $old = $this->jar;
        $this->browse('POST', '/logout', ['_csrf' => self::csrf($this->browse('GET', '/'))])->assertRedirect('/login?out=1');
        $this->assertSame([], $this->jar);
        $this->jar = $old;
        $this->browse('GET', '/')->assertRedirect('/login');
        $this->assertSame(401, $this->browse('GET', '/datasets/x1/stream', [], ['Accept' => 'text/event-stream'])->getStatus(), 'a stream reconnecting after sign-out is refused');
        // The browser from setup is still signed in: sign-out ended one session.
        $this->jar = $setupJar;
        $this->browse('GET', '/')->assertOk();
    }

    public function test_five_wrong_passwords_wait_and_a_password_change_ends_every_session(): void
    {
        $this->setUpInstall();
        $first = $this->jar;
        $this->jar = [];
        $t = self::csrf($this->browse('GET', '/login'));
        $this->browse('POST', '/login', ['_csrf' => $t, 'password' => self::PASSWORD])->assertRedirect('/');
        $second = $this->jar;

        $s = self::csrf($this->browse('GET', '/settings?tab=password')->assertOk()->assertSee('Change the admin password'));
        $this->assertStringEndsWith('pw=wrong', $this->browse('POST', '/settings/password', ['_csrf' => $s, 'current' => 'nope', 'password' => 'a brand new password', 'password_again' => 'a brand new password'])->getHeader('Location'));
        $this->browse('POST', '/settings/password', ['_csrf' => $s, 'current' => self::PASSWORD, 'password' => 'a brand new password', 'password_again' => 'a brand new password'])
            ->assertRedirect('/settings?tab=password&saved=password');
        $this->browse('GET', '/settings?tab=password&saved=password')->assertOk()->assertSee('Password changed. Every other browser is signed out.');
        $this->jar = $first;
        $this->browse('GET', '/')->assertRedirect('/login');
        $this->assertTrue(SetupState::app()->verifyPassword('a brand new password'));

        $this->jar = [];
        $t = self::csrf($this->browse('GET', '/login'));
        // The wrong current password above counted: 4 more wrong tries make 5, and then even the right one waits.
        for ($i = 0; $i < 4; $i++) { $this->browse('POST', '/login', ['_csrf' => $t, 'password' => 'wrong ' . $i])->assertStatus(401); }
        $this->browse('POST', '/login', ['_csrf' => $t, 'password' => 'a brand new password'])->assertStatus(429)->assertSee('Too many tries');
        $this->assertNotSame([], $second);
    }

    public function test_logout_all_from_the_terminal_ends_every_session(): void
    {
        $this->setUpInstall();
        $this->browse('GET', '/')->assertOk();
        $this->assertSame(1, SessionList::app()->clear(\App\Lib\Clock::now()));
        $this->browse('GET', '/')->assertRedirect('/login');
    }

    public function test_a_forged_or_foreign_cookie_opens_nothing(): void
    {
        $this->setUpInstall();
        $good = $this->jar['sj_local'];
        [$body, $sig] = explode('.', $good);
        $this->jar = ['sj_local' => $body . '.' . strrev($sig)];
        $this->browse('GET', '/')->assertRedirect('/login');
        putenv('SCOURJET_APP_KEY=' . str_repeat('o', 40));
        $this->jar = ['sj_local' => $good];
        $this->browse('GET', '/')->assertRedirect('/login', 'another app key signs another install');
    }

    // ── proxies, https and the public address ────────────────────────────────

    public function test_https_from_a_trusted_proxy_makes_the_host_cookie_and_from_anyone_else_does_not(): void
    {
        putenv('SCOURJET_PUBLIC_URL=https://app.example.com');
        SetupState::app()->mint(\App\Lib\Clock::now());
        $_SERVER['REMOTE_ADDR'] = '172.30.0.1';
        $r = $this->browse('GET', '/setup', [], ['Host' => 'app.example.com', 'X-Forwarded-Proto' => 'https']);
        $line = self::cookieLine($r);
        $this->assertStringStartsWith('__Host-sj_local=', $line);
        $this->assertStringEndsWith('; Path=/; HttpOnly; SameSite=Strict; Secure', $line);
        $this->assertStringNotContainsString('Domain', $line);

        $this->jar = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $r = $this->browse('GET', '/setup', [], ['Host' => 'app.example.com', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '127.0.0.1']);
        $this->assertStringStartsWith('sj_local=', self::cookieLine($r), 'an untrusted peer\'s X-Forwarded-Proto does not count');
        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_FOR', $_SERVER, 'and its forwarded headers are dropped for the app');

        // The public origin is the one writes must come from.
        $t = self::csrf($r);
        $this->assertSame(403, $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => 'x'], ['Host' => 'app.example.com', 'Origin' => 'http://app.example.com'])->getStatus());
        $this->assertStringStartsWith('/setup?e=', $this->browse('POST', '/setup/token', ['_csrf' => $t, 'token' => 'x'],
            ['Host' => 'app.example.com', 'Origin' => 'https://app.example.com'])->getHeader('Location'));
    }

    // ── fail closed, maintenance ─────────────────────────────────────────────

    public function test_state_that_cannot_be_read_closes_everything(): void
    {
        mkdir($this->tmpDir . '/meta', 0700, true);
        file_put_contents($this->tmpDir . '/meta/setup.json', '{broken');
        foreach (['/', '/health', '/setup', '/login', '/privacy'] as $p) {
            $this->assertSame(503, $this->browse('GET', $p)->getStatus(), $p);
        }
    }

    public function test_maintenance_refuses_new_work_and_leaves_pages_open(): void
    {
        $t = $this->setUpInstall();
        (new SettingsStore($this->tmpDir))->save('default', ['llm' => ['key' => 'sk-ant-x-12345678'], 'providers' => ['ujeebu' => 'ujb-12345678']]);
        Maintenance::app()->set(true, \App\Lib\Clock::now());
        $this->browse('GET', '/')->assertOk()->assertSee('ScourJet is being updated');
        $demo = DemoSearch::app()->datasetId();
        $this->browse('GET', '/datasets/' . $demo)->assertOk();
        $this->assertStringStartsWith('/?error=maintenance', $this->browse('POST', '/searches', ['_csrf' => $t, 'prompt' => 'Dentists in Casablanca'])->getHeader('Location'));
        $this->assertSame('/datasets/' . $demo . '?err=maintenance', $this->browse('POST', '/datasets/' . $demo . '/search/find-more', ['_csrf' => $t])->getHeader('Location'));
        $this->assertSame('/datasets/' . $demo . '?err=maintenance', $this->browse('POST', '/datasets/' . $demo . '/search/find-more', ['_csrf' => $t], ['HX-Request' => 'true'])->getHeader('HX-Redirect'));
        $this->browse('GET', '/datasets/' . $demo . '?err=maintenance')->assertSee('ScourJet is being updated');
        Maintenance::app()->set(false, \App\Lib\Clock::now());
        $this->browse('GET', '/')->assertDontSee('ScourJet is being updated');
    }
}
