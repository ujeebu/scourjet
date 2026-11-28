<?php
namespace App\Test\Local;

use App\Lib\Local\HostPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The Host and Origin rules of the self-hosted gate: a Host is compared exactly (normalized, never by suffix) with the
 * loopback names on the configured port and the public address's host and port; a write's Origin must be the configured
 * origin (scheme, host and port), and without one only Sec-Fetch-Site: same-origin will do.
 */
class HostPolicyTest extends TestCase
{
    private const LOCAL = ['port' => 8080, 'public' => '', 'extra' => []];
    private const PROXIED = ['port' => 18095, 'public' => 'https://app.example.com', 'extra' => ['127.0.0.1:8080']];

    public function test_loopback_names_on_the_configured_port_pass(): void
    {
        foreach (['localhost:8080', '127.0.0.1:8080', '[::1]:8080', 'LOCALHOST:8080', 'localhost.:8080'] as $h) {
            $this->assertTrue(HostPolicy::hostAllowed($h, 'http', self::LOCAL), $h);
        }
    }

    public function test_another_port_or_name_is_refused(): void
    {
        foreach (['localhost:8081', 'localhost', '127.0.0.2:8080', 'evil.com:8080', 'localhost.evil.com:8080', 'evil-localhost:8080',
            '', ' ', 'localhost:8080 ', 'user@localhost:8080', 'localhost:80800', 'localhost:0', 'localhost:8080/x', '[::1', 'local host:8080'] as $h) {
            $this->assertFalse(HostPolicy::hostAllowed($h, 'http', self::LOCAL), var_export($h, true));
        }
    }

    public function test_with_no_port_configured_loopback_passes_on_any_port_and_nothing_else_does(): void
    {
        $cfg = ['port' => null, 'public' => '', 'extra' => []];
        $this->assertTrue(HostPolicy::hostAllowed('127.0.0.1:41234', 'http', $cfg));
        $this->assertTrue(HostPolicy::hostAllowed('localhost', 'http', $cfg));
        $this->assertFalse(HostPolicy::hostAllowed('example.com:41234', 'http', $cfg));
    }

    public function test_the_public_address_matches_exactly_never_by_suffix(): void
    {
        $this->assertTrue(HostPolicy::hostAllowed('app.example.com', 'https', self::PROXIED));
        $this->assertTrue(HostPolicy::hostAllowed('app.example.com:443', 'https', self::PROXIED));
        $this->assertTrue(HostPolicy::hostAllowed('App.Example.COM', 'http', self::PROXIED), 'the public port is its own scheme\'s default (443), whatever the hop');
        foreach (['x.app.example.com', 'app.example.com.evil.com', 'example.com', 'app.example.com:8443', 'app-example.com'] as $h) {
            $this->assertFalse(HostPolicy::hostAllowed($h, 'https', self::PROXIED), $h);
        }
        $this->assertTrue(HostPolicy::hostAllowed('localhost:18095', 'http', self::PROXIED));
        $this->assertTrue(HostPolicy::hostAllowed('127.0.0.1:8080', 'http', self::PROXIED), 'an extra exact name');
        $this->assertFalse(HostPolicy::hostAllowed('localhost:8080', 'http', self::PROXIED), 'the extra name is exact: localhost is not 127.0.0.1');
    }

    public function test_expected_origin_is_the_public_one_for_its_host_else_the_requests_own(): void
    {
        $this->assertSame('https://app.example.com', HostPolicy::expectedOrigin('app.example.com', 'http', self::PROXIED));
        $this->assertSame('http://localhost:18095', HostPolicy::expectedOrigin('LocalHost:18095', 'http', self::PROXIED));
        $this->assertSame('https://localhost:8443', HostPolicy::expectedOrigin('localhost:8443', 'https', ['port' => 8443, 'public' => '', 'extra' => []]));
        $this->assertSame('http://localhost', HostPolicy::expectedOrigin('localhost:80', 'http', ['port' => null, 'public' => '', 'extra' => []]));
    }

    public function test_a_write_needs_the_exact_origin(): void
    {
        $exp = 'http://localhost:8080';
        $this->assertTrue(HostPolicy::originAllowed('http://localhost:8080', null, $exp));
        $this->assertTrue(HostPolicy::originAllowed('HTTP://LOCALHOST:8080', 'cross-site', $exp), 'a right Origin decides, whatever Sec-Fetch-Site says');
        foreach (['https://localhost:8080', 'http://localhost:8081', 'http://127.0.0.1:8080', 'http://localhost', 'http://localhost:8080.evil.com',
            'http://evil.com', 'http://localhost:8080/', ''] as $o) {
            $this->assertFalse(HostPolicy::originAllowed($o, 'same-origin', $exp), 'a wrong Origin is refused outright, even same-origin: ' . $o);
        }
        $this->assertSame('https://app.example.com', HostPolicy::normalizeOrigin('https://app.example.com:443'));
    }

    public function test_without_an_origin_only_same_origin_fetch_metadata_passes(): void
    {
        $exp = 'http://localhost:8080';
        $this->assertTrue(HostPolicy::originAllowed(null, 'same-origin', $exp));
        foreach ([null, 'same-site', 'cross-site', 'none', ''] as $site) {
            $this->assertFalse(HostPolicy::originAllowed(null, $site, $exp), var_export($site, true));
        }
        // The opaque "null" (a no-referrer page's form post, a sandboxed frame) counts as no Origin.
        $this->assertTrue(HostPolicy::originAllowed('null', 'same-origin', $exp));
        $this->assertFalse(HostPolicy::originAllowed('null', 'cross-site', $exp), 'a sandboxed frame on another site');
        $this->assertFalse(HostPolicy::originAllowed('null', null, $exp));
    }
}
