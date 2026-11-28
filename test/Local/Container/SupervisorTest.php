<?php
namespace App\Test\Local\Container;

use App\Lib\Local\Container\Supervisor;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The container's supervisor, run for real (test/Support/supervisor-driver.php) with stand-in services (shell loops that
 * write what they are told) and stand-in workers (PHP scripts named as the app's workers, in this test's own bin folder):
 * a service that dies stops the rest and fails the container; a stop quiesces first, then stops the passes, lets a pass
 * end finish, then stops the services last-started first with their own signals; the scheduler ticks on its interval and
 * a failing tick changes nothing.
 */
class SupervisorTest extends TestCase
{
    private string $dir;
    /** @var list<resource> */
    private array $procs = [];

    protected function setUp(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) { $this->markTestSkipped('needs the pcntl and posix extensions'); }
        $this->dir = TestDir::make('sj_supervisor_');
        mkdir($this->dir . '/bin');
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $p) {
            if (is_resource($p)) {
                if (proc_get_status($p)['running']) { proc_terminate($p, 9); }
                proc_close($p);
            }
        }
        TestDir::remove($this->dir, 'sj_supervisor_');
    }

    public function test_the_next_slot_is_the_next_multiple_of_the_interval(): void
    {
        $this->assertSame(900, Supervisor::nextSlot(0, 900));
        $this->assertSame(1800, Supervisor::nextSlot(900, 900), 'a slot just reached is the next one\'s start');
        $this->assertSame(1800, Supervisor::nextSlot(1799, 900));
    }

    public function test_a_service_that_dies_stops_the_others_and_the_container_fails(): void
    {
        $p = $this->driver([
            'steady' => $this->service('steady'),
            'flaky' => ['/bin/sh', '-c', 'sleep 0.5; exit 3'],
        ]);
        $code = $this->waitExit($p, 10);
        $this->assertSame(1, $code, $this->log());
        $this->assertStringContainsString('flaky stopped on its own (exit 3)', $this->log());
        $this->assertSame(['quiesce', 'steady TERM'], $this->events());
    }

    public function test_a_stop_quiesces_then_stops_the_workers_then_the_services_last_started_first(): void
    {
        $pass = $this->worker('scourjet-run.php', ['r1', $this->dir]);
        $passEnd = $this->worker('scourjet-pass-end.php', ['r0', $this->dir], 3);
        $p = $this->driver(['php-fpm' => $this->service('fpm'), 'nginx' => $this->service('nginx')], null,
            ['pass_grace' => 3, 'worker_grace' => 8, 'web_grace' => 3], ['nginx' => SIGQUIT, 'php-fpm' => SIGQUIT]);
        $this->waitFor(fn(): bool => substr_count($this->log(), 'started ') === 2);
        proc_terminate($p, SIGTERM);
        $this->assertSame(0, $this->waitExit($p, 20), $this->log());
        $this->assertSame(['quiesce', 'pass TERM', 'pass-end done', 'nginx QUIT', 'fpm QUIT'], $this->events(), $this->log());
        $this->assertStringContainsString('stopping the workers: 1 pass, 1 pass-end', $this->log());
        $this->assertFalse(proc_get_status($pass)['running']);
        $this->assertFalse(proc_get_status($passEnd)['running']);
    }

    public function test_a_pass_that_ignores_its_term_is_killed_after_the_pass_grace(): void
    {
        $stubborn = $this->worker('scourjet-run.php', ['r2', $this->dir], 0, true);
        $p = $this->driver(['php-fpm' => $this->service('fpm')], null, ['pass_grace' => 1, 'worker_grace' => 1, 'web_grace' => 3]);
        $this->waitFor(fn(): bool => str_contains($this->log(), 'started php-fpm'));
        $t = microtime(true);
        proc_terminate($p, SIGTERM);
        $this->assertSame(0, $this->waitExit($p, 15), $this->log());
        $this->assertLessThan(8, microtime(true) - $t);
        $this->waitFor(fn(): bool => !proc_get_status($stubborn)['running']);
        $this->assertSame(['quiesce', 'pass TERM ignored', 'fpm TERM'], $this->events());
    }

    public function test_the_scheduler_ticks_on_its_interval_and_a_failing_tick_changes_nothing(): void
    {
        // An interval of 1 second: a tick each second, each one failing.
        $tick = ['/bin/sh', '-c', 'echo tick >> ' . escapeshellarg($this->dir . '/ticks') . '; exit 2'];
        $p = $this->driver(['php-fpm' => $this->service('fpm')], $tick, ['interval' => 1, 'web_grace' => 3]);
        $this->waitFor(fn(): bool => substr_count((string) @file_get_contents($this->dir . '/ticks'), 'tick') >= 2, 8);
        $this->assertTrue(proc_get_status($p)['running'], 'still up: ' . $this->log());
        $this->assertStringContainsString('scheduler: the tick ended with exit 2', $this->log());
        proc_terminate($p, SIGTERM);
        $this->assertSame(0, $this->waitExit($p, 10), $this->log());
    }

    public function test_a_tick_still_running_when_the_next_is_due_makes_it_skip(): void
    {
        $tick = ['/bin/sh', '-c', 'echo tick >> ' . escapeshellarg($this->dir . '/ticks') . '; sleep 2.5'];
        $p = $this->driver(['php-fpm' => $this->service('fpm')], $tick, ['interval' => 1, 'tick_grace' => 5, 'web_grace' => 3]);
        $this->waitFor(fn(): bool => str_contains($this->log(), 'is still running, this one is skipped'), 8);
        proc_terminate($p, SIGTERM);
        $this->assertSame(0, $this->waitExit($p, 15), $this->log());
        $this->assertStringContainsString('waiting for the scheduler tick to finish', $this->log());
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A stand-in service: a shell loop that writes "<tag> TERM" or "<tag> QUIT" when signalled, then exits 0. @return list<string> */
    private function service(string $tag): array
    {
        $ev = escapeshellarg($this->dir . '/events');
        return ['/bin/sh', '-c', "trap 'echo \"$tag TERM\" >> $ev; exit 0' TERM; trap 'echo \"$tag QUIT\" >> $ev; exit 0' QUIT; while :; do sleep 0.1; done"];
    }

    /** A stand-in worker named as the app's (<bin>/<script> <args>): a pass records its TERM; a pass end ends after $endAfter seconds. */
    private function worker(string $script, array $args, int $endAfter = 0, bool $ignoreTerm = false)
    {
        $ev = var_export($this->dir . '/events', true);
        $code = $endAfter > 0
            ? "<?php sleep($endAfter); file_put_contents($ev, \"pass-end done\\n\", FILE_APPEND);"
            : ($ignoreTerm
                ? "<?php pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { file_put_contents($ev, \"pass TERM ignored\\n\", FILE_APPEND); }); while (true) { usleep(100000); }"
                : "<?php pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { file_put_contents($ev, \"pass TERM\\n\", FILE_APPEND); exit(0); }); while (true) { usleep(100000); }");
        file_put_contents($this->dir . '/bin/' . $script, $code);
        $p = proc_open([PHP_BINARY, $this->dir . '/bin/' . $script, ...$args], [0 => ['file', '/dev/null', 'r']], $pipes);
        $this->procs[] = $p;
        usleep(300000);   // its signal handler is set
        return $p;
    }

    /** @return resource the driver's process */
    private function driver(array $services, ?array $tick = null, array $limits = [], array $stopSignals = [])
    {
        $cfg = $this->dir . '/config.json';
        file_put_contents($cfg, json_encode(['services' => $services, 'tick' => $tick, 'limits' => $limits, 'stopSignals' => $stopSignals,
            'events' => $this->dir . '/events', 'bin' => $this->dir . '/bin']));
        $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/supervisor-driver.php', $cfg],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->dir . '/log', 'a']], $pipes);
        $this->procs[] = $p;
        return $p;
    }

    private function waitExit($p, int $seconds): ?int
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($p);
            if (!$st['running']) { return $st['exitcode']; }
            usleep(50000);
        }
        return null;
    }

    private function waitFor(callable $ok, int $seconds = 5): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$ok()) {
            if (microtime(true) > $deadline) { $this->fail('timed out; log: ' . $this->log()); }
            usleep(50000);
        }
    }

    private function log(): string
    {
        return (string) @file_get_contents($this->dir . '/log');
    }

    /** @return list<string> */
    private function events(): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->dir . '/events'))));
    }
}
