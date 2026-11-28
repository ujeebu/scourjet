<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\PageCache;
use PHPUnit\Framework\TestCase;

/** The per-host notes change under their lock: a writer waits for another process holding it, then keeps both notes. */
final class PageCacheHostsLockTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_hostslock_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_host_notes_wait_for_the_lock_and_keep_what_the_holder_wrote(): void
    {
        // Another process takes the lock, writes its note after 0.6 s, then lets go.
        $child = <<<'PHP'
$dir = $argv[1];
$h = fopen($dir . '/.hosts.json.lock', 'c');
flock($h, LOCK_EX);
file_put_contents($dir . '/.locked', '1');
usleep(600000);
file_put_contents($dir . '/.hosts.json', json_encode(['other.test' => ['counts' => ['k' => 1]]]));
flock($h, LOCK_UN);
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $child, $this->dir], [], $pipes);
        for ($i = 0; $i < 200 && !is_file($this->dir . '/.locked'); $i++) { usleep(10000); }
        $this->assertFileExists($this->dir . '/.locked');

        $t = microtime(true);
        (new PageCache($this->dir))->rememberHost('dir.test', ['js']);
        $waited = microtime(true) - $t;
        proc_close($proc);

        $this->assertGreaterThan(0.3, $waited, 'it waited for the holder');
        $cache = new PageCache($this->dir);
        $this->assertSame(1, $cache->hostCount('other.test', 'k'), "the holder's note is kept");
        $this->assertSame(['js' => true], $cache->hostOptions('dir.test'));
    }
}
