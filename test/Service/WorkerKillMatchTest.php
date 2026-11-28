<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Run, RunStatus, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRunRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Test\Production\TempDir;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;

/**
 * A cancel or a reap signals the run's own worker (`bin/scourjet-run.php <run id> <storage>`), never another process whose
 * command line merely holds the run's id somewhere. The 2026-11-24 re-canary's first conferences worker vanished silently
 * mid-pass (no error, no kernel line, no out-of-memory kill): the gate's unit suite ran on the same machine at the time,
 * and SearchesPageTest reaps its stale run "r1"; the reaper's /proc scan matched any process whose command line held
 * "scourjet-run.php" and "r1" anywhere, so it signalled (TERM, then KILL) the canary's worker, whose script path was
 * ".../recanary/pinned/r1-conferences/.../bin/scourjet-run.php 67c63620b76260ee ...". A TERM runs no shutdown handler: the
 * worker died without a word.
 */
#[RequiresFunction('posix_kill')]
final class WorkerKillMatchTest extends TestCase
{
    private const PREFIX = 'sj_killmatch_';
    private string $dir;
    /** @var list<resource> */
    private array $procs = [];

    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->dir = TempDir::make(self::PREFIX);
        $this->errorLog = ini_set('error_log', $this->dir . '/php-errors.log');   // what a stop says, read where a test asks
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        foreach ($this->procs as $p) {
            if (is_resource($p)) { proc_terminate($p, 9); proc_close($p); }
        }
        TempDir::remove($this->dir, self::PREFIX);
    }

    /** A sleeping PHP process started as `php <dir>/<path>/bin/scourjet-run.php <args...>`. @return resource */
    private function worker(string $path, array $args)
    {
        $script = $this->dir . '/' . $path . '/bin/scourjet-run.php';
        @mkdir(dirname($script), 0700, true);
        file_put_contents($script, "<?php sleep(60);\n");
        $p = proc_open([PHP_BINARY, $script, ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($p);
        $this->procs[] = $p;
        // Until its command line is readable in /proc (the kill scans it).
        $pid = (int) proc_get_status($p)['pid'];
        for ($i = 0; $i < 50 && !str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'scourjet-run.php'); $i++) { usleep(20000); }
        return $p;
    }

    private static function alive($p): bool
    {
        usleep(50000);
        return proc_get_status($p)['running'];
    }

    /** A stale running pass of a search, as SearchesPageTest leaves one: no worker recorded, started two hours ago. */
    private function staleRun(RunService $svc, string $runId): string
    {
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Stuck run', [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            ['mode' => 'search'])->id;
        (new FileRunRepository($this->dir . '/storage/runs'))->save(new Run($runId, $ds, 'p1', 1, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z', time() - 7200), null, [], null));
        return $ds;
    }

    public function test_a_reap_never_signals_a_process_that_only_holds_the_run_id_in_its_command_line(): void
    {
        // A run id of its own, so no real worker on this machine can match it.
        $id = 'r' . bin2hex(random_bytes(4));
        $svc = RunServiceFactory::fileBacked($this->dir . '/storage');
        $ds = $this->staleRun($svc, $id);
        // As the canary's worker: the run id only inside its script's path and its storage's.
        $other = $this->worker('recanary/pinned/' . $id . '-conferences/1498019b', ['67c63620b76260ee', $this->dir . '/' . $id . '-conferences/storage']);
        // The run's own worker.
        $own = $this->worker('app', [$id, $this->dir . '/storage']);

        $this->assertSame(1, $svc->reapStaleRuns($ds));

        $this->assertTrue(self::alive($other), 'another run\'s worker is never signalled');
        $this->assertFalse(self::alive($own), 'the run\'s own worker is stopped');
        $this->assertSame([RunStatus::Halted, 'interrupted'], [$svc->getRun($id)->status, $svc->getRun($id)->haltReason]);
    }

    /**
     * A worker stopped by a signal says so in its run log, with the process that sent it, then dies of that signal as before
     * (no shutdown work): the re-canary's worker left no line at all, so what stopped it had to be found by elimination.
     */
    #[RequiresFunction('pcntl_signal')]
    public function test_a_worker_stopped_by_a_signal_says_which_signal_and_who_sent_it(): void
    {
        $log = $this->dir . '/run.log';
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . ' \App\Lib\Harvester\Service\WorkerFailure::onSignals("r42"); register_shutdown_function(static function () { fwrite(STDERR, "shutdown ran\n"); });'
            . ' fwrite(STDOUT, "ready\n"); fflush(STDOUT); for ($i = 0; $i < 600; $i++) { usleep(100000); }';
        $p = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes);
        $this->assertIsResource($p);
        $this->procs[] = $p;
        $this->assertSame("ready\n", fgets($pipes[1]));
        $pid = (int) proc_get_status($p)['pid'];
        posix_kill($pid, SIGTERM);
        // The exit is reported by the first status read that sees it.
        for ($i = 0; $i < 50 && ($status = proc_get_status($p))['running']; $i++) { usleep(20000); }
        $this->assertFalse($status['running']);
        $this->assertTrue($status['signaled'], 'it dies of the signal, as before');
        $this->assertSame(SIGTERM, $status['termsig']);
        $said = (string) file_get_contents($log);
        $this->assertStringContainsString('run r42: the worker was stopped by signal 15 (SIGTERM), its parent process ' . getmypid(), $said);
        $this->assertStringNotContainsString('shutdown ran', $said, 'no shutdown work after a stop');
    }

    /** Whoever stops a worker says so in its own log: the run, the worker's process and command line, and its own. */
    public function test_a_reap_says_which_worker_it_stops_and_why(): void
    {
        $id = 'r' . bin2hex(random_bytes(4));
        $svc = RunServiceFactory::fileBacked($this->dir . '/storage');
        $ds = $this->staleRun($svc, $id);
        $own = $this->worker('app', [$id, $this->dir . '/storage']);
        $pid = (int) proc_get_status($own)['pid'];
        $svc->reapStaleRuns($ds);
        $said = (string) @file_get_contents($this->dir . '/php-errors.log');
        $this->assertStringContainsString("SJ reaped (no activity for 600 s): stopping the worker of run {$id}, process {$pid}", $said);
        $this->assertStringContainsString('scourjet-run.php ' . $id, $said, 'the worker\'s command line');
        $this->assertStringContainsString('from process ' . getmypid(), $said);
    }

    public function test_a_cancel_never_signals_a_process_that_only_holds_the_run_id_in_its_command_line(): void
    {
        $id = 'r' . bin2hex(random_bytes(4));
        $svc = RunServiceFactory::fileBacked($this->dir . '/storage');
        $this->staleRun($svc, $id);
        $other = $this->worker('x', [$id . 'b', $this->dir . '/storage']);   // another run whose id starts with this one's

        $svc->cancelRun($id);

        $this->assertTrue(self::alive($other));
        $this->assertSame(RunStatus::Halted, $svc->getRun($id)->status);
    }
}
