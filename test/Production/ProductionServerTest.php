<?php

namespace App\Test\Production;

use PHPUnit\Framework\TestCase;

/**
 * The real entry point (php -S, app/Static/router.php) in production mode: it refuses to serve
 * until configured, with one plain log line per problem; configured, it serves, answers only
 * declared routes, sends no PHP banner and shows no error detail. Its own storage, under the
 * temp directory; no network beyond 127.0.0.1.
 */
class ProductionServerTest extends TestCase
{
    private string $dir;
    /** @var list<RealServer> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_prod_server_');
        mkdir($this->dir . '/storage', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $s) { $s->stop(); }
        TempDir::remove($this->dir, 'sj_prod_server_');
    }

    /** @param array<string,string> $env */
    private function serve(array $env): RealServer
    {
        return $this->servers[] = new RealServer($this->dir, $env + ['SCOURJET_STORAGE' => $this->dir . '/storage']);
    }

    public function test_production_without_its_salt_refuses_to_serve_and_logs_why(): void
    {
        $s = $this->serve(['SCOURJET_MODE' => 'production']);
        $r = $s->request('GET', '/health');
        $this->assertSame(503, $r['status']);
        $this->assertSame("ScourJet is not available right now.\n" . \App\Lib\Production\StartupCheck::SELF_HOSTED_HINT, $r['body']);
        $this->assertStringContainsString('SJ startup refused: SCOURJET_HASH_SALT is not set.', $s->logText());
    }

    public function test_hosted_production_names_every_missing_setting(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $s = $this->serve(['SCOURJET_MODE' => 'production', 'SCOURJET_EDITION' => 'hosted', 'SCOURJET_HASH_SALT' => 'change-me-in-production']);
        $this->assertSame(503, $s->request('GET', '/')['status']);
        $log = $s->logText();
        foreach (['SCOURJET_HASH_SALT is a placeholder', 'SCOURJET_KEY_VAULT_KEY is not set', 'SCOURJET_UJEEBU_PARTNER_ENV is not set', 'public_url is not set'] as $why) {
            $this->assertStringContainsString('SJ startup refused: ' . $why, $log);
        }
    }

    public function test_production_reads_its_secrets_from_the_env_file_outside_the_repository(): void
    {
        $f = $this->dir . '/myapp.env';
        file_put_contents($f, "SCOURJET_MODE=production\nSCOURJET_HASH_SALT=" . bin2hex(random_bytes(24)) . "\n");
        chmod($f, 0600);
        $s = $this->serve(['SCOURJET_ENV_FILE' => $f]);
        $this->assertSame(200, $s->request('GET', '/health')['status'], $s->logText());
        $this->assertSame(404, $s->request('GET', '/health/index')['status'], 'the mode came from the file too');

        chmod($f, 0644);
        $open = $this->serve(['SCOURJET_ENV_FILE' => $f]);
        $this->assertSame(503, $open->request('GET', '/health')['status']);
        $this->assertStringContainsString('SJ startup refused: SCOURJET_ENV_FILE names a file others may read or change', $open->logText());
    }

    /** A hosted production environment the startup check accepts (a throwaway partner file, no real credentials). @return array<string,string> */
    private function fitHosted(): array
    {
        $f = $this->dir . '/credentials.env';
        file_put_contents($f, "UJEEBU_PARTNER_BASE=https://ujeebu.invalid/api/partner/v1\nUJEEBU_PARTNER_CLIENT_ID=scourjet\nUJEEBU_PARTNER_SECRET=" . bin2hex(random_bytes(16)) . "\n");
        chmod($f, 0600);
        return ['SCOURJET_MODE' => 'production', 'SCOURJET_EDITION' => 'hosted', 'SCOURJET_HASH_SALT' => bin2hex(random_bytes(24)),
            'SCOURJET_KEY_VAULT_KEY' => base64_encode(random_bytes(32)), 'SCOURJET_UJEEBU_PARTNER_ENV' => $f, 'SCOURJET_PUBLIC_URL' => 'https://scourjet.com'];
    }

    public function test_hosted_production_sends_its_security_headers_and_allows_no_other_origin(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $s = $this->serve($this->fitHosted());
        $r = $s->request('GET', '/', ['Origin' => 'https://evil.example']);
        $this->assertSame(200, $r['status'], $s->logText());
        $h = $r['headers'];
        $this->assertSame([\App\Lib\Production\HttpSecurity::HOSTED['Content-Security-Policy']], $h['content-security-policy']);
        $this->assertSame(['DENY'], $h['x-frame-options']);
        $this->assertSame(['nosniff'], $h['x-content-type-options']);
        $this->assertSame(['strict-origin-when-cross-origin'], $h['referrer-policy']);
        $this->assertSame(['max-age=31536000; includeSubDomains'], $h['strict-transport-security']);
        $this->assertArrayNotHasKey('access-control-allow-origin', $h, 'no origin is allowed in production by default');
        $pre = $s->request('OPTIONS', '/searches', ['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST']);
        $this->assertArrayNotHasKey('access-control-allow-origin', $pre['headers']);
        $this->assertStringNotContainsString('SJ error', $s->logText());
    }

    public function test_self_hosted_dev_keeps_its_headers_and_any_origin(): void
    {
        $s = $this->serve([]);
        $r = $s->request('GET', '/health', ['Origin' => 'https://elsewhere.example']);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['*'], $r['headers']['access-control-allow-origin']);
        $this->assertSame([\App\Lib\Production\HttpSecurity::SELF_HOSTED['Content-Security-Policy']], $r['headers']['content-security-policy']);
        $this->assertSame(['SAMEORIGIN'], $r['headers']['x-frame-options']);
        $this->assertArrayNotHasKey('strict-transport-security', $r['headers']);
    }

    public function test_configured_production_serves_only_declared_routes_and_hides_errors(): void
    {
        @mkdir($this->dir . '/storage/datasets', 0700, true);
        file_put_contents($this->dir . '/storage/datasets/broken01.json', json_encode(['id' => 'broken01', 'workspaceId' => 'default', 'name' => 'B',
            'templateKey' => 'custom', 'objective' => 'x', 'schema' => [], 'sources' => [], 'providers' => [], 'budget' => [], 'dedupKey' => [],
            'output' => [], 'status' => 'no-such-status', 'stats' => []]));
        // Self-hosted production has its gate: an install set up, and the admin's browser on this server (any loopback port).
        $key = bin2hex(random_bytes(32));
        $meta = $this->dir . '/storage/meta';
        $setup = new \App\Lib\Local\SetupState($meta);
        $now = \App\Lib\Clock::now();
        $setup->complete($setup->redeem($setup->mint($now), $now)['sid'], 'a test admin password', $now);
        $sid = \App\Lib\Local\SignedCookie::newSid();
        (new \App\Lib\Local\SessionList($meta))->add($sid, $now + 3600, $now);
        $admin = ['Cookie' => 'sj_local=' . (new \App\Lib\Local\SignedCookie($key))->seal(['k' => 'admin', 'sid' => $sid, 'exp' => $now + 3600])];
        $s = $this->serve(['SCOURJET_MODE' => 'production', 'SCOURJET_HASH_SALT' => bin2hex(random_bytes(24)), 'SCOURJET_APP_KEY' => $key]);
        $ok = $s->request('GET', '/health');
        $this->assertSame(200, $ok['status'], $s->logText());
        $this->assertArrayNotHasKey('x-powered-by', $ok['headers']);
        $this->assertSame(404, $s->request('GET', '/health/index')['status'], 'no /<controller>/<action> fallback');
        $this->assertSame(404, $s->request('GET', '/dev/fake-ujeebu/authorize')['status']);

        $this->assertSame(401, $s->request('GET', '/datasets/broken01', ['Accept' => 'application/json'])['status'], 'signed out: the gate answers');
        $bad = $s->request('GET', '/datasets/broken01', ['Accept' => 'application/json'] + $admin);
        $this->assertSame(404, $s->request('GET', '/v1/datasets/broken01')['status'], '/v1 is gone');
        $this->assertSame(500, $bad['status']);
        $this->assertStringNotContainsString('.php', $bad['body']);
        $this->assertStringNotContainsString('ValueError', $bad['body']);
        $this->assertStringContainsString('Something went wrong on our side', $bad['body']);
        $this->assertMatchesRegularExpression('/SJ error: dataset\/show: ValueError: .*no-such-status/', $s->logText());
    }
}
