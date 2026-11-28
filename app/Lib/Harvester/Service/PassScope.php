<?php
namespace App\Lib\Harvester\Service;

/**
 * A pass worker in a systemd scope of its own, scourjet-pass-<run id>.scope in scourjet.slice, out of the cgroup of
 * whoever started it. Passes are started from PHP-FPM's workers, so they are in php<version>-fpm.service's cgroup, and a
 * restart of PHP-FPM stops every process there (KillMode=control-group). In a scope of its own a pass keeps running, under
 * the same slice's caps. The pass is started as before and only then moved: its process, parent, command line and
 * environment are the same, so Stop, the reaper (both signal its process: RunCoordinator::killWorker), the pass limits
 * (PassSlots counts runs, not processes) and `pgrep -f '^php .*scourjet-run.php'` find it as before.
 *
 * On when SCOURJET_PASS_SCOPE=1. deploy/production/setup-server.sh writes that line in a new env file, and installs the
 * helper and its sudo rule: `sudo -n /usr/local/sbin/scourjet-pass-scope <run id> <process id>`, the one command the app's
 * user may run as root, checks that the process is that user's worker of that run and asks systemd to move it. Off, or
 * when the helper fails, the pass runs where it started, as before, and this process's error log says so once (off: on a
 * hosted production server only, where the runbook turns it on).
 */
final class PassScope
{
    public const ENV = 'SCOURJET_PASS_SCOPE';
    public const HELPER = '/usr/local/sbin/scourjet-pass-scope';
    public const COMMAND = ['/usr/bin/sudo', '-n', self::HELPER];
    /** How long the helper may take: it waits for systemd 2 seconds at most itself. */
    private const TIMEOUT_MS = 5000;
    /** How long the started process may take to become the worker (the shell's exec, about a millisecond). */
    private const EXEC_WAIT_MS = 1000;

    /** @var array<string, self> one per setting in this process, so each thing is said once a process */
    private static array $shared = [];
    /** @var array<string, true> */
    private array $said = [];

    /**
     * @param list<string> $command the helper's command line, before its two arguments
     * @param ?\Closure(list<string>): array{0:int, 1:string} $run runs a command line, its exit code and output (default: runCommand)
     * @param ?\Closure(string): void $log default error_log
     * @param bool $sayOff off: say so (once)
     */
    public function __construct(
        private readonly bool $on,
        private readonly array $command = self::COMMAND,
        private readonly ?\Closure $run = null,
        private readonly ?\Closure $log = null,
        private readonly bool $sayOff = false,
    ) {}

    /** This process's, from the environment. */
    public static function shared(): self
    {
        $on = trim((string) getenv(self::ENV)) === '1';
        $sayOff = !$on && \App\Lib\Account\Edition::isHosted() && \App\Lib\Production\AppMode::isProduction();
        return self::$shared[($on ? 'on' : 'off') . ($sayOff ? '-said' : '')] ??= new self($on, sayOff: $sayOff);
    }

    public function on(): bool { return $this->on; }

    /**
     * Moves the worker of pass $runId, process $pid as DetachedProcess started it, into its own scope.
     * Whether it is in it now.
     */
    public function adopt(string $runId, ?int $pid): bool
    {
        if (!$this->on) {
            if ($this->sayOff) {
                $this->sayOnce('off', 'SJ pass scope: off (' . self::ENV . ' is not 1): the passes this process starts stay in its cgroup,'
                    . ' and a restart of PHP-FPM stops the ones PHP-FPM started (deploy/production/README.md, "Pass scopes").');
            }
            return false;
        }
        if ($pid === null || $pid <= 1) { return false; }   // nothing started: its run is reaped as a dead worker's
        if ($this->awaitWorker($runId, $pid) === false) { return false; }   // ended already: nothing to move
        $argv = [...$this->command, $runId, (string) $pid];
        [$code, $out] = ($this->run ?? self::runCommand(...))($argv);
        if ($code === 0) { return true; }
        $this->sayOnce('failed', "SJ pass scope: pass {$runId} (process {$pid}) stays in the cgroup it started in, so a restart of PHP-FPM"
            . ' stops it if PHP-FPM started it: ' . implode(' ', $argv) . " exited {$code}" . ($out !== '' ? ': ' . mb_substr($out, 0, 300) : '')
            . ' (said once a process; every pass tries again)');
        return false;
    }

    /**
     * Until process $pid is run $runId's worker (the shell that started it has exec'd it), a second at most.
     * True: it is; false: it ended already (no process, or a zombie); null: not known (no /proc, or not
     * the worker after a second: the helper says why).
     */
    private function awaitWorker(string $runId, int $pid): ?bool
    {
        if (!is_dir('/proc/self')) { return null; }
        $until = hrtime(true) + self::EXEC_WAIT_MS * 1_000_000;   // monotonic: a duration, not the time
        do {
            $c = @file_get_contents("/proc/{$pid}/cmdline");
            if (!is_string($c)) { return false; }
            if (RunCoordinator::workerOf($c, $runId)) { return true; }
            // Empty: a zombie's, or for an instant while the process execs.
            if ($c === '' && self::zombie($pid)) { return false; }
            usleep(2000);
        } while (hrtime(true) < $until);
        return null;
    }

    /** Whether process $pid has ended (a zombie waiting for its parent, or gone). */
    private static function zombie(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (!is_string($stat) || ($at = strrpos($stat, ')')) === false) { return true; }
        return in_array(substr($stat, $at + 2, 1), ['Z', 'X'], true);
    }

    private function sayOnce(string $what, string $line): void
    {
        if (isset($this->said[$what])) { return; }
        $this->said[$what] = true;
        $this->log !== null ? ($this->log)($line) : error_log($line);
    }

    /**
     * Runs $argv with no shell, an environment of PATH alone (and the test suite's network guard) and no input; waits
     * TIMEOUT_MS at most (then kills it: 124).
     *
     * @param list<string> $argv
     * @return array{0:int, 1:string} the exit code and what it printed (stdout and stderr)
     */
    public static function runCommand(array $argv, int $timeoutMs = self::TIMEOUT_MS): array
    {
        $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, '/',
            \App\Lib\Net\NoNetwork::childEnv(['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C']));
        if (!is_resource($p)) { return [127, 'could not start ' . $argv[0]]; }
        stream_set_blocking($pipes[1], false);
        $out = '';
        $until = hrtime(true) + $timeoutMs * 1_000_000;
        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $s = proc_get_status($p);
            if (!$s['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                proc_close($p);
                return [(int) $s['exitcode'], trim($out)];
            }
            if (hrtime(true) >= $until) {
                proc_terminate($p, 9);
                fclose($pipes[1]);
                proc_close($p);
                return [124, trim($out . ' (no answer in ' . $timeoutMs . ' ms)')];
            }
            usleep(5000);
        }
    }
}
