<?php

namespace App\Test\Production;

use App\Lib\Harvester\Domain\{SearchState, WorkspaceContext};
use App\Lib\Harvester\Service\{RunServiceFactory, SearchStream};
use App\Lib\Production\{ClientAddress, CloudflareRanges, EventStream, HttpSecurity};
use PHPUnit\Framework\TestCase;

/**
 * Cloudflare in front of the origin: its ranges as trusted proxies (the `cloudflare` token, the
 * shipped list and its refresh script), the visitor from CF-Connecting-IP only when Cloudflare
 * sent the request, and the live stream written so Cloudflare and nginx pass it through as it
 * comes: no buffering, no caching, no compression, and a keep-alive comment while it is quiet.
 */
class CloudflareFrontTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_cf_');
        HttpSecurity::setConfig(['trusted_proxies' => []]);
        CloudflareRanges::reset();
    }

    protected function tearDown(): void
    {
        foreach (['SCOURJET_TRUSTED_PROXIES', CloudflareRanges::FILE_ENV] as $k) { putenv($k); }
        HttpSecurity::setConfig(null);
        CloudflareRanges::reset();
        TempDir::remove($this->dir, 'sj_cf_');
    }

    public function test_the_shipped_list_holds_cloudflare_ranges_with_their_source_and_date(): void
    {
        $file = dirname(__DIR__, 2) . '/app/Config/cloudflare_ips.json';
        $j = json_decode((string) file_get_contents($file), true);
        $this->assertStringContainsString('https://www.cloudflare.com/ips-v4', $j['_source']);
        $this->assertStringContainsString('Refresh them at setup', $j['_as_of']);
        $this->assertGreaterThanOrEqual(10, count($j['ipv4']));
        $this->assertGreaterThanOrEqual(5, count($j['ipv6']));
        $this->assertSame(count($j['ipv4']) + count($j['ipv6']), count(CloudflareRanges::all($file)), 'every entry is a valid range');
        $this->assertTrue(CloudflareRanges::contains('104.16.1.1', $file));
        $this->assertTrue(CloudflareRanges::contains('2606:4700::1', $file));
        $this->assertFalse(CloudflareRanges::contains('203.0.113.9', $file));
    }

    public function test_the_visitor_is_cf_connecting_ip_only_when_cloudflare_sent_the_request(): void
    {
        $viaCf = ['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '198.51.100.23', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.23',
            'HTTP_X_FORWARDED_PROTO' => 'https'];
        $this->assertSame('172.70.1.2', ClientAddress::of($viaCf), 'no proxy trusted: the headers are ignored');

        putenv('SCOURJET_TRUSTED_PROXIES=cloudflare');
        $this->assertContains('172.64.0.0/13', ClientAddress::proxies(), 'the token stands for the ranges');
        $this->assertSame('198.51.100.23', ClientAddress::of($viaCf));
        $this->assertTrue(ClientAddress::isHttps($viaCf));
        $direct = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '1.1.1.1'];
        $this->assertSame('203.0.113.9', ClientAddress::of($direct), 'a visitor reaching the origin directly cannot name itself');
        $this->assertSame('172.70.1.2', ClientAddress::of(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => 'nonsense']),
            'a malformed header is not believed');

        // Another trusted proxy (not Cloudflare's) may relay a client's CF-Connecting-IP: only X-Forwarded-For counts from it.
        putenv('SCOURJET_TRUSTED_PROXIES=cloudflare,10.0.0.0/8');
        $this->assertSame('198.51.100.5', ClientAddress::of(['REMOTE_ADDR' => '10.0.0.4', 'HTTP_CF_CONNECTING_IP' => '9.9.9.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.5']));

        // A refreshed list replaces the shipped one; a missing one trusts nothing.
        file_put_contents($this->dir . '/cf.json', json_encode(['ipv4' => ['192.0.2.0/24', 'garbage'], 'ipv6' => []]));
        putenv(CloudflareRanges::FILE_ENV . '=' . $this->dir . '/cf.json');
        putenv('SCOURJET_TRUSTED_PROXIES=cloudflare');
        CloudflareRanges::reset();
        $this->assertSame(['192.0.2.0/24'], ClientAddress::proxies());
        $this->assertSame('198.51.100.23', ClientAddress::of(['REMOTE_ADDR' => '192.0.2.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.23']));
        putenv(CloudflareRanges::FILE_ENV . '=' . $this->dir . '/none.json');
        CloudflareRanges::reset();
        $this->assertSame([], ClientAddress::proxies());
    }

    /** @return array{0:int,1:string} */
    private function refresh(array $args): array
    {
        $p = proc_open(['php', dirname(__DIR__, 2) . '/bin/cloudflare-ips-refresh.php', ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
            $this->dir, \App\Lib\Net\NoNetwork::childEnv(['PATH' => (string) getenv('PATH'), 'HOME' => $this->dir]));
        $o = (string) stream_get_contents($pipes[1]);
        return [proc_close($p), $o];
    }

    public function test_the_refresh_script_writes_the_list_and_the_nginx_geo_lines_or_nothing(): void
    {
        mkdir($this->dir . '/src');
        file_put_contents($this->dir . '/src/ips-v4', "173.245.48.0/20\n103.21.244.0/22\n");
        file_put_contents($this->dir . '/src/ips-v6', "2400:cb00::/32\n");
        [$code, $out] = $this->refresh(['--out=' . $this->dir . '/cf.json', '--nginx=' . $this->dir . '/cf-allow.conf', '--from-dir=' . $this->dir . '/src']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(['173.245.48.0/20', '103.21.244.0/22', '2400:cb00::/32'], CloudflareRanges::all($this->dir . '/cf.json'));
        $conf = (string) file_get_contents($this->dir . '/cf-allow.conf');
        $this->assertStringContainsString("173.245.48.0/20 1;\n103.21.244.0/22 1;\n2400:cb00::/32 1;\n", $conf, 'the body of an nginx geo block');

        file_put_contents($this->dir . '/src/ips-v6', "2400:cb00::/32\n<html>oops</html>\n");
        $before = file_get_contents($this->dir . '/cf.json');
        [$code, $out] = $this->refresh(['--out=' . $this->dir . '/cf.json', '--from-dir=' . $this->dir . '/src']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('nothing written', $out);
        $this->assertSame($before, file_get_contents($this->dir . '/cf.json'), 'the old list is kept');
        $this->assertSame(2, $this->refresh([])[0]);
    }

    public function test_a_stream_frame_is_data_lines_or_a_comment_line(): void
    {
        $this->assertSame("data: {\"kind\":\"state\"}\n\n", EventStream::frame('{"kind":"state"}'));
        $this->assertSame("data: a\ndata: b\n\n", EventStream::frame("a\nb"));
        $this->assertSame(": keep-alive\n\n", EventStream::frame(SearchStream::KEEPALIVE));
        $this->assertSame('', EventStream::frame(''));
        $this->assertSame('no-cache, no-transform', EventStream::HEADERS['Cache-Control'], 'no proxy may cache or compress it');
        $this->assertSame('no', EventStream::HEADERS['X-Accel-Buffering']);
    }

    public function test_a_quiet_stream_is_never_silent_for_25_seconds(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir . '/store');
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $t = 1000.0;
        $clock = function () use (&$t): float { $t += 4.0; return $t; };   // every poll takes 4 seconds (0.5 s in use)
        $kinds = [];
        $times = [];
        foreach (SearchStream::frames($svc, $ds->id, 0, -1, null, static fn(): string => '', 12, 0, null, $clock) as $f) {
            $kinds[] = $f === SearchStream::KEEPALIVE ? 'keepalive' : (string) json_decode($f, true)['kind'];
            $times[] = $t;
        }
        $this->assertSame(['state', 'keepalive', 'keepalive', 'done'], $kinds);
        $gaps = array_map(static fn(float $a, float $b): float => $b - $a, array_slice($times, 0, -1), array_slice($times, 1));
        $this->assertLessThanOrEqual(25.0, max($gaps), 'Cloudflare cuts a connection silent for about 100 s; this stays under 25 s');
    }

    public function test_the_stream_route_answers_with_those_headers_and_uncompressed_under_the_real_entry_point(): void
    {
        $storage = $this->dir . '/storage';
        $svc = RunServiceFactory::fileBacked($storage);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);
        $s = new RealServer($this->dir, ['SCOURJET_STORAGE' => $storage, 'SCOURJET_ACCOUNT_PROVIDER' => 'fake']);
        try {
            $r = $s->request('GET', '/datasets/' . rawurlencode($ds->id) . '/stream', ['Accept' => 'text/event-stream', 'Accept-Encoding' => 'gzip, br']);
        } finally {
            $s->stop();
        }
        $this->assertSame(200, $r['status'], $s->logText());
        $this->assertSame(['text/event-stream; charset=utf-8'], $r['headers']['content-type'] ?? null);
        $this->assertSame(['no-cache, no-transform'], $r['headers']['cache-control'] ?? null);
        $this->assertSame(['no'], $r['headers']['x-accel-buffering'] ?? null);
        $this->assertArrayNotHasKey('content-encoding', $r['headers']);
        $this->assertStringStartsWith('data: {"kind":"state"', $r['body']);
        $this->assertStringEndsWith("data: [DONE]\n\n", $r['body']);
    }
}
