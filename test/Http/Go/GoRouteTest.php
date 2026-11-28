<?php
namespace App\Test\Http\Go;

use App\Lib\Engine\Access\ReadError;
use App\Lib\Harvester\Http\CallTimer;
use App\Lib\Harvester\Http\Go\{CallReservation, GoRoute, GoSocket, GoUnavailable, NotSent};
use App\Lib\Harvester\Read\TransientFailure;
use App\Test\Support\GoSocket\FakeGoSocket;
use PHPUnit\Framework\TestCase;

/**
 * The pass's route to the Go transport, over a fake transport on a real unix socket: a call goes as PHP makes it, with
 * who asks, its reservation, its timeout and its deadline; the answer comes back as today's HttpResponse; what was not
 * sent, what got no answer and a socket that does not answer each fail as the provider and the read classifiers expect.
 */
final class GoRouteTest extends TestCase
{
    private ?FakeGoSocket $fake = null;

    protected function tearDown(): void
    {
        $this->fake?->stop();
        CallTimer::reset();
    }

    /** @param array<string, mixed> $script */
    private function route(array $script, ?int $latest = null): GoRoute
    {
        $this->fake = FakeGoSocket::start($script);
        return new GoRoute(new GoSocket($this->fake->path()), ['api.ujeebu.com'], 'run42', 'ws7',
            ['default' => 45, 'paths' => ['/serp' => 120], 'post' => ['/scrape' => 100]], ['search' => 3, 'pages' => 6], $latest, 0.0);
    }

    public function test_a_call_goes_as_php_makes_it_and_its_answer_comes_back(): void
    {
        $r = $this->route(['/v1/call' => [FakeGoSocket::answered(200, '{"markdown":"# hi"}', 5)]], 1_900_000_000);
        $url = 'https://api.ujeebu.com/markdown?url=' . rawurlencode('https://example.com/a?b=1') . '&proxy_country=DE';
        $resp = CallReservation::during('t0123', 5, '/storage/guards/d/s.json', fn() => $r->send('GET', $url, ['ApiKey' => 'secret']));
        $this->assertSame(200, $resp->status);
        $this->assertSame('{"markdown":"# hi"}', $resp->body);
        $this->assertSame('5', $resp->header('Ujb-credits'));

        [$call] = $this->fake->requests('/v1/call');
        $j = $call['json'];
        $this->assertSame($url, $j['url'], 'the URL as PHP made it');
        $this->assertSame(['ApiKey' => 'secret'], $j['headers'], 'the key in its header, handed for this call');
        $this->assertSame('GET', $j['method']);
        $this->assertSame('run42', $j['pass_id']);
        $this->assertSame('ws7', $j['account']);
        $this->assertStringStartsWith('run42/', $j['op_id']);
        $this->assertSame(45, $j['timeout_s']);
        $this->assertSame(GoRoute::MAX_SENDS, $j['max_sends']);
        $this->assertSame(1_900_000_000, $j['latest_start']);
        $this->assertSame(['search' => 3, 'pages' => 6], $j['limits']);
        $this->assertSame(['id' => 't0123', 'worst' => 5, 'guard_file' => '/storage/guards/d/s.json', 'ticket' => 't0123', 'owner_pid' => getmypid()],
            array_intersect_key($j['reservation'], array_flip(['id', 'worst', 'guard_file', 'ticket', 'owner_pid'])));
        $this->assertGreaterThan(0, $j['reservation']['owner_start'], 'the owner is named by its start time too');
    }

    public function test_each_call_has_an_id_of_its_own_and_its_path_s_timeout(): void
    {
        $r = $this->route(['/v1/call' => [FakeGoSocket::answered(200, '{}')]]);
        $r->send('GET', 'https://api.ujeebu.com/serp?search=x', ['ApiKey' => 'k']);
        $r->send('POST', 'https://api.ujeebu.com/scrape', ['ApiKey' => 'k', 'Content-Type' => 'application/json'], '{"url":"https://a.example/"}');
        $r->send('POST', 'https://api.ujeebu.com/serp/resolve', ['ApiKey' => 'k'], '{}', true);
        [$serp, $scrape, $resolve] = array_column($this->fake->requests('/v1/call'), 'json');
        $this->assertNotSame($serp['op_id'], $scrape['op_id']);
        $this->assertSame(120, $serp['timeout_s']);
        $this->assertSame(100, $scrape['timeout_s'], 'a POST /scrape is a page reveal');
        $this->assertSame('{"url":"https://a.example/"}', $scrape['body']);
        $this->assertTrue($resolve['optional']);
        $this->assertSame(1, $resolve['max_sends'], 'an optional call is answered at its first 429');
        $this->assertStringStartsWith('l', $serp['reservation']['id'], 'no guard: a reservation of the ledger alone');
        $this->assertNull($serp['reservation']['ticket']);
    }

    public function test_a_send_that_got_no_answer_reads_as_the_curl_transports_failure(): void
    {
        // The recorded live failure (test/fixtures/read-failures): curl's own words, and what the classifiers make of them.
        $fx = array_values(array_filter((array) json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/read-failures/failures.json'), true)['fixtures'],
            static fn(array $x): bool => $x['kind'] === 'transport error'))[0];
        $curl = (string) $fx['error']['message'];
        $r = $this->route(['/v1/call' => [FakeGoSocket::failed('timeout', 'Operation timed out after 45005 milliseconds with 0 bytes received')]]);
        $url = 'https://api.ujeebu.com/markdown?proxy_country=PT&url=' . rawurlencode((string) $fx['url']);
        try {
            $r->send('GET', $url, ['ApiKey' => 'k']);
            $this->fail('no failure');
        } catch (NotSent $e) {
            $this->fail('a send that may have been billed is no call left unsent');
        } catch (\RuntimeException $e) {
            $this->assertSame($curl, $e->getMessage(), 'the same words as the curl transport');
            $this->assertSame(ReadError::of($curl)?->reason, ReadError::of($e->getMessage())?->reason);
            $this->assertSame(TransientFailure::is($curl), TransientFailure::is($e->getMessage()));
            $this->assertSame('timeout', ReadError::of($e->getMessage())?->reason);
        }
    }

    public function test_a_connection_never_made_is_not_sent_in_curls_words(): void
    {
        $r = $this->route(['/v1/call' => [FakeGoSocket::failed('dns', 'Could not resolve host: api.ujeebu.com', 'not_sent')]]);
        try {
            $r->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'k']);
            $this->fail('no failure');
        } catch (NotSent $e) {
            $this->assertSame('HTTP GET failed for https://api.ujeebu.com/markdown?url=x: Could not resolve host: api.ujeebu.com', $e->getMessage());
        }
    }

    public function test_a_call_not_sent_is_not_sent_and_a_capped_key_answers_its_429(): void
    {
        $r = $this->route(['/v1/call' => [FakeGoSocket::notSent('cancelled'), FakeGoSocket::notSent('key_capped', 429, '{"message":"This key reached its cap"}')]]);
        try {
            $r->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'k']);
            $this->fail('no failure');
        } catch (NotSent $e) {
            $this->assertSame('cancelled', $e->why);
            $this->assertStringContainsString('the pass was stopped', $e->getMessage());
        }
        $resp = $r->send('GET', 'https://api.ujeebu.com/markdown?url=y', ['ApiKey' => 'k']);
        $this->assertSame(429, $resp->status);
        $this->assertTrue(\App\Lib\Harvester\Http\RetryingTransport::isKeyCap($resp));
    }

    public function test_an_answer_lost_on_the_socket_is_asked_again_by_the_same_call_id(): void
    {
        $r = $this->route(['/v1/call' => [['close' => true], FakeGoSocket::answered(200, '{"ok":1}', 5, ['joined' => true])]]);
        $resp = $r->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'k']);
        $this->assertSame('{"ok":1}', $resp->body);
        $calls = $this->fake->requests('/v1/call');
        $this->assertCount(2, $calls);
        $this->assertSame($calls[0]['json']['op_id'], $calls[1]['json']['op_id'], 'the same call, never a new one');
        $this->assertSame($calls[0]['json']['reservation']['id'], $calls[1]['json']['reservation']['id']);
    }

    public function test_a_socket_that_does_not_answer_fails_the_call_clearly_and_never_unsent(): void
    {
        $r = $this->route(['/v1/call' => [['close' => true]]]);
        try {
            $r->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'secret-key']);
            $this->fail('no failure');
        } catch (NotSent) {
            $this->fail('a call that may be out is not given back');
        } catch (GoUnavailable $e) {
            $this->assertStringNotContainsString('secret-key', $e->getMessage());
            $this->assertStringNotContainsString('url=x', $e->getMessage(), 'the address without its query');
        }
        $gone = new GoRoute(new GoSocket(sys_get_temp_dir() . '/no-such.sock'), ['api.ujeebu.com'], 'run42', 'ws7', lostAnswerPause: 0.0);
        $this->expectException(GoUnavailable::class);
        $gone->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'k']);
    }

    public function test_a_refused_call_is_not_sent(): void
    {
        $r = $this->route(['/v1/call' => [['status' => 409, 'json' => ['error' => 'the op id was submitted with another payload', 'code' => 'payload_mismatch']]]]);
        try {
            $r->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'k']);
            $this->fail('no failure');
        } catch (NotSent $e) {
            $this->assertSame('payload_mismatch', $e->why);
        }
    }

    public function test_the_calls_waits_and_sends_reach_its_timing(): void
    {
        $answer = FakeGoSocket::answered(200, '{}', 5, ['wait_ms' => 1500, 'retry_wait_ms' => 2000, 'sends' => [
            ['n' => 1, 'state' => 'confirmed', 'status' => 429, 'credits' => 0], ['n' => 2, 'state' => 'confirmed', 'status' => 200, 'credits' => 5]]]);
        $r = $this->route(['/v1/call' => [$answer]]);
        $f = CallTimer::open();
        $r->send('GET', 'https://api.ujeebu.com/markdown?url=x', ['ApiKey' => 'k']);
        $t = CallTimer::close($f);
        $this->assertSame(2, $t['sends']);
        $this->assertEqualsWithDelta(1.5, $t['waits']['queue'], 0.001);
        $this->assertEqualsWithDelta(2.0, $t['waits']['retry'], 0.001);
    }

    public function test_only_the_transports_hosts_are_routed(): void
    {
        $r = new GoRoute(new GoSocket('/nowhere.sock'), ['api.ujeebu.com', '127.0.0.1:8080'], 'p', 'a');
        $this->assertTrue($r->routes('https://api.ujeebu.com/markdown?url=x'));
        $this->assertTrue($r->routes('http://127.0.0.1:8080/serp'));
        $this->assertFalse($r->routes('https://google.serper.dev/search'));
        $this->assertFalse($r->routes('https://signed.ujeebu-cdn.example/page.md'));
    }
}
