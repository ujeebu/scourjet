<?php
namespace Test\Fixtures\NoNetwork;

use App\Lib\Harvester\Http\CurlHttpTransport;
use App\Lib\Net\NoNetwork;
use App\Test\Support\NoNetwork\AllowsNetwork;
use PHPUnit\Framework\TestCase;

/**
 * Not part of the suite (no Test.php suffix): NoNetworkTest runs it in a phpunit run of its own,
 * with the suite's configuration, and reads each case's outcome from its JUnit log.
 */
final class GuardFixtureCases extends TestCase
{
    public function test_a_refusal_the_code_caught(): void
    {
        try {
            (new CurlHttpTransport(5, 5))->get('https://api.ujeebu.com/scrape?url=https%3A%2F%2Fexample.com&key=not-a-real-key');
        } catch (\Throwable) {
            // The engine goes on from a failed read: the test alone would pass.
        }
        $this->assertTrue(true);
    }

    public function test_a_refusal_nothing_caught(): void
    {
        (new CurlHttpTransport(5, 5))->post('https://api.anthropic.com/v1/messages', [], '{}');
    }

    public function test_a_refusal_in_a_child_process(): void
    {
        $root = dirname(__DIR__, 3);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/child.php') . ' ' . escapeshellarg($root), $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    #[AllowsNetwork(hosts: ['api.example.test'], reason: 'the guard test: a host a test opted into by name passes')]
    public function test_an_opted_in_host(): void
    {
        NoNetwork::check('https://api.example.test/v1', 'the fixture');
        $this->assertStringContainsString('api.example.test', (string) getenv('no_proxy'), 'curl asks no proxy for it either');
    }

    public function test_local_addresses(): void
    {
        foreach (['http://127.0.0.1:9/x', 'http://localhost:8080/', 'http://[::1]:80/', 'http://0.0.0.0:1/', 'file:///etc/hosts', 'unix:///run/x.sock'] as $url) {
            NoNetwork::check($url, 'the fixture');
        }
        $this->assertSame('', (string) getenv(NoNetwork::ALLOW_ENV), 'no host is opted into');
    }
}
