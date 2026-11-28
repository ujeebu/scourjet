<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Service\Spend\{ExpectedRows, SpendFigure};
use PHPUnit\Framework\TestCase;

/**
 * The rows the plan card's estimate divides by: measured once the search ran, else the plan's guess, never past the rows
 * still wanted. The case that asked for it (Nov 23, prod): remote PHP jobs, a plan of 49 sources guessed at "392 to 980 rows
 * expected" for Find more after two runs that found 38 and 22 rows for about 2,900 credits each.
 */
final class ExpectedRowsTest extends TestCase
{
    private static function figure(int $credits, bool $unpriced = false, bool $live = false): SpendFigure
    {
        return new SpendFigure(true, (float) $credits, 0.0, $credits, $credits * 0.001, $unpriced, $live);
    }

    public function test_after_two_runs_the_rows_come_from_what_a_row_cost_them_not_from_the_plans_guess(): void
    {
        $measured = [['rows' => 38, 'credits' => 2966, 'unpriced' => false], ['rows' => 22, 'credits' => 2896, 'unpriced' => false]];
        // 2,911 credits to finish: 2,911 x 22/2,896 = 22.1 (fewest, the dearest run), 2,911 x 38/2,966 = 37.3 (most, the cheapest).
        $rows = ExpectedRows::of(['min' => 392, 'max' => 980], $measured, self::figure(2911), 2, 500 - 49);
        $this->assertSame(['min' => 22, 'max' => 38], $rows);
    }

    public function test_before_any_run_the_plans_guess_never_passes_the_rows_still_wanted(): void
    {
        $this->assertSame(['min' => 392, 'max' => 500], ExpectedRows::of(['min' => 392, 'max' => 980], [], self::figure(2847), 1, 500));
        $this->assertSame(['min' => 120, 'max' => 400], ExpectedRows::of(['min' => 120, 'max' => 400], [], self::figure(3217), 1, null), 'no row limit: the guess as it is');
        $this->assertSame(['min' => 0, 'max' => 0], ExpectedRows::of(['min' => 120, 'max' => 400], [], self::figure(3217), 1, 0), 'the limit is reached');
        $this->assertSame([], ExpectedRows::of([], [], self::figure(3217), 1, 500), 'no guess and no run: nothing to say');
    }

    public function test_unpriced_figures_leave_the_ai_out_so_the_runs_own_rows_are_the_range_once_a_run(): void
    {
        $measured = [['rows' => 38, 'credits' => 1066, 'unpriced' => true], ['rows' => 22, 'credits' => 886, 'unpriced' => true]];
        $this->assertSame(['min' => 44, 'max' => 76], ExpectedRows::of([], $measured, self::figure(1900, true), 2, null));
        $this->assertSame(['min' => 22, 'max' => 38], ExpectedRows::of([], $measured, null, 1, null), 'no estimate to spend: one run of rows');
    }

    public function test_a_run_that_found_nothing_makes_the_fewest_none_and_only_the_latest_runs_count(): void
    {
        $measured = [['rows' => 200, 'credits' => 1000, 'unpriced' => false], ['rows' => 30, 'credits' => 1000, 'unpriced' => false],
            ['rows' => 10, 'credits' => 1000, 'unpriced' => false], ['rows' => 0, 'credits' => 1000, 'unpriced' => false]];
        // The first run's 200 rows came from sources since used up: the latest three say 0 to 30.
        $this->assertSame(['min' => 0, 'max' => 30], ExpectedRows::of(['min' => 392, 'max' => 980], $measured, self::figure(1000), 1, null));
    }
}
