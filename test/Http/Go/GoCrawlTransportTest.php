<?php
namespace App\Test\Http\Go;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Http\Go\{GoCrawlTransport, GoRoute, GoSocket};
use App\Lib\Harvester\Provider\Crawl\CrawlTransport;
use App\Test\Support\GoSocket\FakeGoSocket;
use PHPUnit\Framework\TestCase;

/**
 * The crawl API's calls through the Go transport (go_transport): Ujeebu's crawl routes go there as the crawl client
 * makes them, sent once; a signed content link (another host, no key) goes as before, never through the transport; a
 * failure names the address without its query, as the curl crawl transport does.
 */
final class GoCrawlTransportTest extends TestCase
{
    private ?FakeGoSocket $fake = null;

    protected function tearDown(): void
    {
        $this->fake?->stop();
    }

    private function direct(): CrawlTransport
    {
        return new class implements CrawlTransport {
            /** @var list<string> */
            public array $sent = [];
            public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
            {
                $this->sent[] = "$method $url";
                return new HttpResponse(200, 'the page', []);
            }
        };
    }

    public function test_crawl_calls_go_through_the_transport_and_content_links_do_not(): void
    {
        $this->fake = FakeGoSocket::start(['/v1/call' => [FakeGoSocket::answered(202, '{"id":"c_1","status":"queued"}'),
            FakeGoSocket::failed('reset', 'Recv failure: Connection reset by peer')]]);
        $route = new GoRoute(new GoSocket($this->fake->path()), ['api.ujeebu.com'], 'run1', 'ws1', lostAnswerPause: 0.0);
        $direct = $this->direct();
        $t = new GoCrawlTransport($route, $direct);

        $resp = $t->send('POST', 'https://api.ujeebu.com/crawl', ['ApiKey' => 'k', 'Idempotency-Key' => 'job-12345678', 'Content-Type' => 'application/json'], '{"start_urls":[]}');
        $this->assertSame(202, $resp->status);
        [$call] = $this->fake->requests('/v1/call');
        $this->assertSame('POST', $call['json']['method']);
        $this->assertSame('job-12345678', $call['json']['headers']['Idempotency-Key']);
        $this->assertSame(0, $call['json']['reservation']['worst'], 'a crawl call is free: the job\'s pages are metered as they settle');

        $this->assertSame('the page', $t->send('GET', 'https://signed.example/content/c_1/3?sig=abc')->body);
        $this->assertSame(['GET https://signed.example/content/c_1/3?sig=abc'], $direct->sent, 'the key never goes to another address');
        $this->assertCount(1, $this->fake->requests('/v1/call'));

        try {
            $t->send('GET', 'https://api.ujeebu.com/crawl/c_1/pages?after=0&limit=50', ['ApiKey' => 'k']);
            $this->fail('no failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('GET https://api.ujeebu.com/crawl/c_1/pages failed: Recv failure: Connection reset by peer', $e->getMessage());
        }
    }
}
