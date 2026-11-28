<?php
namespace App\Test\Support;

use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The run's own temp folder (TempSweep): tests build under it, it goes when the run ends, and a
 * class that leaves a folder is named. The guard against a test leaving folders in the machine's
 * temp directory: the second test runs a real phpunit process whose test leaks on purpose.
 */
class TempSweepTest extends TestCase
{
    public function test_the_run_builds_its_temp_files_in_a_folder_of_its_own(): void
    {
        $root = TempSweep::root();
        $this->assertNotNull($root, 'the phpunit extension started it');
        $this->assertMatchesRegularExpression('#/sjr_[a-f0-9]{6}$#', $root);
        $this->assertSame($root, sys_get_temp_dir());
        $this->assertSame($root, getenv('TMPDIR'));
    }

    public function test_a_run_that_leaves_a_folder_behind_is_named_and_leaves_nothing_in_the_temp_directory(): void
    {
        $outer = TempDir::make('sj_sweepguard_');
        try {
            $fx = $outer . '/LeakyFixtureTest.php';
            file_put_contents($fx, '<?php
class LeakyFixtureTest extends \PHPUnit\Framework\TestCase
{
    public function test_it_forgets_its_folder(): void
    {
        mkdir(sys_get_temp_dir() . "/sj_leaked_" . bin2hex(random_bytes(4)), 0700);
        $this->assertTrue(true);
    }
}
');
            $tmp = $outer . '/tmp';
            mkdir($tmp, 0700);
            $p = proc_open(['php', 'vendor/bin/phpunit', '--configuration', 'phpunit.xml', $fx], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
                \App\Lib\Net\NoNetwork::childEnv(['PATH' => (string) getenv('PATH'), 'HOME' => $outer, 'TMPDIR' => $tmp]));
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            $code = proc_close($p);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('TEMP HYGIENE: 1 test class(es) left temp folders behind', $out);
            $this->assertStringContainsString('LeakyFixtureTest (1)', $out);
            $this->assertSame([], array_values(array_diff(scandir($tmp) ?: [], ['.', '..'])), 'the run took its own folder and its leftovers away with it');
        } finally {
            TempDir::remove($outer, 'sj_sweepguard_');
        }
    }
}
