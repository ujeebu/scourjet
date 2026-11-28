<?php
namespace App\Lib\Production;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Run, RunStatus};

/**
 * What bin/hosted-health.php checks, one plain sentence per problem (never a secret, never an
 * account's email): the startup check's problems in production; the storage directory exists, is
 * writable and has room; no pass is queued or running with no event for too long (its worker has
 * died or hangs: RunCoordinator reaps such a pass only when its search is opened or ticked); in
 * the hosted edition, no AI charge is set aside as needs_review and none has waited for Ujeebu for
 * over an hour; Ujeebu's partner API answers its ping (only when a ping is given: the script gives
 * one when the real provider is configured, the tests never do); the newest successful pass is
 * recent enough. Reads only: nothing in the storage is changed except a probe file it writes and
 * removes to prove the directory is writable.
 */
final class HealthCheck
{
    /** @var callable():int */
    private $clock;

    /**
     * @param array{stuck_minutes?:int, max_pass_age_hours?:int, min_free_mb?:int, outbox_wait_minutes?:int} $limits
     * @param (callable():void)|null $ping throws when Ujeebu does not answer; null: not checked
     * @param (callable():array{verdict:string, status:int, message:string})|null $aiCheck the AI
     *        provider's answer about the edition's AI key (KeyResolver::aiKeyVerdict); null: not checked
     * @param (callable():array{free:float,total:float})|null $disk bytes free and total where the storage is, for a caller that must
     *        not depend on the machine's disk; null: the real disk (never anything else in production)
     * @param bool $verificationAsWarning the agent surface's verification said as a warning, not a problem: the deploy step's
     *        run (a deploy never fails on it); the cron's run keeps it a problem, so it mails
     */
    public function __construct(
        private readonly string $storageDir,
        private readonly bool $hosted,
        private readonly array $limits = [],
        private $ping = null,
        ?callable $clock = null,
        private $aiCheck = null,
        private readonly bool $verificationAsWarning = false,
        private $disk = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** @var list<string> what problems() could not decide (a check that could not run): said, never failing */
    private array $warnings = [];

    /** @return list<string> the warnings of the last problems() */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @var list<string> what the last problems() noted for the record: never a problem nor a warning (bin/hosted-health.php --verbose) */
    private array $info = [];

    /** @return list<string> the information lines of the last problems() */
    public function info(): array
    {
        return $this->info;
    }

    /** @return list<string> */
    public function problems(): array
    {
        $this->warnings = [];
        $this->info = [];
        $p = [];
        foreach (StartupCheck::problems() as $line) { $p[] = 'startup: ' . $line; }
        // Hosted: what a search needs that the startup check does not refuse to serve without.
        if ($this->hosted) {
            $h = $this->hostedOperations()->healthSearches($this->storageDir, $this->aiCheck, $p);
            $p = [...$p, ...$h['problems']];
            $this->warnings = [...$this->warnings, ...$h['warnings']];
        }
        $storage = $this->storageProblems();
        if ($storage !== []) { return [...$p, ...$storage]; }   // nothing else can be read
        // The content check's review and severe lines of the last 24 hours: warnings, so the daily mail shows them (review N1).
        $this->warnings = [...$this->warnings, ...$this->policyLines()];
        $p = [...$p, ...$this->workerProblems(), ...$this->passAgeProblems()];
        if ($this->hosted) {
            // The edition's own operations (billing, ledgers, its partner's ping, its agent surface): the overlay's checks.
            $o = $this->hostedOperations()->healthOperations($this->storageDir, $this->limits, $this->clock, $this->ping, $this->verificationAsWarning);
            $p = [...$p, ...$o['problems']];
            $this->warnings = [...$this->warnings, ...$o['warnings']];
            $this->info = [...$this->info, ...$o['info']];
        }
        return $p;
    }

    /** The hosted edition's checks (Edition\Operations): the overlay's, else none and a problem saying the overlay is missing. */
    private function hostedOperations(): \App\Lib\Edition\Operations
    {
        $ops = \App\Lib\Edition\Extensions::ofOverlay('operations');
        if ($ops instanceof \App\Lib\Edition\Operations) { return $ops; }
        $this->warnings[] = 'hosted: this tree has no hosted overlay (hosted/), so its own checks were not run.';
        return new \App\Lib\Edition\SelfHosted\NoOperations();
    }

    /** The most check ids a policy warning names; the rest are counted. */
    private const POLICY_IDS = 20;

    /**
     * The content check's decision log (<storage>/policy/decisions-YYYY-MM.jsonl) over the last 24 hours: the checks allowed
     * only for review (a refusal less sure than the threshold, a rule's hint, a language outside the eval) and the severe
     * lines (a refusal marked severe, sexual content involving minors), each a warning with its count and check ids, so the
     * daily mail shows them and they are read in the log by id. Nothing when there are none.
     * @return list<string>
     */
    private function policyLines(): array
    {
        $since = ($this->clock)() - 86400;
        $review = [];
        $severe = [];
        $files = glob($this->storageDir . '/policy/decisions-*.jsonl') ?: [];
        rsort($files);
        foreach (array_slice($files, 0, 2) as $f) {   // this month and the last: 24 hours reach back into it at most
            $h = @fopen($f, 'r');
            if ($h === false) { continue; }
            while (($raw = fgets($h)) !== false) {
                $l = json_decode($raw, true);
                if (!is_array($l) || !is_string($l['ts'] ?? null)) { continue; }
                $at = strtotime($l['ts'], ($this->clock)());
                if ($at === false || $at < $since) { continue; }
                $id = (string) ($l['request_id'] ?? '');
                if (($l['decision'] ?? '') === 'review') { $review[] = $id; }
                if (!empty($l['severe_signal']) || ($l['severity'] ?? '') === 'severe') { $severe[] = $id; }
            }
            fclose($h);
        }
        $out = [];
        foreach (['held for review' => $review, 'severe' => $severe] as $what => $ids) {
            if ($ids === []) { continue; }
            $n = count($ids);
            $shown = array_slice($ids, 0, self::POLICY_IDS);
            $out[] = 'content check: ' . $n . ' ' . ($n === 1 ? 'check' : 'checks') . ' ' . $what . ' in the last 24 hours (' . implode(', ', $shown)
                . ($n > count($shown) ? ' and ' . ($n - count($shown)) . ' more' : '') . '): read them in ' . $this->storageDir . '/policy by id';
        }
        return $out;
    }



    /** Test seam: SCOURJET_TEST_DISK="<free MB>/<total MB>" stands in for the disk. Read only when SCOURJET_TESTS=1 is set (the test bootstrap and the tests' own child processes set it) and the app is not in production or staging; otherwise ignored, so no environment can hide a full disk where it matters. */
    public const TEST_DISK_ENV = 'SCOURJET_TEST_DISK';

    /** @return array{free:float,total:float} bytes free and total where $dir is, as the disk says (or as the test seam says) */
    private function diskReading(string $dir): array
    {
        if ($this->disk !== null) {
            $r = ($this->disk)();
            return is_array($r) ? $r : [];
        }
        $seam = (string) getenv(self::TEST_DISK_ENV);
        if ($seam !== '' && getenv('SCOURJET_TESTS') === '1' && !AppMode::isProduction() && preg_match('~^(\d+)/(\d+)$~', $seam, $m)) {
            return ['free' => (float) $m[1] * 1048576, 'total' => (float) $m[2] * 1048576];
        }
        $free = @disk_free_space($dir);
        $total = @disk_total_space($dir);
        return is_float($free) && is_float($total) ? ['free' => $free, 'total' => $total] : [];
    }

    /** @return list<string> */
    private function storageProblems(): array
    {
        $d = rtrim($this->storageDir, '/');
        if (!is_dir($d)) { return ['storage: ' . $d . ' does not exist.']; }
        $probe = $d . '/.health-probe-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok') !== 2) { return ['storage: ' . $d . ' is not writable by this user.']; }
        @unlink($probe);
        $reading = $this->diskReading($d);
        $free = $reading['free'] ?? null;
        $total = $reading['total'] ?? null;
        $minMb = (int) ($this->limits['min_free_mb'] ?? 1024);
        if (is_float($free) && is_float($total) && $total > 0 && ($free < $minMb * 1048576 || $free / $total < 0.05)) {
            return [sprintf('storage: %d MB free (%.1f%% of the disk) where the storage is; below %d MB or 5%%.', (int) ($free / 1048576), 100 * $free / $total, $minMb)];
        }
        return [];
    }

    /** @return list<string> */
    private function workerProblems(): array
    {
        $now = ($this->clock)();
        $stuck = (int) ($this->limits['stuck_minutes'] ?? 15) * 60;
        $out = [];
        foreach ($this->runs() as $run) {
            if (!in_array($run->status, [RunStatus::Running, RunStatus::Queued], true)) { continue; }
            $last = $this->lastEventTime($run->id) ?? ($run->startedAt !== null ? (strtotime($run->startedAt, Clock::now()) ?: null) : null);
            if ($last === null || $now - $last < $stuck) { continue; }
            $out[] = sprintf('worker: pass %s of search %s has been %s with no event for %d minutes (its worker may be dead).',
                $run->id, $run->datasetId, $run->status->value, intdiv($now - $last, 60));
        }
        return $out;
    }

    /**
     * A pass that did its work: finished, or stopped on a limit the user set or a plain stop (time, credits,
     * rows, a plateau, paused or stopped by the user). Interrupted, failed or refused passes are not.
     */
    private static function endedWell(Run $r): bool
    {
        if ($r->status === RunStatus::Complete) { return true; }
        return $r->status === RunStatus::Halted && in_array((string) $r->haltReason,
            ['deadline', 'max_credits', 'target_rows', 'unproductive_sources', 'credit_cap', 'paused', 'cancelled', 'complete'], true);
    }

    /** @return list<string> */
    private function passAgeProblems(): array
    {
        $runs = $this->runs();
        if ($runs === []) { return []; }   // a new install: no pass yet is not a fault
        $newest = null;
        foreach ($runs as $r) {
            if (!self::endedWell($r)) { continue; }
            $t = strtotime((string) ($r->finishedAt ?? $r->startedAt ?? ''), Clock::now()) ?: null;
            if ($t !== null && ($newest === null || $t > $newest)) { $newest = $t; }
        }
        if ($newest === null) {
            // A first search still running has not ended yet: that is not a fault (a deploy during it said one).
            $running = count(array_filter($runs, static fn(Run $r): bool => in_array($r->status, [RunStatus::Running, RunStatus::Queued], true)));
            if ($running === count($runs)) { return []; }
            return ['passes: no pass has completed successfully (' . count($runs) . ' in the storage).'];
        }
        $age = ($this->clock)() - $newest;
        $max = (int) ($this->limits['max_pass_age_hours'] ?? 48);
        return $age > $max * 3600 ? [sprintf('passes: the last successful pass finished %d hours ago (more than %d).', intdiv($age, 3600), $max)] : [];
    }




    /** @return list<Run> */
    private function runs(): array
    {
        $out = [];
        foreach (glob(rtrim($this->storageDir, '/') . '/runs/*.json') ?: [] as $f) {
            $a = json_decode((string) @file_get_contents($f), true);
            if (!is_array($a)) { continue; }
            try { $out[] = Run::fromArray($a); } catch (\Throwable) {}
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
        fseek($h, max(0, $size - 65536));
        $tail = (string) stream_get_contents($h);
        fclose($h);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $tail))));
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $d = json_decode($lines[$i], true);
            if (is_array($d) && !empty($d['ts'])) { return strtotime((string) $d['ts'], Clock::now()) ?: null; }
        }
        return null;
    }
}
