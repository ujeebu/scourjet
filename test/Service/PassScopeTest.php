<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Run, RunStatus, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRunRepository;
use App\Lib\Harvester\Service\{PassScope, RunCoordinator, RunService, RunServiceFactory, SpawnRunDispatcher};
use App\Test\Production\TempDir;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;

/**
 * A pass in a systemd scope of its own, so a restart of PHP-FPM does not stop it (PassScope). The dispatcher starts the
 * pass as before, `php bin/scourjet-run.php <run id> <storage>` with no shell in between, and only then hands that very
 * process to `sudo -n /usr/local/sbin/scourjet-pass-scope <run id> <pid>`: its command line, parent and environment are
 * unchanged, so Stop, the reaper and the deploy script's `pgrep -f '^php .*scourjet-run.php'` find it as before. Off, or
 * when the helper fails, the pass runs where it started, said once a process. No real sudo or systemd here: the helper's
 * command is faked (the helper itself: SetupServerTest).
 */
#[RequiresFunction('posix_kill')]
final class PassScopeTest extends TestCase
{
    private const PREFIX = 'sj_passscope_';
    private string $dir;
    /** @var list<int> */
    private array $pids = [];
    private string|false $errorLog = false;
    private string|false $envBefore = false;

    protected function setUp(): void
    {
        $this->dir = TempDir::make(self::PREFIX);
        $this->errorLog = ini_set('error_log', $this->dir . '/php-errors.log');
        $this->envBefore = getenv(PassScope::ENV);
    }

    protected function tearDown(): void
    {
        foreach ($this->pids as $pid) {
            if ($pid > 1) { @posix_kill($pid, 9); }   // never 0 or -1 (a whole process group)
        }
        ini_set('error_log', (string) $this->errorLog);
        $this->envBefore === false ? putenv(PassScope::ENV) : putenv(PassScope::ENV . '=' . $this->envBefore);
        TempDir::remove($this->dir, self::PREFIX);
    }

    /** A pass worker that only sleeps, at <dir>/srv/releases/c1/bin/scourjet-run.php. */
    private function bin(): string
    {
        $bin = $this->dir . '/srv/releases/c1/bin/scourjet-run.php';
        @mkdir(dirname($bin), 0700, true);
        file_put_contents($bin, "<?php sleep(60);\n");
        return $bin;
    }

    private function dispatcher(PassScope $scope): SpawnRunDispatcher
    {
        @mkdir($this->dir . '/storage', 0700, true);
        return new SpawnRunDispatcher($this->bin(), $this->dir . '/storage', ['PATH' => dirname(PHP_BINARY) . ':' . (string) getenv('PATH')], $scope);
    }

    /** A helper's command faked: each command line it is given, and the answer. @param list<list<string>> $calls */
    private static function fake(array &$calls, int $code, string $out = ''): \Closure
    {
        return static function (array $argv) use (&$calls, $code, $out): array { $calls[] = $argv; return [$code, $out]; };
    }

    /** Whether process $pid runs (a zombie, or none, does not). */
    private static function alive(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (!is_string($stat)) { return false; }
        return !in_array(substr($stat, strrpos($stat, ')') + 2, 1), ['Z', 'X'], true);
    }

    /** /proc/<pid>/stat's parent process id. */
    private static function parentOf(int $pid): int
    {
        $stat = (string) @file_get_contents("/proc/{$pid}/stat");
        return (int) (explode(' ', substr($stat, strrpos($stat, ')') + 2))[1] ?? 0);
    }

    public function test_on_the_dispatcher_hands_the_pass_process_itself_to_the_helper_and_it_stays_findable(): void
    {
        $calls = [];
        $log = [];
        $scope = new PassScope(true, run: self::fake($calls, 0), log: static function (string $l) use (&$log): void { $log[] = $l; });
        $this->dispatcher($scope)->dispatch('r1a2b3c4');

        $this->assertCount(1, $calls);
        [$sudo, $n, $helper, $runId, $pid] = $calls[0];
        $this->assertSame(['/usr/bin/sudo', '-n', '/usr/local/sbin/scourjet-pass-scope', 'r1a2b3c4'], [$sudo, $n, $helper, $runId]);
        $this->assertSame(PassScope::COMMAND, [$sudo, $n, $helper]);
        $pid = (int) $pid;
        $this->pids[] = $pid;
        $this->assertTrue(self::alive($pid));
        // The process handed over is the worker itself, started by this process with no shell between them.
        $cmdline = (string) file_get_contents("/proc/{$pid}/cmdline");
        $this->assertSame(['php', $this->bin(), 'r1a2b3c4', $this->dir . '/storage'], explode("\0", rtrim($cmdline, "\0")));
        $this->assertSame(getmypid(), self::parentOf($pid));
        $this->assertTrue(RunCoordinator::workerOf($cmdline, 'r1a2b3c4'), 'Stop and the reaper find it by its command line');
        $this->assertMatchesRegularExpression('/^php .*scourjet-run.php/', str_replace("\0", ' ', $cmdline), 'so does the deploy script\'s pgrep -f');
        $this->assertSame([], $log, 'nothing said when it is in its scope');
    }

    public function test_when_the_helper_fails_the_pass_runs_where_it_started_said_once_a_process(): void
    {
        $calls = [];
        $log = [];
        $scope = new PassScope(true, run: self::fake($calls, 1, 'scourjet-pass-scope: systemd did not start scourjet-pass-r1.scope: Access denied'),
            log: static function (string $l) use (&$log): void { $log[] = $l; });
        $d = $this->dispatcher($scope);
        $d->dispatch('rfail0001');
        $d->dispatch('rfail0002');

        $this->assertCount(2, $calls, 'every pass tries again');
        foreach ($calls as $c) {
            $this->pids[] = (int) $c[4];
            $this->assertTrue(self::alive((int) $c[4]), 'the pass is started as before and keeps running');
        }
        $this->assertCount(1, $log, 'said once a process');
        $this->assertStringContainsString('SJ pass scope: pass rfail0001 (process ' . $calls[0][4] . ') stays in the cgroup it started in', $log[0]);
        $this->assertStringContainsString('/usr/bin/sudo -n /usr/local/sbin/scourjet-pass-scope rfail0001 ' . $calls[0][4] . ' exited 1: scourjet-pass-scope: systemd did not start', $log[0]);
    }

    public function test_off_the_pass_starts_as_before_and_the_helper_never_runs(): void
    {
        $calls = [];
        $log = [];
        $quiet = new PassScope(false, run: self::fake($calls, 0), log: static function (string $l) use (&$log): void { $log[] = $l; });
        $this->assertFalse($quiet->adopt('roff1', 12345));
        $said = new PassScope(false, run: self::fake($calls, 0), log: static function (string $l) use (&$log): void { $log[] = $l; }, sayOff: true);
        $d = $this->dispatcher($said);
        $d->dispatch('roff00001');
        $d->dispatch('roff00002');
        $this->assertSame([], $calls);
        $this->assertCount(1, $log, 'off is said once a process, on a hosted production server only (sayOff)');
        $this->assertStringContainsString('SJ pass scope: off (SCOURJET_PASS_SCOPE is not 1)', $log[0]);
        $found = [];
        for ($i = 0; $i < 50 && count($found) < 2; $i++, usleep(20000)) {
            foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
                $c = (string) @file_get_contents($f);
                foreach (['roff00001', 'roff00002'] as $id) {
                    if (RunCoordinator::workerOf($c, $id) && str_contains($c, $this->dir)) { $found[$id] = (int) basename(dirname($f)); }
                }
            }
        }
        $this->pids = [...$this->pids, ...array_values($found)];
        $this->assertCount(2, $found, 'both passes started');
    }

    public function test_the_setting_is_read_from_the_environment_once_a_process(): void
    {
        putenv(PassScope::ENV . '=1');
        $this->assertTrue(PassScope::shared()->on());
        $this->assertSame(PassScope::shared(), PassScope::shared(), 'one a process, so each thing is said once');
        foreach (['', '0', 'yes', 'true'] as $v) {
            putenv(PassScope::ENV . '=' . $v);
            $this->assertFalse(PassScope::shared()->on(), var_export($v, true) . ' is off: only 1 is on');
        }
        putenv(PassScope::ENV);
        $this->assertFalse(PassScope::shared()->on());
    }

    public function test_no_process_nothing_to_move(): void
    {
        $calls = [];
        $scope = new PassScope(true, run: self::fake($calls, 0), log: static function (string $l): void {});
        $this->assertFalse($scope->adopt('rnone', null));
        $this->assertFalse($scope->adopt('rnone', 1));
        // A pass that ended already (its process gone): nothing handed over, nothing said.
        $p = proc_open([PHP_BINARY, '-r', 'exit(0);'], [0 => ['file', '/dev/null', 'r']], $pipes);
        $gone = (int) proc_get_status($p)['pid'];
        proc_close($p);
        $log = [];
        $scope = new PassScope(true, run: self::fake($calls, 0), log: static function (string $l) use (&$log): void { $log[] = $l; });
        $this->assertFalse($scope->adopt('rgone', $gone));
        $this->assertSame([], $calls);
        $this->assertSame([], $log);
    }

    public function test_the_helper_runs_with_no_shell_no_input_and_a_bound(): void
    {
        [$code, $out] = PassScope::runCommand(['/bin/sh', '-c', 'echo "out"; echo "err" >&2; read x || echo "no input"; echo "PATH=$PATH"; exit 3']);
        $this->assertSame(3, $code);
        $this->assertSame("out\nerr\nno input\nPATH=/usr/sbin:/usr/bin:/sbin:/bin", $out);
        $t = microtime(true);
        [$code, $out] = PassScope::runCommand(['/bin/sleep', '5'], 300);
        $this->assertSame(124, $code);
        $this->assertStringContainsString('no answer in 300 ms', $out);
        $this->assertLessThan(2.0, microtime(true) - $t);
        $this->assertSame(127, PassScope::runCommand([$this->dir . '/no-such-helper', 'r1', '1'])[0]);
    }

    /** A stale running pass of a search, no worker recorded, started two hours ago. */
    private function staleRun(RunService $svc, string $runId): string
    {
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Stuck run', [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            ['mode' => 'search'])->id;
        (new FileRunRepository($this->dir . '/storage/runs'))->save(new Run($runId, $ds, 'p1', 1, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z', time() - 7200), null, [], null));
        return $ds;
    }

    public function test_the_reaper_and_a_stop_still_stop_a_pass_in_its_own_scope(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir . '/storage');
        foreach (['reap', 'stop'] as $how) {
            $id = 'r' . bin2hex(random_bytes(4));
            $ds = $this->staleRun($svc, $id);
            $calls = [];
            $this->dispatcher(new PassScope(true, run: self::fake($calls, 0), log: static function (string $l): void {}))->dispatch($id);
            $this->assertCount(1, $calls, $how . ': the pass is handed to the helper');
            $pid = (int) $calls[0][4];
            $this->pids[] = $pid;
            for ($i = 0; $i < 50 && !RunCoordinator::workerOf((string) @file_get_contents("/proc/{$pid}/cmdline"), $id); $i++) { usleep(20000); }
            $this->assertTrue(self::alive($pid));

            $how === 'reap' ? $this->assertSame(1, $svc->reapStaleRuns($ds)) : $svc->cancelRun($id);

            for ($i = 0; $i < 50 && self::alive($pid); $i++) { usleep(20000); }
            $this->assertFalse(self::alive($pid), $how . ': the pass handed to its scope is the process stopped');
            $this->assertSame(RunStatus::Halted, $svc->getRun($id)->status, $how);
        }
        $this->assertStringContainsString('SJ reaped (no activity for 600 s): stopping the worker of run', (string) @file_get_contents($this->dir . '/php-errors.log'));
    }
}
