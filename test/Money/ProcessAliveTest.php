<?php

namespace App\Test\Money;

use App\Lib\Harvester\Money\SearchMoney;
use PHPUnit\Framework\TestCase;

/**
 * A process that ended is gone, also while its parent has not reaped it (a zombie): the fold process and the pass worker a
 * web request starts are children of the FPM worker, which never waits for them, so one that died (a fatal error, out of
 * memory) stays a zombie, and every check that waits for a live process (a fold's claim, a pass end's mark) would wait for
 * it until the idle limit.
 */
final class ProcessAliveTest extends TestCase
{
    public function test_a_running_process_is_alive_and_an_ended_unreaped_child_is_not(): void
    {
        if (!is_dir('/proc/self')) { $this->markTestSkipped('no /proc'); }
        $p = proc_open([PHP_BINARY, '-r', 'fwrite(STDOUT, "up\n"); fgets(STDIN);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($p);
        $pid = (int) proc_get_status($p)['pid'];
        fgets($pipes[1]);
        $this->assertTrue(SearchMoney::processAlive($pid), 'running');
        fwrite($pipes[0], "go\n");   // it exits; nobody waits for it yet: a zombie
        $until = microtime(true) + 5;
        while (microtime(true) < $until && !str_contains((string) @file_get_contents('/proc/' . $pid . '/stat'), ') Z ')) { usleep(10_000); }
        $this->assertStringContainsString(') Z ', (string) @file_get_contents('/proc/' . $pid . '/stat'), 'a zombie now');
        $this->assertFalse(SearchMoney::processAlive($pid), 'ended, though not reaped');
        fclose($pipes[0]); fclose($pipes[1]);
        proc_close($p);
        $this->assertFalse(SearchMoney::processAlive($pid), 'reaped');
        $this->assertFalse(SearchMoney::processAlive(0));
        $this->assertTrue(SearchMoney::processAlive((int) getmypid()), 'this process');
    }
}
