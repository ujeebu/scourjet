<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\Service\Engine\CallbackRowSink;
use App\Lib\Harvester\Store\{RowSink, InMemoryRowSink};
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

final class CallbackRowSinkTest extends TestCase
{
    public function test_forwards_inserted_rows_and_duplicates_but_not_excluded_rows(): void
    {
        $seen = [];
        $sink = new CallbackRowSink(new InMemoryRowSink(), function (array $fields, array $prov) use (&$seen) {
            $seen[] = $fields['name'] ?? null;
        });
        $r1 = new Row(); $r1->data = ['name' => 'A']; $r1->dedupKey = 'a';
        $r2 = new Row(); $r2->data = ['name' => 'A', 'phone' => '1']; $r2->dedupKey = 'a'; // duplicate
        $r3 = new Row(); $r3->data = ['name' => 'X']; $r3->dedupKey = 'x'; $r3->status = 'excluded';
        $this->assertSame('inserted', $sink->upsert($r1, 1));
        $this->assertSame('duplicate', $sink->upsert($r2, 1));
        $this->assertSame('excluded', $sink->upsert($r3, 1));
        // A duplicate is another sighting of the same entity: the callback merges it.
        $this->assertSame(['A', 'A'], $seen);
    }

    public function test_a_row_the_owner_merged_or_dropped_is_not_reported_as_inserted(): void
    {
        $outcomes = ['inserted', 'merged', 'dropped'];
        $sink = new CallbackRowSink(new InMemoryRowSink(), function () use (&$outcomes) { return array_shift($outcomes); });
        $rows = [];
        foreach (['a', 'b', 'c'] as $k) { $r = new Row(); $r->data = ['name' => $k]; $r->dedupKey = $k; $rows[] = $r; }
        $this->assertSame('inserted', $sink->upsert($rows[0], 1));
        $this->assertSame('merged', $sink->upsert($rows[1], 1), 'merged into a stored row (a fill, not a new row)');
        $this->assertSame('duplicate', $sink->upsert($rows[2], 1), 'dropped by the owner');
    }
}
