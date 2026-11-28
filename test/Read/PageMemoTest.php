<?php
namespace Test\Read;

use App\Lib\Harvester\Read\PageMemo;
use PHPUnit\Framework\TestCase;

/** A memo of page state kept by the memory it takes: least recently used out first, oversized entries never kept. */
final class PageMemoTest extends TestCase
{
    public function test_entries_are_kept_within_the_budget_least_recently_used_out_first(): void
    {
        $memo = new PageMemo(3_500_000);   // three 1 MB strings and their overhead
        $built = 0;
        $make = static function () use (&$built): string { $built++; return str_repeat('x', 1_000_000); };
        $memo->get('a', $make);
        $memo->get('b', $make);
        $memo->get('a', $make);   // a used again: b is now the oldest
        $memo->get('c', $make);
        $memo->get('d', $make);   // over budget: b goes
        $this->assertSame(4, $built);
        $this->assertLessThanOrEqual(3_500_000, $memo->bytes());
        $memo->get('a', $make);
        $this->assertSame(4, $built, 'a is still kept');
        $memo->get('b', $make);
        $this->assertSame(5, $built, 'b was dropped');
    }

    public function test_an_entry_larger_than_the_budget_is_handed_back_and_not_kept(): void
    {
        $memo = new PageMemo(1_000_000);
        $v = $memo->get('big', static fn(): string => str_repeat('y', 2_000_000));
        $this->assertSame(2_000_000, strlen($v));
        $this->assertSame(0, $memo->count());
        $this->assertSame(0, $memo->bytes());
    }

    public function test_an_entry_that_grows_makes_room_or_goes(): void
    {
        $memo = new PageMemo(3_500_000);
        $memo->get('a', static fn(): string => str_repeat('x', 1_000_000));
        $memo->get('b', static fn(): string => str_repeat('x', 1_000_000));
        $memo->charge('b', 1_500_000);
        $this->assertSame(1, $memo->count(), 'a made room');
        $memo->charge('b', 2_000_000);
        $this->assertSame(0, $memo->count(), 'b alone is over budget');
        $memo->get('c', static fn(): string => str_repeat('x', 10));
        $memo->clear();
        $this->assertSame(0, $memo->bytes());
    }
}
