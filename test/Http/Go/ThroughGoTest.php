<?php
namespace App\Test\Http\Go;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse, RetryingTransport, TransportFactory};
use App\Lib\Harvester\Http\Go\{GoLedgerLink, GoRoute, GoSocket, NotSent};
use App\Lib\Harvester\Money\{ActiveSpendGuard, CreditRate, SpendGuard};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Test\Production\TempDir;
use App\Test\Support\CommittedSwitches;
use App\Test\Support\GoSocket\FakeGoSocket;
use PHPUnit\Framework\TestCase;

/**
 * A pass's Ujeebu calls through the Go transport (the parked go_transport), over a fake transport on a real unix
 * socket: the pass's transport sends its Ujeebu calls there and nowhere else, with no wait or retry of its own, and keeps
 * what an answer means to the pass; the provider's spend guard reserves, books and acknowledges each call to the ledger,
 * a call never sent giving its reservation back. The switch decides per pass, off by default.
 */
final class ThroughGoTest extends TestCase
{
    use CommittedSwitches;

    private ?FakeGoSocket $fake = null;
    private string $dir = '';
    /** @var list<float> */
    private array $slept = [];
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = TempDir::make('sj_go_');
        GoLedgerLink::reset();
        $this->loggedTo = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ActiveSpendGuard::set(null);
        GoLedgerLink::reset();
        $this->fake?->stop();
        putenv(GoSocket::ENV);
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_go_');
        ini_set('error_log', (string) $this->loggedTo);
    }

    /** @param array<string, mixed> $script */
    private function transport(array $script, ?ArrayHttpTransport $inner = null, bool $keyCapStops = false): RetryingTransport
    {
        $this->fake = FakeGoSocket::start($script);
        $route = new GoRoute(new GoSocket($this->fake->path()), ['api.ujeebu.test'], 'run1', 'ws1', lostAnswerPause: 0.0);
        $this->slept = [];
        return new RetryingTransport($inner ?? new ArrayHttpTransport(), function (float $s): void { $this->slept[] = $s; }, 3, 0.25, null, null, 60.0, $keyCapStops, $route);
    }

    private function guard(int $credits): SpendGuard
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant($credits, new CreditRate(0.001, 0.5));
        ActiveSpendGuard::set($g, 'pass:1');
        return $g;
    }

    public function test_the_pass_s_ujeebu_calls_go_through_the_transport_and_others_as_before(): void
    {
        $inner = (new ArrayHttpTransport())->on('serper', new HttpResponse(200, '{"organic":[]}'));
        $t = $this->transport(['/v1/call' => [FakeGoSocket::answered(429, '{"message":"API rate limit exceeded"}'), FakeGoSocket::answered(200, '{"ok":1}', 5)]], $inner);
        $this->assertSame(429, $t->get('https://api.ujeebu.test/markdown?url=x', ['ApiKey' => 'k'])->status);
        $this->assertSame(200, $t->get('https://api.ujeebu.test/markdown?url=y', ['ApiKey' => 'k'])->status);
        $this->assertSame(200, $t->get('https://google.serper.dev/search?q=x', ['X-API-KEY' => 'k'])->status);
        $this->assertCount(2, $this->fake->requests('/v1/call'));
        $this->assertSame(['https://google.serper.dev/search?q=x'], $inner->requested, 'another provider through PHP\'s transport');
        $this->assertSame([], $this->slept, 'no wait, retry or cooldown of PHP\'s own for a call through the transport');
        $this->assertFalse($t->parallel(), 'a pass\'s reads go one at a time through it');
    }

    public function test_a_target_s_own_rate_limit_pauses_it_for_the_rest_of_the_pass(): void
    {
        $t = $this->transport(['/v1/call' => [FakeGoSocket::answered(400, '{"error":"rate limited","error_code":429}')]]);
        $t->get('https://api.ujeebu.test/markdown?url=' . rawurlencode('https://slow.example/1'), ['ApiKey' => 'k']);
        $again = $t->get('https://api.ujeebu.test/markdown?url=' . rawurlencode('https://slow.example/2'), ['ApiKey' => 'k']);
        $this->assertSame(429, $again->status);
        $this->assertCount(1, $this->fake->requests('/v1/call'), 'the paused target is not asked again');
        $this->assertTrue($t->isPaused('api.ujeebu.test', 'slow.example'));
    }

    public function test_the_key_s_monthly_cap_stops_a_hosted_pass(): void
    {
        $t = $this->transport(['/v1/call' => [FakeGoSocket::notSent('key_capped', 429, '{"message":"This key reached its cap"}')]], null, true);
        $t->get('https://api.ujeebu.test/serp?search=x', ['ApiKey' => 'k']);
        $this->assertTrue($t->keyCapReached());
        $this->assertContains('Monthly limit reached for this ScourJet key: the pass stops here', $t->drainNotices());
    }

    public function test_a_read_through_the_transport_is_reserved_booked_and_acknowledged(): void
    {
        $g = $this->guard(1000);
        $t = $this->transport(['/v1/call' => [FakeGoSocket::answered(200, '{"markdown":"# A page"}', 7)], '/v1/ledger/settle' => [['status' => 200, 'json' => ['state' => 'settled']]]]);
        $p = new UjeebuProvider($t, new CostMeter(), 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
        $this->assertSame('# A page', $p->markdown('https://a.example/'));
        $this->assertSame(7, $g->spentIn('pass:1'), 'the credits the transport says every send billed');
        $this->assertSame(0, $g->reserved());
        [$call] = $this->fake->requests('/v1/call');
        $res = $call['json']['reservation'];
        $this->assertStringStartsWith('t', $res['id'], 'the spend guard\'s ticket is the reservation');
        $this->assertSame($g->file(), $res['guard_file']);
        $this->assertGreaterThan(0, $res['worst']);
        [$ack] = $this->fake->requests('/v1/ledger/settle');
        $this->assertSame(['reservation_id' => $res['id'], 'charged' => 7], $ack['json']);
    }

    public function test_a_call_the_transport_never_sent_gives_its_reservation_back(): void
    {
        $g = $this->guard(1000);
        $t = $this->transport(['/v1/call' => [FakeGoSocket::notSent('expired')], '/v1/ledger/release' => [['status' => 200, 'json' => ['state' => 'released']]]]);
        $p = new UjeebuProvider($t, new CostMeter(), 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
        try {
            $p->markdown('https://a.example/');
            $this->fail('no failure');
        } catch (NotSent) {
        }
        $this->assertSame(0, $g->spent());
        $this->assertSame(1000, $g->left());
        [$ack] = $this->fake->requests('/v1/ledger/release');
        $this->assertSame($this->fake->requests('/v1/call')[0]['json']['reservation']['id'], $ack['json']['reservation_id']);
    }

    public function test_a_call_that_may_have_been_billed_counts_at_its_worst(): void
    {
        $g = $this->guard(1000);
        $t = $this->transport(['/v1/call' => [FakeGoSocket::failed('timeout', 'Operation timed out after 45005 milliseconds with 0 bytes received')],
            '/v1/ledger/settle' => [['status' => 200, 'json' => ['state' => 'settled']]]]);
        $p = new UjeebuProvider($t, new CostMeter(), 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
        try {
            $p->markdown('https://a.example/');
            $this->fail('no failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Operation timed out', $e->getMessage());
        }
        $worst = $this->fake->requests('/v1/call')[0]['json']['reservation']['worst'];
        $this->assertSame($worst, $g->spent());
        $this->assertSame($worst, $this->fake->requests('/v1/ledger/settle')[0]['json']['charged']);
    }

    public function test_a_read_under_no_guard_has_a_reservation_of_the_ledger_alone_at_its_worst(): void
    {
        $t = $this->transport(['/v1/call' => [FakeGoSocket::answered(200, '{"markdown":"x"}', 5)]]);
        $meter = new CostMeter();
        (new UjeebuProvider($t, $meter, 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k'))->markdown('https://a.example/');
        $res = $this->fake->requests('/v1/call')[0]['json']['reservation'];
        $this->assertStringStartsWith('l', $res['id']);
        $this->assertGreaterThan(0, $res['worst']);
        $this->assertSame(5, $meter->total());
        $this->assertSame([], $this->fake->requests('/v1/ledger/settle'), 'the ledger closes it itself');
    }

    public function test_the_switch_decides_per_pass_off_by_default(): void
    {
        $h = ['timeout' => 45, 'serp_timeout' => 120, 'min_interval_ms' => 1000, 'rate_limit_cooldown' => 60, 'in_flight' => ['search' => 2, 'pages' => 4]];
        $pacing = ['in_flight' => ['search' => 2, 'pages' => 4], 'scope' => ''];
        $this->fake = FakeGoSocket::start(['/v1/health' => [FakeGoSocket::healthy(['api.ujeebu.com'])]]);
        $socket = new GoSocket($this->fake->path());
        $this->assertFalse(Parked::on(TransportFactory::GO_SWITCH), 'committed off');
        $this->assertNull(TransportFactory::goRoute($h, $pacing, 'ws1', 'run1', null, $socket));
        $this->assertSame([], $this->fake->requests(), 'off: the socket is not even asked');

        putenv(Parked::ENV . '=' . TransportFactory::GO_SWITCH);
        $route = TransportFactory::goRoute($h, $pacing, 'ws1', 'run1', 1_900_000_000, $socket);
        $this->assertNotNull($route);
        $this->assertSame('run1', $route->passId());
        $this->assertTrue($route->routes('https://api.ujeebu.com/markdown?url=x'));
        $this->assertNull(TransportFactory::goRoute($h, $pacing, 'ws1', 'run1', null, new GoSocket($this->dir . '/none.sock')),
            'on, and the socket does not answer: PHP\'s own transport for the whole pass');
        putenv(GoSocket::ENV . '=' . $this->fake->path());
        $global = \App\Lib\Harvester\HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/app/Config/harvester.yml');
        $this->assertNotNull(TransportFactory::forPass($global, null, 'run2', null)->goRoute());

        // Key by key: only the workspaces named go through it.
        putenv(TransportFactory::GO_WORKSPACES_ENV . '=ws-dev, default');
        try {
            $this->assertNotNull(TransportFactory::goRoute($h, $pacing, 'ws-dev', 'run3', null, $socket));
            $this->assertNotNull(TransportFactory::goRoute($h, $pacing, null, 'run4', null, $socket), 'default: a pass of no workspace');
            $this->assertNull(TransportFactory::goRoute($h, $pacing, 'ws-other', 'run5', null, $socket));
        } finally {
            putenv(TransportFactory::GO_WORKSPACES_ENV);
        }
    }
}
