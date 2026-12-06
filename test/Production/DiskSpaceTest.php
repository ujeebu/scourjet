<?php
namespace App\Test\Production;

use App\Lib\Harvester\Service\Usage\StorageMeter;
use App\Lib\Production\DiskSpace;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The disk a folder is on (DiskSpace): what disk_total_space and disk_free_space say, null when either cannot be read; in
 * the tests, SCOURJET_TEST_DISK stands in for it ("<free MB>/<total MB>", or "unreadable"), and only with SCOURJET_TESTS=1.
 * StorageMeter reads the storage's disk through it (Usage's Storage tab, self-hosted).
 */
final class DiskSpaceTest extends TestCase
{
    private string $dir;
    /** @var array<string, string|false> */
    private array $env;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_disk_');
        $this->env = ['SCOURJET_TEST_DISK' => getenv('SCOURJET_TEST_DISK'), 'SCOURJET_TESTS' => getenv('SCOURJET_TESTS')];
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
        TestDir::remove($this->dir, 'sj_disk_');
    }

    public function test_the_test_seam_stands_in_for_the_disk(): void
    {
        putenv('SCOURJET_TEST_DISK=2048/4096');
        $this->assertSame(['free' => 2048.0 * 1048576, 'total' => 4096.0 * 1048576], DiskSpace::at($this->dir));
        $this->assertSame(['free' => 2048.0 * 1048576, 'total' => 4096.0 * 1048576], StorageMeter::inStorage($this->dir)->disk(), "the storage's disk");
        putenv('SCOURJET_TEST_DISK=' . DiskSpace::UNREADABLE);
        $this->assertNull(DiskSpace::at($this->dir), 'a disk that cannot be read');
        $this->assertNull(StorageMeter::inStorage($this->dir)->disk());
    }

    public function test_the_real_disk_and_a_folder_that_cannot_be_read(): void
    {
        putenv('SCOURJET_TEST_DISK');
        $disk = DiskSpace::at($this->dir);
        $this->assertIsArray($disk);
        $this->assertGreaterThan(0.0, $disk['total']);
        $this->assertGreaterThanOrEqual(0.0, $disk['free']);
        $this->assertLessThanOrEqual($disk['total'], $disk['free']);
        $this->assertNull(DiskSpace::at($this->dir . '/no-such-folder'), 'disk_total_space fails: no reading');
    }

    public function test_the_seam_is_ignored_outside_the_tests(): void
    {
        putenv('SCOURJET_TESTS');
        putenv('SCOURJET_TEST_DISK=' . DiskSpace::UNREADABLE);
        $this->assertIsArray(DiskSpace::at($this->dir), 'the real disk, whatever the variable says');
        putenv('SCOURJET_TEST_DISK=1/2');
        $this->assertNotSame(['free' => 1048576.0, 'total' => 2097152.0], DiskSpace::at($this->dir));
    }
}
