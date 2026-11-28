<?php

namespace App\Test\Production;

use App\Lib\Account\Edition;
use App\Lib\Production\{ClientAddress, ErrorLog, HttpSecurity};
use PHPUnit\Framework\TestCase;

/**
 * Security headers per edition and mode, the origins CORS allows, and the client address the
 * rate limits count (a forwarded header is believed only from a trusted proxy).
 */
class HttpSecurityTest extends TestCase
{
    private mixed $prevMode;
    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->prevMode = $GLOBALS['APP_MODE'] ?? null;
        ErrorLog::sendTo(function (string $l): void { $this->logged[] = $l; });
    }

    protected function tearDown(): void
    {
        $GLOBALS['APP_MODE'] = $this->prevMode;
        foreach (['SCOURJET_EDITION', 'SCOURJET_ALLOWED_ORIGINS', 'SCOURJET_TRUSTED_PROXIES', 'SCOURJET_PUBLIC_URL'] as $k) { putenv($k); }
        Edition::setConfig(null);
        HttpSecurity::setConfig(null);
        ErrorLog::sendTo(null);
    }

    public function test_self_hosted_sends_the_headers_it_always_sent(): void
    {
        $this->assertSame(HttpSecurity::SELF_HOSTED, HttpSecurity::headersFor(false, ['HTTPS' => 'on']), 'dev: no HSTS, no caching rule');
        $this->assertStringContainsString("frame-ancestors", HttpSecurity::HOSTED['Content-Security-Policy']);
        $GLOBALS['APP_MODE'] = 'prod';
        $this->assertArrayNotHasKey('Strict-Transport-Security', HttpSecurity::headersFor(false, ['REMOTE_ADDR' => '203.0.113.9']), 'production over http');
        $this->assertSame('max-age=31536000; includeSubDomains', HttpSecurity::headersFor(false, ['HTTPS' => 'on'])['Strict-Transport-Security']);
    }

    public function test_the_hosted_edition_frames_nothing_sniffs_nothing_and_caches_nothing_private(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        $h = HttpSecurity::headersFor(false, []);
        $csp = $h['Content-Security-Policy'];
        foreach (["default-src 'self'", "frame-ancestors 'none'", "object-src 'none'", "base-uri 'self'", "connect-src 'self'", "font-src 'self';", "form-action 'self' https:"] as $d) {
            $this->assertStringContainsString($d, $csp);
        }
        $this->assertStringNotContainsString('googleapis', $csp, 'the hosted fonts are served by the app');
        $this->assertStringNotContainsString("unsafe-eval", $csp);
        $this->assertSame('DENY', $h['X-Frame-Options']);
        $this->assertSame('nosniff', $h['X-Content-Type-Options']);
        $this->assertSame('strict-origin-when-cross-origin', $h['Referrer-Policy']);
        $this->assertSame('no-store', $h['Cache-Control']);
        $this->assertArrayNotHasKey('Cache-Control', HttpSecurity::headersFor(true, []), 'an answer that set its own caching keeps it');
        $this->assertArrayNotHasKey('Strict-Transport-Security', $h, 'dev');

        $GLOBALS['APP_MODE'] = 'prod';
        putenv('SCOURJET_PUBLIC_URL=https://scourjet.com');
        $this->assertSame('max-age=31536000; includeSubDomains', HttpSecurity::headersFor(false, [])['Strict-Transport-Security'], 'hosted production: always (its address is https)');
    }

    public function test_any_origin_is_dev_only(): void
    {
        $this->assertSame(['*'], HttpSecurity::corsOrigins(), 'dev, as before');
        $GLOBALS['APP_MODE'] = 'prod';
        $this->assertSame([], HttpSecurity::corsOrigins(), 'production: same-origin unless configured');
        HttpSecurity::setConfig(['allowed_origins' => ['*', 'https://app.example.com/', 'javascript:alert(1)']]);
        $this->assertSame(['https://app.example.com'], HttpSecurity::corsOrigins());
        $this->assertCount(2, $this->logged, 'each dropped origin is logged');
        $this->assertStringContainsString('"*" dropped', $this->logged[0]);
        putenv('SCOURJET_ALLOWED_ORIGINS=https://a.example.com, https://b.example.com:8443');
        $this->assertSame(['https://a.example.com', 'https://b.example.com:8443'], HttpSecurity::corsOrigins(), 'the environment wins');
    }

    public function test_a_forwarded_address_counts_only_from_a_trusted_proxy(): void
    {
        $spoof = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        $this->assertSame('203.0.113.9', ClientAddress::of($spoof), 'no proxy trusted: the header is ignored');
        $this->assertFalse(ClientAddress::isHttps($spoof));
        $this->assertSame('', ClientAddress::of([]));

        putenv('SCOURJET_TRUSTED_PROXIES=10.0.0.0/8, 172.18.0.2');
        $this->assertSame('198.51.100.1', ClientAddress::of(['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']));
        $this->assertSame('198.51.100.7', ClientAddress::of(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7, 10.9.9.9']),
            'the nearest untrusted hop: what a client wrote further left is not believed');
        $this->assertSame('203.0.113.9', ClientAddress::of($spoof), 'a client outside the ranges still cannot name itself');
        $this->assertTrue(ClientAddress::isHttps(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertSame('10.0.0.5', ClientAddress::of(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => 'not-an-ip']));

        putenv('SCOURJET_TRUSTED_PROXIES');
        HttpSecurity::setConfig(['trusted_proxies' => ['2001:db8::/32']]);
        $this->assertSame('198.51.100.1', ClientAddress::of(['REMOTE_ADDR' => '2001:db8::1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']), 'IPv6 ranges from security.json');
    }
}
