<?php
namespace App\Test\Http\Go;

use App\Lib\Harvester\Http\Go\{GoReconciler, GoSocket, GoUnavailable, ProcessIdentity};
use App\Lib\Harvester\Money\{CreditRate, SpendGuard};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Http\TransportFactory;
use App\Test\Production\TempDir;
use App\Test\Support\CommittedSwitches;
use App\Test\Support\GoSocket\FakeGoSocket;
use PHPUnit\Framework\TestCase;

/**
 * The reservations of calls through the Go transport whose pass's process is gone, settled by PHP's rules from what
 * the ledger knows (a fake transport on a real unix socket answers for it): a call never submitted is given back, a
 * finished one costs what the ledger says, one still out is left until it ends, and what the ledger cannot answer for
 * is left to the guard's own orphan settlement at the worst, as before the transport. Each is booked once.
 */
final class GoReconcilerTest extends TestCase
{
    use CommittedSwitches;

    private ?FakeGoSocket $fake = null;
    private string $dir = '';
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = TempDir::make('sj_gor_');
        $this->loggedTo = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        $this->fake?->stop();
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_gor_');
        ini_set('error_log', (string) $this->loggedTo);
    }

    private function guard(): SpendGuard
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant(1000, new CreditRate(0.001, 0.5));
        return $g;
    }

    /** @param array<string, mixed> $c */
    private static function claim(array $c): array
    {
        return ['status' => 200, 'json' => $c + ['reservation_id' => 'x', 'was' => 'open']];
    }

    public function test_a_dead_worker_s_calls_through_the_transport_are_settled_as_the_ledger_says(): void
    {
        $g = $this->guard();
        $settled = $g->reserve('page', 10, 'pass:1', 'go');
        $released = $g->reserve('page', 10, 'pass:1', 'go');
        $busy = $g->reserve('page', 10, 'pass:1', 'go');
        $notGo = $g->reserve('page', 10, 'pass:1');
        $this->fake = FakeGoSocket::start(['/v1/ledger/claim' => [
            self::claim(['state' => 'settled', 'charged' => 7]), self::claim(['state' => 'released', 'charged' => 0, 'was' => 'absent']), self::claim(['state' => 'open', 'charged' => 0])]]);
        $dead = static fn(int $pid): bool => false;
        $done = (new GoReconciler(new GoSocket($this->fake->path()), $this->dir))->settleGuard($g, $dead);
        $this->assertSame([$settled => 'settled:7', $released => 'released', $busy => 'busy'], $done);
        $this->assertSame(7, $g->spent());
        $this->assertSame([$busy, $notGo], array_keys($g->tickets()), 'one still out is left; another transport\'s is not this one\'s');

        // The guard's own orphan settlement then takes the rest at the worst, leaving what the ledger answered for.
        $n = $g->settleOrphans($dead, static fn(string $id): bool => isset($done[$id]));
        $this->assertSame(1, $n);
        $this->assertSame(17, $g->spent());
        $this->assertSame([$busy], array_keys($g->tickets()));
        $this->assertSame([$settled, $released, $busy], array_map(static fn(array $r): string => $r['json']['reservation_id'], $this->fake->requests('/v1/ledger/claim')));
    }

    public function test_a_ledger_that_does_not_answer_leaves_the_tickets_to_the_worst_as_before(): void
    {
        $g = $this->guard();
        $t = $g->reserve('page', 10, 'pass:1', 'go');
        $done = (new GoReconciler(new GoSocket($this->dir . '/none.sock'), $this->dir))->settleGuard($g, static fn(int $pid): bool => false);
        $this->assertSame([], $done);
        $this->assertSame(1, $g->settleOrphans(static fn(int $pid): bool => false, static fn(string $id): bool => isset($done[$id])));
        $this->assertSame(10, $g->spent());
        $this->assertArrayNotHasKey($t, $g->tickets());
    }

    public function test_the_periodic_run_claims_the_open_reservations_of_owners_gone(): void
    {
        $g = $this->guard();
        $dead = $g->reserve('page', 10, 'pass:1', 'go');
        $alive = $g->reserve('page', 10, 'pass:1', 'go');
        $me = ProcessIdentity::self();
        $outside = TempDir::make('sj_gor_');
        $this->fake = FakeGoSocket::start([
            '/v1/ledger/open' => [['status' => 200, 'json' => ['open' => [
                ['id' => $dead, 'ticket' => $dead, 'guard_file' => $g->file(), 'owner_pid' => 999999999, 'owner_start' => 5, 'op_state' => 'answered'],
                ['id' => $alive, 'ticket' => $alive, 'guard_file' => $g->file(), 'owner_pid' => $me['pid'], 'owner_start' => $me['start'], 'op_state' => 'answered'],
                ['id' => 'l1', 'guard_file' => '', 'owner_pid' => 999999999, 'owner_start' => 5, 'op_state' => 'active'],
                ['id' => 'tx', 'ticket' => 'tx', 'guard_file' => $outside . '/x.json', 'owner_pid' => 999999999, 'owner_start' => 5, 'op_state' => 'answered'],
            ]]]],
            '/v1/ledger/claim' => [self::claim(['state' => 'settled', 'charged' => 5])],
        ]);
        $n = (new GoReconciler(new GoSocket($this->fake->path()), $this->dir))->reconcile();
        TempDir::remove($outside, 'sj_gor_');
        $this->assertSame(['open' => 4, 'alive' => 1, 'settled' => 1, 'released' => 0, 'busy' => 1, 'skipped' => 1], $n);
        $this->assertSame(5, $g->spent());
        $this->assertSame([$alive], array_keys($g->tickets()), 'a live owner\'s ticket is its own to settle');
        $this->assertCount(1, $this->fake->requests('/v1/ledger/claim'), 'a guard outside the storage is never written');
    }

    public function test_the_periodic_run_says_when_the_ledger_does_not_answer(): void
    {
        $this->expectException(GoUnavailable::class);
        (new GoReconciler(new GoSocket($this->dir . '/none.sock'), $this->dir))->reconcile();
    }

    public function test_a_cancel_is_committed_in_the_transport_only_with_the_switch_on(): void
    {
        $this->fake = FakeGoSocket::start(['*' => [['status' => 200, 'json' => ['cancelled' => true, 'queued_dropped' => 2]]]]);
        $socket = new GoSocket($this->fake->path());
        $this->assertFalse(GoReconciler::cancelPass('run9', 'cancelled', $socket));
        $this->assertSame([], $this->fake->requests());
        putenv(Parked::ENV . '=' . TransportFactory::GO_SWITCH);
        $this->assertTrue(GoReconciler::cancelPass('run9', 'cancelled', $socket));
        [$r] = $this->fake->requests();
        $this->assertSame('/v1/passes/run9/cancel', $r['path']);
        $this->assertSame(['reason' => 'cancelled'], $r['json']);
    }

    public function test_a_process_is_known_by_its_pid_and_start(): void
    {
        $me = ProcessIdentity::self();
        $this->assertTrue(ProcessIdentity::alive($me['pid'], $me['start']));
        $this->assertFalse(ProcessIdentity::alive($me['pid'], $me['start'] + 1), 'the same pid, started at another time: another process');
        $this->assertFalse(ProcessIdentity::alive(999999999, 0));
    }
}
