<?php
namespace Test\Settings;

use App\Lib\Settings\ColumnWidths;
use PHPUnit\Framework\TestCase;

/**
 * The column widths a person set on a search's grid (spec item 16), kept with their settings: per search, each width within
 * 60 to 800 px, names of at most 60 characters, an empty set clearing the search's widths, and past 100 searches the oldest
 * leaving. Pure: no storage.
 */
final class ColumnWidthsTest extends TestCase
{
    public function test_widths_are_kept_per_search_and_clamped(): void
    {
        $ui = ColumnWidths::with([], 'ds1', ['name' => 20, 'phone' => 5000, str_repeat('x', 61) => 100], 1000);
        $this->assertSame(['name' => 60, 'phone' => 800], ColumnWidths::of(['ui' => $ui], 'ds1'));
        $this->assertSame([], ColumnWidths::of(['ui' => $ui], 'ds2'), 'another search has none');
        $ui = ColumnWidths::with($ui, 'ds2', ['website' => 212.6, 'notes' => 'wide', 'city' => ['a'], '' => 90], 1001);
        $this->assertSame(['website' => 213], ColumnWidths::of(['ui' => $ui], 'ds2'), 'whole pixels; a value that is no number is left out');
        $this->assertSame(['name' => 60, 'phone' => 800], ColumnWidths::of(['ui' => $ui], 'ds1'), 'the first search keeps its own');
        $this->assertSame(['name' => 180], ColumnWidths::of(['ui' => ColumnWidths::with($ui, 'ds1', ['name' => 180], 1002)], 'ds1'), 'a new set replaces the search\'s widths whole');
    }

    public function test_the_oldest_searches_leave_past_the_bound(): void
    {
        $ui = ['panel' => ['open' => true]];
        for ($i = 1; $i <= ColumnWidths::SEARCHES + 1; $i++) {
            $ui = ColumnWidths::with($ui, 'ds' . $i, ['name' => 100 + $i], 1000 + $i);
        }
        $this->assertSame([], ColumnWidths::of(['ui' => $ui], 'ds1'), 'the one stamped first is gone');
        $this->assertSame(['name' => 102], ColumnWidths::of(['ui' => $ui], 'ds2'));
        $this->assertSame(['name' => 201], ColumnWidths::of(['ui' => $ui], 'ds101'));
        $this->assertCount(ColumnWidths::SEARCHES, $ui['col_widths']);
        $this->assertSame(['open' => true], $ui['panel'], 'the rest of the settings stay');
        // Setting a search's widths again stamps it anew: it is no longer the oldest.
        $ui = ColumnWidths::with($ui, 'ds2', ['name' => 300], 5000);
        $ui = ColumnWidths::with($ui, 'ds102', ['name' => 90], 5001);
        $this->assertSame(['name' => 300], ColumnWidths::of(['ui' => $ui], 'ds2'));
        $this->assertSame([], ColumnWidths::of(['ui' => $ui], 'ds3'), 'ds3 was the oldest then');
    }

    public function test_an_empty_set_clears(): void
    {
        $ui = ColumnWidths::with([], 'ds1', ['name' => 180], 1000);
        $ui = ColumnWidths::with($ui, 'ds1', [], 1001);
        $this->assertSame([], ColumnWidths::of(['ui' => $ui], 'ds1'));
        $this->assertSame([], $ui['col_widths']);
        $this->assertSame([], ColumnWidths::of([], 'ds1'), 'no settings: none');
        $this->assertSame([], ColumnWidths::of(['ui' => ['col_widths' => 'odd']], 'ds1'), 'a stored value of another shape: none');
    }
}
