<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Repository\OtherReleaseWorkers;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Review C1: the pass workers of another release over this storage, found in a process table laid out as /proc is (one
 * folder a process, its command line NUL-separated, its working folder a link).
 */
final class OtherReleaseWorkersTest extends TestCase
{
    private string $dir;
    private string $proc;
    private string $storage;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_relworkers_');
        $this->proc = $this->dir . '/proc';
        $this->storage = $this->dir . '/storage';
        foreach (['old', 'new'] as $r) {
            mkdir("{$this->dir}/releases/{$r}/bin", 0777, true);
            foreach (OtherReleaseWorkers::SCRIPTS as $s) { touch("{$this->dir}/releases/{$r}/bin/{$s}"); }
        }
        symlink($this->dir . '/releases/new', $this->dir . '/current');
        mkdir($this->storage);
        mkdir($this->dir . '/other-storage');
        mkdir($this->proc);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_relworkers_');
    }

    /** @param list<string> $args */
    private function process(int $pid, array $args, ?string $cwd = null): void
    {
        mkdir("{$this->proc}/{$pid}");
        file_put_contents("{$this->proc}/{$pid}/cmdline", implode("\0", $args) . "\0");
        if ($cwd !== null) { symlink($cwd, "{$this->proc}/{$pid}/cwd"); }
    }

    public function test_finds_the_workers_of_another_release_over_this_storage(): void
    {
        $old = $this->dir . '/releases/old';
        $this->process(101, ['php', "{$old}/bin/scourjet-run.php", 'r1', $this->storage]);
        $this->process(102, ['php', "{$this->dir}/releases/new/bin/scourjet-run.php", 'r2', $this->storage]);
        $this->process(103, ['php', "{$this->dir}/current/bin/scourjet-pass-end.php", 'r3', $this->storage . '/']);
        $this->process(104, ['php', "{$old}/bin/scourjet-run.php", 'r4', $this->dir . '/other-storage']);
        $this->process(105, ['php', 'bin/scourjet-pass-end.php', 'r5', '../../storage'], $this->dir . '/releases/old');
        $this->process(106, ['/usr/bin/php8.4', "{$old}/bin/scourjet-plan.php", 'ds1']);
        $this->process(107, ['pgrep', '-af', 'scourjet-run.php']);
        $this->process(108, ['php', "{$old}/bin/scourjet-run.php", '--record-failure', 'r8', $this->storage, 'killed']);
        $this->process(109, ['php', "{$old}/bin/hosted-backup.php", 'r9', $this->storage]);
        $this->process(110, ['php', "{$this->dir}/releases/gone/bin/scourjet-run.php", 'r10', $this->storage]);
        $this->process(111, ['php', "{$old}/bin/scourjet-run.php", 'r11', $this->dir . '/storage-removed-since']);
        mkdir("{$this->proc}/self");

        $found = OtherReleaseWorkers::find($this->dir . '/current', $this->storage, $this->proc);
        $this->assertSame([101, 105, 106, 108, 110], array_column($found, 'pid'));
        $this->assertSame($old, $found[0]['release']);
        $this->assertSame("php {$old}/bin/scourjet-run.php r1 {$this->storage}", $found[0]['command']);
        $this->assertSame($old, $found[1]['release'], 'a relative script placed by its working folder');
        $this->assertSame($this->dir . '/releases/gone', $found[4]['release'], 'a release removed since still counts');

        $this->assertSame([], OtherReleaseWorkers::find($old, $this->dir . '/other-storage', $this->proc), 'run from that release: none');
        $this->assertSame([], OtherReleaseWorkers::find($this->dir . '/current', $this->storage, $this->dir . '/no-proc'), 'no process table: none');
    }
}
