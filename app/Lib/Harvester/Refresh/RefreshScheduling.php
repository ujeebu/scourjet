<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, RunStatus, SearchState};
use App\Lib\Harvester\Service\{RunService, ScheduledRuns, SearchLoop};

/**
 * The PHP side of the Go scheduler (go/internal/schedule, Go step 5; bin/scourjet-refresh.php): Go owns the timers (slots,
 * jitter, the lease that keeps two starts apart, retries), PHP the meaning: which datasets have a schedule, whether a dataset
 * may start now, how a refresh starts (through the search loop, so the pass caps per server and account, the limits, the
 * approvals and the workbook stream all apply), and what one costs.
 *
 * - schedules(): every dataset with a schedule on, with its schedule, its last run's start, whether a search of it is
 *   active and a refresh's estimate; each call also says the Go scheduler is alive (a heartbeat), so the cron scheduler leaves
 *   the schedules to it (goOwnsSchedules) while the switch is on;
 * - start(): the refresh of one occurrence, once: the same occurrence asked again answers what it became the first time.
 */
final class RefreshScheduling
{
    /** The heartbeat file, in the refresh folder: written each time the Go scheduler asks for the schedules. */
    public const HEARTBEAT = 'go-scheduler.alive';
    /** How long the heartbeat holds: past it, the cron scheduler fires the schedules itself again. */
    public const HEARTBEAT_SECONDS = 600;

    public function __construct(private readonly RunService $svc, private readonly RefreshStore $store) {}

    /** The service's, when it keeps refresh sessions; null otherwise. */
    public static function of(RunService $svc): ?self
    {
        $r = $svc->refresh();
        return $r !== null ? new self($svc, $r->store()) : null;
    }

    /**
     * Whether the Go scheduler fires the schedules: the switch is on and it asked for them within HEARTBEAT_SECONDS. The cron
     * scheduler (bin/scourjet-scheduler.php) fires them otherwise, as before.
     */
    public static function goOwnsSchedules(string $refreshDir, ?int $now = null): bool
    {
        if (!RefreshSessions::on()) { return false; }
        $at = @filemtime(rtrim($refreshDir, '/') . '/' . self::HEARTBEAT);
        return $at !== false && ($now ?? Clock::now()) - $at <= self::HEARTBEAT_SECONDS;
    }

    /**
     * Every dataset whose schedule is on, for the Go scheduler: the switch's state, and per dataset its id, workspace,
     * schedule (frequency, HH:MM, IANA timezone: UTC unless the schedule names one), its last run's start (manual or scheduled:
     * the slot it covers), whether a search of it is active now, and what a refresh of it is expected to cost.
     *
     * @param list<string> $datasetIds every dataset of the storage
     * @return array{on: bool, at: string, schedules: list<array<string, mixed>>}
     */
    public function schedules(array $datasetIds): array
    {
        @mkdir($this->store->dir(), 0775, true);
        @touch(rtrim($this->store->dir(), '/') . '/' . self::HEARTBEAT, Clock::now());
        $out = [];
        foreach ($datasetIds as $id) {
            try {
                $ds = $this->svc->getDataset($id);
            } catch (\Throwable) {
                continue;
            }
            $s = (array) ($ds->schedule ?? []);
            if (empty($s['enabled'])) { continue; }
            $runs = $this->svc->runs($id);
            $last = null;
            $active = false;
            foreach ($runs as $r) {
                if (is_string($r->startedAt) && ($last === null || strcmp($r->startedAt, $last) > 0)) { $last = $r->startedAt; }
                if (in_array($r->status, [RunStatus::Running, RunStatus::Queued], true)) { $active = true; }
            }
            $status = (string) ($ds->search['status'] ?? '');
            $out[] = [
                'dataset' => $id,
                'workspace' => $ds->workspaceId,
                'frequency' => strtolower((string) ($s['frequency'] ?? 'weekly')),
                'time' => (string) ($s['time'] ?? '09:00'),
                'timezone' => is_string($s['timezone'] ?? null) && $s['timezone'] !== '' ? $s['timezone'] : 'UTC',
                'last_run_at' => $last,
                'active' => $active || in_array($status, ['planning', 'running', 'paused', 'waiting'], true),
                'estimate' => self::estimate($this->svc, $ds),
            ];
        }
        return ['on' => RefreshSessions::on(), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'schedules' => $out];
    }

    /**
     * Start the refresh of occurrence $occurrence of $datasetId's schedule, once: a search that is active, busy (the person's
     * to decide: paused, waiting) or out of its monthly AI budget is not started, and that is the answer remembered; an error
     * is not remembered, so the occurrence can be tried again.
     *
     * @return array{result: string, dataset: string, occurrence: string, at: string, search?: string, status?: string, already?: bool}
     */
    public function start(string $datasetId, string $occurrence): array
    {
        if (preg_match('/^[A-Za-z0-9:._-]{1,128}$/', $occurrence) !== 1) { throw new \InvalidArgumentException('not an occurrence id'); }
        $this->svc->getDataset($datasetId);   // an unknown dataset throws
        return $this->store->onceForOccurrence($datasetId, $occurrence, function () use ($datasetId, $occurrence): array {
            $result = (new ScheduledRuns($this->svc))->startNow($datasetId, $occurrence);
            $state = $this->svc->getDataset($datasetId)->search;
            return ['result' => $result, 'dataset' => $datasetId, 'occurrence' => $occurrence, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]
                + ($result === 'started' && isset($state['id']) ? ['search' => (string) $state['id'], 'status' => (string) ($state['status'] ?? '')] : []);
        });
    }

    /**
     * What a refresh of $ds is expected to cost, from its own last runs: the pages of the listings its rows came from
     * (read again first) at what its runs paid a page and its reading AI a page; the run's credit limit caps it with the
     * discovery that follows, as any run (its saved limits). What its last refresh took, when one ran.
     *
     * @return array{pages: int, sources: int, credits: ?int, ai_usd: ?float, cap_credits: int, last_credits: ?float, from_runs: int}
     */
    public static function estimate(RunService $svc, Dataset $ds): array
    {
        $pages = [];
        $hosts = [];
        foreach ($svc->rows($ds->id) as $r) {
            foreach (Snapshot::row($r)['sources'] as $s) {
                if (!in_array($s['kind'] ?? '', [Snapshot::LISTING, Snapshot::OWN], true)) { continue; }
                $pages[(string) $s['url']] = true;
                $hosts[(string) ($s['host'] ?? '')] = true;
            }
        }
        $credits = 0.0;
        $read = 0;
        $ai = 0.0;
        $runs = 0;
        foreach ($svc->runs($ds->id) as $run) {
            $p = (int) ($run->summary['pages'] ?? 0);
            if ($p <= 0) { continue; }
            $credits += (float) ($run->summary['credits'] ?? 0);
            $ai += (float) ($run->summary['llmUsd'] ?? 0);
            $read += $p;
            $runs++;
        }
        $n = count($pages);
        $cap = (int) (SearchLoop::limitsOfBudget($ds->budget)['max_credits'] ?? SearchState::defaultLimits()['max_credits']);
        $last = null;
        $set = $svc->refresh()?->latest($ds->id);
        if (is_array($set) && isset($set['credits'])) { $last = (float) $set['credits']; }
        return [
            'pages' => $n,
            'sources' => count($hosts),
            'credits' => $read > 0 ? (int) round($n * $credits / $read) : null,
            'ai_usd' => $read > 0 ? round($n * $ai / $read, 3) : null,
            'cap_credits' => $cap,
            'last_credits' => $last,
            'from_runs' => $runs,
        ];
    }
}
