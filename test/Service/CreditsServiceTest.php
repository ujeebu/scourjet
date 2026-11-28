<?php

namespace App\Test\Service;

use PHPUnit\Framework\TestCase;
use App\Lib\Credits\{CreditsService, UjeebuCreditsProvider};
use App\Lib\Settings\SettingsStore;
use App\Lib\Harvester\Http\{HttpTransport, HttpResponse};

/** Records calls and returns a scripted response (or throws). Network-free. */
final class FakeHttp implements HttpTransport
{
    public int $calls = 0;
    public ?string $lastUrl = null;
    public array $lastHeaders = [];
    public function __construct(private int $status = 200, private string $body = '{}', private bool $throw = false) {}
    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->calls++;
        $this->lastUrl = $url;
        $this->lastHeaders = $headers;
        if ($this->throw) { throw new \RuntimeException('boom'); }
        return new HttpResponse($this->status, $this->body);
    }
    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return new HttpResponse(200, '{}');
    }
}

class CreditsServiceTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/sj-credits-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        @array_map('unlink', glob($this->tmp . '/**/*') ?: []);
        @array_map('unlink', glob($this->tmp . '/*') ?: []);
    }

    public function test_ujeebu_provider_computes_remaining_and_uses_apikey_header(): void
    {
        $http = new FakeHttp(200, json_encode(['plan' => 'Pro', 'used' => 646, 'quota' => 2500]));
        $b = (new UjeebuCreditsProvider($http, 'https://api.ujeebu.com'))->fetch('SECRET');

        $this->assertSame(1854, $b['remaining']);
        $this->assertSame(2500, $b['quota']);
        $this->assertSame('Pro', $b['plan']);
        $this->assertSame('https://api.ujeebu.com/account', $http->lastUrl);
        $this->assertSame('SECRET', $http->lastHeaders['ApiKey'] ?? null);
    }

    public function test_no_key_returns_haskey_false(): void
    {
        $svc = new CreditsService(new UjeebuCreditsProvider(new FakeHttp()), new SettingsStore($this->tmp), $this->tmp);
        $b = $svc->balance('default');
        $this->assertFalse($b['hasKey']);
        $this->assertNull($b['remaining']);
        $this->assertFalse($svc->hasProviderKey('default'));
    }

    /**
     * A key saved the way Setup and Settings > Providers save it today, as a named connection (Settings\Routing), is the
     * balance's key: the Credits page once read only the old providers.ujeebu field and said "Connect a scraping provider"
     * on an install whose Ujeebu connection was set. A connection reading its key from an environment variable counts too.
     */
    public function test_the_ujeebu_connection_of_the_routing_is_the_balance_key(): void
    {
        (new SettingsStore($this->tmp))->save('default', ['connections' => [
            'claude' => ['adapter' => 'anthropic', 'key' => 'sk-ant-not-a-real-key'],
            'ujeebu' => ['adapter' => 'ujeebu', 'key' => 'CONN-KEY'],
        ]]);
        $http = new FakeHttp(200, json_encode(['plan' => 'Starter', 'used' => 100, 'quota' => 1000]));
        $svc = new CreditsService(new UjeebuCreditsProvider($http), new SettingsStore($this->tmp), $this->tmp);
        $this->assertTrue($svc->hasProviderKey('default'));
        $b = $svc->balance('default');
        $this->assertTrue($b['hasKey']);
        $this->assertSame(900, $b['remaining']);
        $this->assertSame('CONN-KEY', $http->lastHeaders['ApiKey'] ?? null);

        $dir = $this->tmp . '/env';
        mkdir($dir);
        (new SettingsStore($dir))->save('default', ['connections' => ['ujeebu-team' => ['adapter' => 'ujeebu', 'key_env' => 'SJ_TEST_UJEEBU_KEY']]]);
        putenv('SJ_TEST_UJEEBU_KEY=ENV-KEY');
        try {
            $http = new FakeHttp(200, json_encode(['plan' => 'Pro', 'used' => 0, 'quota' => 10]));
            (new CreditsService(new UjeebuCreditsProvider($http), new SettingsStore($dir), $dir))->balance('default');
            $this->assertSame('ENV-KEY', $http->lastHeaders['ApiKey'] ?? null);
        } finally {
            putenv('SJ_TEST_UJEEBU_KEY');
        }
    }

    public function test_fetches_then_caches_within_ttl(): void
    {
        (new SettingsStore($this->tmp))->save('default', ['providers' => ['ujeebu' => 'UJ-KEY']]);
        $http = new FakeHttp(200, json_encode(['plan' => 'Starter', 'used' => 100, 'quota' => 1000]));
        $svc = new CreditsService(new UjeebuCreditsProvider($http), new SettingsStore($this->tmp), $this->tmp, 300);

        $first = $svc->balance('default');
        $this->assertTrue($first['hasKey']);
        $this->assertSame(900, $first['remaining']);
        $this->assertSame(1, $http->calls);

        // Second call within TTL must hit the cache (no extra HTTP call).
        $second = $svc->balance('default');
        $this->assertSame(900, $second['remaining']);
        $this->assertSame(1, $http->calls);
    }

    public function test_degrades_on_fetch_error_without_throwing(): void
    {
        (new SettingsStore($this->tmp))->save('default', ['providers' => ['ujeebu' => 'UJ-KEY']]);
        $svc = new CreditsService(new UjeebuCreditsProvider(new FakeHttp(500, '', true)), new SettingsStore($this->tmp), $this->tmp);

        $b = $svc->balance('default');
        $this->assertTrue($b['hasKey']);   // we have a key…
        $this->assertTrue($b['stale']);    // …but the fetch failed
        $this->assertNull($b['remaining']);
        $this->assertNotNull($b['error']);
    }

    public function test_balance_is_prod_unless_qa_is_opted_in(): void
    {
        $prev = getenv('UJEEBU_USE_QA');
        try {
            // QA exists only in a development setup (providers.dev.yml); elsewhere opting in changes nothing.
            $qa = is_file(dirname(__DIR__, 2) . '/app/Config/providers.dev.yml') ? 'QA-KEY' : 'PROD-KEY';
            foreach ([[null, 'PROD-KEY'], ['0', 'PROD-KEY'], ['1', $qa]] as [$flag, $expected]) {
                $flag === null ? putenv('UJEEBU_USE_QA') : putenv('UJEEBU_USE_QA=' . $flag);
                $dir = $this->tmp . '/w' . ($flag ?? 'unset');   // fresh store and cache per case
                mkdir($dir);
                (new SettingsStore($dir))->save('default', ['providers' => ['ujeebu' => 'PROD-KEY', 'ujeebu_qa' => 'QA-KEY']]);
                $http = new FakeHttp(200, json_encode(['plan' => 'Pro', 'used' => 1, 'quota' => 10]));
                (new CreditsService(new UjeebuCreditsProvider($http), new SettingsStore($dir), $dir))->balance('default');
                $this->assertSame($expected, $http->lastHeaders['ApiKey'] ?? null, 'UJEEBU_USE_QA=' . ($flag ?? 'unset'));
            }
        } finally {
            $prev === false ? putenv('UJEEBU_USE_QA') : putenv('UJEEBU_USE_QA=' . $prev);
        }
    }
}
