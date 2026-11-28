<?php
namespace App\Lib\Local\Container;

use App\Lib\Clock;

/**
 * The self-hosted container's process supervisor (bin/scourjet-serve.php runs it under tini, which reaps the orphans).
 * One container, one process namespace, because Stop finds a pass's worker through /proc (RunCoordinator::killWorker).
 *
 * It starts the services in order (PHP-FPM, then nginx) and runs the scheduler itself: `bin/scourjet-scheduler.php` on
 * the wall clock's multiples of the interval (every 15 minutes: :00, :15, :30, :45, as cron would), one tick at a time (a
 * tick still running when the next is due makes that one skip). A tick that fails is logged and the next one runs.
 *
 * A service that dies stops the container (exit 1): Docker's restart policy starts it again, and the UI never looks
 * healthy while part of it is gone. The scheduler is part of this process, so it cannot die on its own.
 *
 * On SIGTERM (docker stop), SIGINT or SIGQUIT, in this order:
 *   1. quiesce: nothing new may start (maintenance on, with the stop's own note, unless it is on already);
 *   2. a scheduler tick in flight finishes (up to tick_grace seconds), else it is stopped;
 *   3. passes and planners get SIGTERM, and SIGKILL after pass_grace seconds (a pass deep in a network call defers a TERM);
 *      pass ends and failure records may finish for up to worker_grace seconds, then they are killed too. The runs they
 *      leave are marked interrupted, retryable, by `scourjet runs:reconcile` at the next start;
 *   4. the services, last started first: nginx, then PHP-FPM, each with its graceful stop signal, then SIGKILL after
 *      web_grace seconds.
 * The defaults (5 + 5 + 30 + 2 x 8 seconds at most) stay under compose.yaml's stop_grace_period of 60 seconds.
 */
final class Supervisor
{
    public const DEFAULT_INTERVAL = 900;

    /** @var array<string, int> service => process id, while it runs */
    private array $running = [];
    private ?int $tickPid = null;
    private int $tickStartedAt = 0;
    private bool $stopAsked = false;
    private string $why = '';
    /** @var callable(): void */
    private $quiesce;
    /** @var callable(): list<array{pid: int, kind: string}> */
    private $workers;
    /** @var callable(string): void */
    private $log;

    /**
     * @param array<string, list<string>> $services name => argv (argv[0] an absolute path), started in this order
     * @param ?list<string> $tick the scheduler's argv (null: no scheduler)
     * @param callable(): void $quiesce makes sure nothing new starts (maintenance on)
     * @param callable(): list<array{pid: int, kind: string}> $workers the workers alive (Workers::alive)
     * @param callable(string): void $log one line
     * @param array{interval?: int, tick_grace?: int, pass_grace?: int, worker_grace?: int, web_grace?: int} $limits seconds
     * @param array<string, int> $stopSignals service => the signal that stops it gracefully (SIGTERM when not named)
     */
    public function __construct(
        private readonly array $services,
        private readonly ?array $tick,
        callable $quiesce,
        callable $workers,
        callable $log,
        private readonly array $limits = [],
        private readonly array $stopSignals = [],
    ) {
        $this->quiesce = $quiesce;
        $this->workers = $workers;
        $this->log = $log;
    }

    /** The next scheduler slot after $now: the next multiple of $interval seconds on the wall clock. */
    public static function nextSlot(int $now, int $interval): int
    {
        return (intdiv($now, $interval) + 1) * $interval;
    }

    /** Runs until a stop signal or a service's death. @return int the container's exit code */
    public function run(): int
    {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $sig) {
            pcntl_signal($sig, function (int $s): void {
                if (!$this->stopAsked) { $this->stopAsked = true; $this->why = 'signal ' . $s; }
            });
        }
        pcntl_signal(SIGHUP, SIG_IGN);

        foreach ($this->services as $name => $argv) {
            $pid = $this->spawn($argv);
            if ($pid === null) {
                $this->say('could not start ' . $name);
                return $this->shutdown(1);
            }
            $this->running[$name] = $pid;
            $this->say('started ' . $name . ' (process ' . $pid . ')');
        }

        $interval = $this->limit('interval', self::DEFAULT_INTERVAL);
        $next = $this->tick !== null && $interval > 0 ? self::nextSlot(Clock::now(), $interval) : PHP_INT_MAX;
        if ($next !== PHP_INT_MAX) { $this->say('the scheduler runs every ' . $interval . ' seconds, next at ' . gmdate('H:i:s', $next) . ' UTC'); }
        $code = 0;
        while (!$this->stopAsked) {
            $dead = $this->reap();
            if ($dead !== null) {
                $this->why = $dead;
                $code = 1;
                break;
            }
            $now = Clock::now();
            if ($now >= $next) {
                if ($this->tickPid === null) {
                    $this->tickPid = $this->spawn($this->tick ?? []);
                    $this->tickStartedAt = $now;
                    if ($this->tickPid === null) { $this->say('could not start the scheduler tick'); }
                } else {
                    $this->say('scheduler: the tick started at ' . gmdate('H:i:s', $this->tickStartedAt) . ' UTC is still running, this one is skipped');
                }
                $next = self::nextSlot($now, $interval);
            }
            usleep(200000);
        }
        return $this->shutdown($code);
    }

    /** Reaps the children that ended. @return ?string why to stop (a service died), else null */
    private function reap(): ?string
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            if ($pid === $this->tickPid) {
                $this->tickPid = null;
                if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) { $this->say('scheduler: the tick ended with ' . self::statusWords($status)); }
                continue;
            }
            $name = array_search($pid, $this->running, true);
            if ($name !== false) {
                unset($this->running[$name]);
                return $name . ' stopped on its own (' . self::statusWords($status) . ')';
            }
        }
        return null;
    }

    private function shutdown(int $code): int
    {
        $this->say('stopping' . ($this->why !== '' ? ' (' . $this->why . ')' : ''));
        try {
            ($this->quiesce)();
        } catch (\Throwable $e) {
            $this->say('could not turn maintenance on: ' . $e->getMessage());
        }

        if ($this->tickPid !== null) {
            $this->say('waiting for the scheduler tick to finish');
            if (!$this->waitChildren([$this->tickPid], $this->limit('tick_grace', 5))) {
                @posix_kill($this->tickPid, SIGTERM);
                $this->waitChildren([$this->tickPid], 2) || @posix_kill($this->tickPid, SIGKILL);
                $this->waitChildren([$this->tickPid], 1);
            }
            $this->tickPid = null;
        }

        $this->stopWorkers();

        foreach (array_reverse(array_keys($this->running)) as $name) {
            $pid = $this->running[$name];
            @posix_kill($pid, $this->stopSignals[$name] ?? SIGTERM);
            if (!$this->waitChildren([$pid], $this->limit('web_grace', 8))) {
                $this->say($name . ' did not stop in time: killed');
                @posix_kill($pid, SIGKILL);
                $this->waitChildren([$pid], 2);
            }
            unset($this->running[$name]);
            $this->say('stopped ' . $name);
        }
        $this->say('stopped');
        return $code;
    }

    /** Passes and planners: TERM, then KILL; pass ends and failure records finish, within the grace. */
    private function stopWorkers(): void
    {
        $list = ($this->workers)();
        if ($list === []) { return; }
        $kinds = array_count_values(array_column($list, 'kind'));
        $this->say('stopping the workers: ' . implode(', ', array_map(static fn(string $k, int $n): string => $n . ' ' . $k, array_keys($kinds), $kinds)));
        $hard = [Workers::PASS, Workers::PLAN];
        foreach ($list as $w) {
            if (in_array($w['kind'], $hard, true)) { @posix_kill($w['pid'], SIGTERM); }
        }
        $start = Clock::micro();
        $passGrace = $this->limit('pass_grace', 5);
        $grace = max($passGrace, $this->limit('worker_grace', 30));
        $killedHard = false;
        while (($left = ($this->workers)()) !== []) {
            $waited = Clock::micro() - $start;
            if (!$killedHard && $waited >= $passGrace) {
                foreach ($left as $w) {
                    if (in_array($w['kind'], $hard, true)) { @posix_kill($w['pid'], SIGKILL); }
                }
                $killedHard = true;
            }
            if ($waited >= $grace) {
                foreach ($left as $w) { @posix_kill($w['pid'], SIGKILL); }
                $this->say('killed ' . count($left) . ' worker' . (count($left) === 1 ? '' : 's') . ' still running after ' . $grace . ' seconds');
                usleep(200000);
                return;
            }
            usleep(100000);
        }
        $this->say('the workers stopped');
    }

    /** Waits for children of this process to end, up to $seconds. @param list<int> $pids @return bool whether all ended */
    private function waitChildren(array $pids, int $seconds): bool
    {
        $left = array_fill_keys($pids, true);
        $deadline = Clock::micro() + $seconds;
        while ($left !== []) {
            foreach (array_keys($left) as $pid) {
                $r = pcntl_waitpid($pid, $status, WNOHANG);
                if ($r === $pid || $r === -1) { unset($left[$pid]); }
            }
            if ($left === []) { return true; }
            if (Clock::micro() >= $deadline) { return false; }
            usleep(50000);
        }
        return true;
    }

    /** Starts $argv as a child in a session of its own (a terminal's ^C reaches only this process). @param list<string> $argv */
    private function spawn(array $argv): ?int
    {
        if ($argv === []) { return null; }
        $pid = pcntl_fork();
        if ($pid === -1) { return null; }
        if ($pid === 0) {
            foreach ([SIGTERM, SIGINT, SIGQUIT, SIGHUP] as $sig) { pcntl_signal($sig, SIG_DFL); }
            @posix_setsid();
            @pcntl_exec($argv[0], array_slice($argv, 1));
            fwrite(STDERR, 'scourjet: could not run ' . $argv[0] . "\n");
            posix_kill(getmypid(), SIGKILL);
            exit(127);
        }
        return $pid;
    }

    private function limit(string $name, int $default): int
    {
        return max(0, (int) ($this->limits[$name] ?? $default));
    }

    private function say(string $line): void
    {
        ($this->log)($line);
    }

    public static function statusWords(int $status): string
    {
        if (pcntl_wifexited($status)) { return 'exit ' . pcntl_wexitstatus($status); }
        if (pcntl_wifsignaled($status)) { return 'signal ' . pcntl_wtermsig($status); }
        return 'status ' . $status;
    }
}
