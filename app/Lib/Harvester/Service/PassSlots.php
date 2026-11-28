<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\HarvesterConfig;

/**
 * How many passes may run at once: on this server, and for one account (a workspace). Each pass
 * is its own background PHP process (bin/scourjet-run.php), so on a machine shared with another
 * site these numbers cap ScourJet's worker processes. 0 means no limit, the default: nothing
 * changes unless a limit is set (harvester.yml worker.max_passes_per_server and
 * max_passes_per_account, or SCOURJET_MAX_PASSES_PER_SERVER and SCOURJET_MAX_PASSES_PER_ACCOUNT).
 *
 * A pass counts while its run is queued or running and has shown activity in the last
 * STALE_SECONDS (as RunCoordinator::reapStaleRuns judges a dead worker), so a dead worker does
 * not hold a slot. Between the check and the moment the new run is saved as queued, a slot is
 * held by a reservation (at most RESERVATION_SECONDS), so two searches started at the same
 * moment cannot both take the last slot.
 *
 * A search that finds no free slot is not started: SearchLoop marks it queued and lists it here
 * (oldest first); it starts when a pass ends (SearchLoop drains the list after its lock) or at
 * the next scheduler tick. A search waiting in the list goes before one asking later, so a
 * search running pass after pass does not keep the slot from one that waits.
 *
 * Its own file lock (locks/pass-slots.lock) is a leaf: nothing else is locked inside it.
 */
final class PassSlots
{
    public const SERVER_ENV = 'SCOURJET_MAX_PASSES_PER_SERVER';
    public const ACCOUNT_ENV = 'SCOURJET_MAX_PASSES_PER_ACCOUNT';
    /** A run with no event for this long is a dead worker's (RunCoordinator::reapStaleRuns' default). */
    public const STALE_SECONDS = 600;
    /** How long a reservation holds a slot before the new run must exist. */
    public const RESERVATION_SECONDS = 120;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(string): ?string $workspaceOf the workspace (account) of a dataset, null when unknown
     */
    public function __construct(
        public readonly int $perServer,
        public readonly int $perAccount,
        private readonly string $storageDir,
        private readonly \Closure $workspaceOf,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** The limits harvester.yml and the environment set; null when neither sets one (no limit at all). */
    public static function fromConfig(HarvesterConfig $config, string $storageDir, \Closure $workspaceOf): ?self
    {
        $server = $config->maxPassesPerServer();
        $account = $config->maxPassesPerAccount();
        return $server > 0 || $account > 0 ? new self($server, $account, $storageDir, $workspaceOf) : null;
    }

    /**
     * Holds a slot for the next pass of $datasetId, or says which limit is full.
     *
     * @return null|'server'|'account' null: a slot is held (release() it once the run is saved)
     */
    public function reserve(string $datasetId): ?string
    {
        return $this->withState(function (array &$s) use ($datasetId): ?string {
            $now = ($this->clock)();
            $full = $this->judge($s, $now, $datasetId, ($this->workspaceOf)($datasetId))['full'];
            if ($full !== null) {
                return $full;
            }
            $s['reserved'][$datasetId] = $now;
            unset($s['queued'][$datasetId]);
            return null;
        });
    }

    /**
     * What a new search of $workspace would get now, reserving nothing (the same judgement as
     * reserve()): the passes running on the server and for this account, the searches of this
     * account waiting for a slot, and null when it would start at once, or 'server'|'account' when
     * it would wait for a slot.
     *
     * @return array{perServer:int, perAccount:int, server:int, account:int, waiting:int, full:null|'server'|'account'}
     */
    public function outlook(?string $workspace): array
    {
        return $this->withState(function (array &$s) use ($workspace): array {
            $j = $this->judge($s, ($this->clock)(), '', $workspace);
            $waiting = 0;
            foreach (array_keys($s['queued']) as $id) {
                if ($workspace !== null && ($this->workspaceOf)((string) $id) === $workspace) { $waiting++; }
            }
            return ['perServer' => $this->perServer, 'perAccount' => $this->perAccount, 'server' => $j['server'],
                'account' => $j['account'], 'waiting' => $waiting, 'full' => $j['full']];
        });
    }

    /**
     * Whether a pass of $datasetId ('' for a search not made yet) of $workspace can start now: the
     * searches waiting longer go first, in their order; each takes a slot if one is free for it
     * (the server's, and its account's), and this one gets what is left.
     *
     * @return array{full:null|'server'|'account', server:int, account:int} server and account: the
     *         passes running now (before the waiting ones are counted in)
     */
    private function judge(array &$s, int $now, string $datasetId, ?string $workspace): array
    {
        $active = $this->activeDatasets($now, $s, $datasetId);   // dataset id => true, this one left out
        $mySince = $datasetId !== '' ? (int) ($s['queued'][$datasetId]['since'] ?? PHP_INT_MAX) : PHP_INT_MAX;
        $ahead = array_filter($s['queued'], static fn(array $q, string $id): bool => $id !== $datasetId && (int) $q['since'] < $mySince, ARRAY_FILTER_USE_BOTH);
        uasort($ahead, static fn(array $a, array $b): int => (int) $a['since'] <=> (int) $b['since']);
        $server = count($active);
        $perWs = [];
        foreach (array_keys($active) as $id) { $ws = ($this->workspaceOf)((string) $id) ?? ''; $perWs[$ws] = ($perWs[$ws] ?? 0) + 1; }
        $running = ['server' => $server, 'account' => $workspace !== null ? ($perWs[$workspace] ?? 0) : 0];
        foreach (array_keys($ahead) as $id) {
            $ws = ($this->workspaceOf)((string) $id) ?? '';
            if ($this->perServer > 0 && $server >= $this->perServer) { break; }
            if ($this->perAccount > 0 && ($perWs[$ws] ?? 0) >= $this->perAccount) { continue; }
            $server++;
            $perWs[$ws] = ($perWs[$ws] ?? 0) + 1;
        }
        if ($this->perServer > 0 && $server >= $this->perServer) {
            return ['full' => 'server'] + $running;
        }
        if ($this->perAccount > 0 && $workspace !== null && ($perWs[$workspace] ?? 0) >= $this->perAccount) {
            return ['full' => 'account'] + $running;
        }
        return ['full' => null] + $running;
    }

    /** The run is saved (or the start failed): the reservation goes. */
    public function release(string $datasetId): void
    {
        $this->withState(function (array &$s) use ($datasetId): void { unset($s['reserved'][$datasetId]); });
    }

    /** Lists $datasetId as waiting for a slot ('server' or 'account'), keeping its place if it waits already. */
    public function enqueue(string $datasetId, string $by): void
    {
        $this->withState(function (array &$s) use ($datasetId, $by): void {
            $s['queued'][$datasetId] = ['since' => (int) ($s['queued'][$datasetId]['since'] ?? ($this->clock)()), 'by' => $by];
        });
    }

    public function dequeue(string $datasetId): void
    {
        $this->withState(function (array &$s) use ($datasetId): void { unset($s['queued'][$datasetId]); });
    }

    /** @return list<string> the searches waiting for a slot, oldest first */
    public function queued(): array
    {
        return $this->withState(function (array &$s): array {
            $q = $s['queued'];
            uasort($q, static fn(array $a, array $b): int => (int) $a['since'] <=> (int) $b['since']);
            return array_map('strval', array_keys($q));
        });
    }

    /** @return array<string, true> the datasets with a live pass or a fresh reservation, $except left out */
    private function activeDatasets(int $now, array &$s, string $except): array
    {
        $out = [];
        foreach (glob(rtrim($this->storageDir, '/') . '/runs/*.json') ?: [] as $f) {
            $r = json_decode((string) @file_get_contents($f), true);
            if (!is_array($r) || !in_array($r['status'] ?? '', ['queued', 'running'], true)) { continue; }
            $ds = (string) ($r['datasetId'] ?? '');
            if ($ds === '' || $ds === $except) { continue; }
            $last = $this->lastEventTime((string) ($r['id'] ?? '')) ?? (strtotime((string) ($r['startedAt'] ?? ''), Clock::now()) ?: null);
            if ($last !== null && $now - $last <= self::STALE_SECONDS) { $out[$ds] = true; }
        }
        foreach ($s['reserved'] as $ds => $at) {
            if ($now - (int) $at > self::RESERVATION_SECONDS) { unset($s['reserved'][$ds]); continue; }
            if ((string) $ds !== $except) { $out[(string) $ds] = true; }
        }
        return $out;
    }

    /** The time of a run's newest event: the last line of its events file. */
    private function lastEventTime(string $runId): ?int
    {
        $f = rtrim($this->storageDir, '/') . '/events/' . $runId . '.events.jsonl';
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $runId) || !is_file($f)) { return null; }
        $h = @fopen($f, 'r');
        if ($h === false) { return null; }
        $size = (int) (fstat($h)['size'] ?? 0);
        fseek($h, max(0, $size - 16384));
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) stream_get_contents($h)))));
        fclose($h);
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $d = json_decode($lines[$i], true);
            if (is_array($d) && !empty($d['ts'])) { return strtotime((string) $d['ts'], Clock::now()) ?: null; }
        }
        return null;
    }

    /** Runs $fn on the state file (reserved, queued) under its lock, and writes it back. */
    private function withState(callable $fn): mixed
    {
        $dir = rtrim($this->storageDir, '/') . '/locks';
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        $h = fopen($dir . '/pass-slots.lock', 'ce');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the pass slots.');
        }
        try {
            $file = $dir . '/pass-slots.json';
            $s = json_decode((string) @file_get_contents($file), true);
            $s = ['reserved' => (array) ($s['reserved'] ?? []), 'queued' => (array) ($s['queued'] ?? [])];
            $before = $s;
            $result = $fn($s);
            if ($s !== $before) {
                $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
                file_put_contents($tmp, json_encode($s));
                rename($tmp, $file);
            }
            return $result;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
