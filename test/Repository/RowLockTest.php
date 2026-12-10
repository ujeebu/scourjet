<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Repository\LockOrder;
use App\Lib\Harvester\Repository\RowLock;
use PHPUnit\Framework\TestCase;

/**
 * A search's row lock: taken once by a process, entered again at once by the process that holds it (the router converts a
 * search, then writes through a store, each under the lock), waited on by every other process.
 */
final class RowLockTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rowlock_' . bin2hex(random_bytes(4)) . '/ds1';
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg(dirname($this->dir)));
    }

    /** Whether another process could take the lock now: it asks without waiting. */
    private function freeForAnother(): bool
    {
        $code = '$h = fopen(' . var_export($this->dir . '/.rev.lock', true) . ', "c"); exit(flock($h, LOCK_EX | LOCK_NB) ? 0 : 1);';
        return proc_close(proc_open([PHP_BINARY, '-r', $code], [], $pipes)) === 0;
    }

    public function test_the_holder_enters_again_and_another_process_waits(): void
    {
        $seen = RowLock::under($this->dir, function (): array {
            $inner = RowLock::under($this->dir, fn(): array => ['inner', $this->freeForAnother()]);
            $spelled = RowLock::under($this->dir . '/', static fn(): string => 'the same folder spelled another way');
            return [$inner, $spelled, $this->freeForAnother()];
        });
        $this->assertSame([['inner', false], 'the same folder spelled another way', false], $seen, 'entered again at once, and held after the inner calls returned');
        $this->assertTrue($this->freeForAnother(), 'released when the outermost call returns');
    }

    public function test_an_exception_releases_it_and_an_inner_one_leaves_it_with_the_outer_call(): void
    {
        $heldAfterInner = null;
        try {
            RowLock::under($this->dir, function () use (&$heldAfterInner): void {
                try {
                    RowLock::under($this->dir, static function (): void { throw new \RuntimeException('inner'); });
                } catch (\RuntimeException) {}
                $heldAfterInner = !$this->freeForAnother();
                throw new \RuntimeException('outer');
            });
            $this->fail('the outer exception goes through');
        } catch (\RuntimeException $e) {
            $this->assertSame('outer', $e->getMessage());
        }
        $this->assertTrue($heldAfterInner, 'an inner call that throws leaves the lock held');
        $this->assertTrue($this->freeForAnother(), 'released by the outermost call\'s exception');
        $this->assertSame('again', RowLock::under($this->dir, fn(): string => RowLock::under($this->dir, static fn(): string => 'again')), 'and taken again as before');
    }

    public function test_the_lock_order_is_checked_when_it_is_taken_not_when_it_is_entered_again(): void
    {
        $this->assertSame('entered', RowLock::under($this->dir, fn(): string => LockOrder::underRecordLock(fn(): string => RowLock::under($this->dir, static fn(): string => 'entered'))), 'already held: no lock is taken');
        $this->expectException(\LogicException::class);
        LockOrder::underRecordLock(fn() => RowLock::under($this->dir, static fn() => null));
    }
}
