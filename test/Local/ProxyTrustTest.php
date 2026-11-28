<?php
namespace App\Test\Local;

use App\Lib\Local\ProxyTrust;
use PHPUnit\Framework\TestCase;

/**
 * Trusted proxies by exact address only: only theirs X-Forwarded-For and X-Forwarded-Proto count, a range never trusts
 * anyone, and everyone else's forwarded headers are dropped before the app reads them.
 */
class ProxyTrustTest extends TestCase
{
    public function test_only_an_exact_address_is_trusted(): void
    {
        $t = new ProxyTrust(['172.30.0.1', '::1', '10.0.0.0/8', 'cloudflare', 'nonsense']);
        $this->assertTrue($t->trusts('172.30.0.1'));
        $this->assertTrue($t->trusts('0:0:0:0:0:0:0:1'), 'the same IPv6 address, written another way');
        $this->assertFalse($t->trusts('172.30.0.2'));
        $this->assertFalse($t->trusts('10.1.2.3'), 'a range is not an address: ignored');
        $this->assertFalse($t->trusts(''));
        $this->assertFalse($t->trusts('not-an-ip'));
    }

    public function test_https_from_a_trusted_proxy_counts_and_from_anyone_else_does_not(): void
    {
        $t = new ProxyTrust(['172.30.0.1']);
        $this->assertTrue($t->isHttps(['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertTrue($t->isHttps(['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS, http']));
        $this->assertFalse($t->isHttps(['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http']));
        $this->assertFalse($t->isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https']), 'an untrusted hop says what it likes');
        $this->assertTrue($t->isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on']), 'direct https');
        $this->assertFalse($t->isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'off']));
    }

    public function test_the_client_is_the_nearest_untrusted_hop(): void
    {
        $t = new ProxyTrust(['172.30.0.1', '172.30.0.2']);
        $this->assertSame('198.51.100.7', $t->client(['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7, 172.30.0.2']));
        $this->assertSame('203.0.113.9', $t->client(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']), 'no proxy, no forwarded address');
        $this->assertSame('172.30.0.1', $t->client(['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_FOR' => 'garbage']));
        $this->assertSame('', $t->client([]));
    }

    public function test_forwarded_headers_from_an_untrusted_peer_are_dropped(): void
    {
        $t = new ProxyTrust(['172.30.0.1']);
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'localhost', 'HTTP_FORWARDED' => 'for=1.1.1.1', 'HTTP_X_REAL_IP' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '1.1.1.1', 'HTTP_HOST' => 'localhost:8080'];
        $this->assertSame(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'localhost:8080'], $t->scrub($server));
        $kept = ['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'evil.com'];
        $this->assertSame(['REMOTE_ADDR' => '172.30.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_X_FORWARDED_PROTO' => 'https'], $t->scrub($kept),
            'a trusted proxy keeps its client and scheme, never a forwarded host');
    }
}
