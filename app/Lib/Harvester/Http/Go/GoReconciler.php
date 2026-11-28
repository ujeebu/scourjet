<?php
namespace App\Lib\Harvester\Http\Go;

use App\Lib\Harvester\Money\SpendGuard;

/**
 * Settles, by PHP's rules, the reservations of calls that went through the Go transport when the pass that made them
 * is gone, from what the transport's ledger knows of their sends (ledger.Claim): a call never submitted is given back
 * (nothing was sent, and the ledger now refuses it); a finished one costs its confirmed credits plus the worst of each
 * send whose outcome is unknown (as PHP books an unknown outcome); one that may still send is left until it ends.
 * Applied to the spend guard that holds the ticket, which takes each settlement once (a ticket closed already is left).
 *
 * Two ways in: a pass that ended without its worker (RunCoordinator::settleDeadWorker: settleGuard, before the guard's
 * own orphan settlement at the worst, which takes what the ledger could not answer for), and the periodic run the
 * transport makes every minute (bin/go-ledger.php reconcile: reconcile).
 */
final class GoReconciler
{
    public function __construct(private readonly GoSocket $socket, private readonly ?string $storageDir = null) {}

    public static function fromEnv(): self
    {
        $storage = getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 5) . '/storage/scourjet';
        return new self(GoSocket::fromEnv(), (string) $storage);
    }

    /**
     * The tickets of $guard whose call went through the Go transport and whose process $alive says is gone, settled as
     * the ledger says. What was done to each (settled:N, released, busy: left for later); a ticket the ledger did not
     * answer for is not in it (the guard's own orphan settlement then counts it at its worst, as before the transport).
     *
     * @param \Closure(int): bool $alive
     * @return array<string, string>
     */
    public function settleGuard(SpendGuard $guard, \Closure $alive): array
    {
        $done = [];
        foreach ($guard->tickets() as $id => $t) {
            if (($t['via'] ?? null) !== 'go' || $alive((int) ($t['pid'] ?? 0))) { continue; }
            $c = $this->socket->json('POST', '/v1/ledger/claim', ['reservation_id' => (string) $id]);
            if ($c === null) { continue; }
            $done[(string) $id] = self::apply($guard, (string) $id, $c);
        }
        return $done;
    }

    /**
     * Every reservation the ledger holds open for more than $olderThan seconds whose owner process is gone (its pid and
     * start time), claimed and applied to its guard. Counts of what was done.
     *
     * @return array{open: int, alive: int, settled: int, released: int, busy: int, skipped: int}
     * @throws GoUnavailable when the ledger does not answer
     */
    public function reconcile(float $olderThan = 60.0): array
    {
        $n = ['open' => 0, 'alive' => 0, 'settled' => 0, 'released' => 0, 'busy' => 0, 'skipped' => 0];
        $open = $this->socket->json('GET', '/v1/ledger/open?older_than_s=' . rawurlencode((string) $olderThan), null, 15.0);
        if ($open === null) { throw new GoUnavailable('the Go transport\'s ledger did not answer'); }
        foreach ((array) ($open['open'] ?? []) as $r) {
            if (!is_array($r)) { continue; }
            $n['open']++;
            if (ProcessIdentity::alive((int) ($r['owner_pid'] ?? 0), (int) ($r['owner_start'] ?? 0))) { $n['alive']++; continue; }
            $file = (string) ($r['guard_file'] ?? '');
            if ($file === '') {
                // A reservation no guard holds is closed by the ledger itself when its call ends: nothing to apply here.
                $n['busy']++;
                continue;
            }
            $guard = $this->guardAt($file);
            if ($guard === null) { $n['skipped']++; continue; }
            $c = $this->socket->json('POST', '/v1/ledger/claim', ['reservation_id' => (string) $r['id']]);
            if ($c === null) { $n['skipped']++; continue; }
            $did = self::apply($guard, (string) ($r['ticket'] ?? $r['id']), $c);
            $n[str_starts_with($did, 'settled') ? 'settled' : $did]++;
        }
        return $n;
    }

    /** The spend guard at $file, only under the storage's guards directory (a path from the ledger is checked, never trusted). */
    private function guardAt(string $file): ?SpendGuard
    {
        $root = $this->storageDir !== null ? realpath(rtrim($this->storageDir, '/') . '/guards') : false;
        $real = realpath($file);
        if ($root === false || $real === false || !str_starts_with($real, $root . '/') || !str_ends_with($real, '.json')) {
            error_log('SJ go ledger: a reservation names a guard outside the storage\'s guards (' . basename($file) . '): left open');
            return null;
        }
        return new SpendGuard($real);
    }

    /** @param array<string, mixed> $c the ledger's answer to a claim */
    private static function apply(SpendGuard $guard, string $ticket, array $c): string
    {
        switch ((string) ($c['state'] ?? '')) {
            case 'settled':
                $guard->settle($ticket, max(0, (int) ($c['charged'] ?? 0)));
                return 'settled:' . (int) ($c['charged'] ?? 0);
            case 'released':
                $guard->release($ticket);
                return 'released';
            default:
                return 'busy';
        }
    }

    /**
     * The pass's cancel, committed in the Go transport before its worker is killed (no send of it starts after; its queued
     * calls are dropped, its sends out finish so their credits are known). Only with the parked go_transport on; a
     * transport that does not answer changes nothing (the kill stops the pass, its calls end with their caller).
     */
    public static function cancelPass(string $runId, string $reason, ?GoSocket $socket = null): bool
    {
        if (!\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Http\TransportFactory::GO_SWITCH)) { return false; }
        return ($socket ?? GoSocket::fromEnv())->cancelPass($runId, $reason);
    }
}
