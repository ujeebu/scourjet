<?php

declare(strict_types=1);

namespace App\Test\Engine\Integrity;

use App\Lib\Engine\Integrity\ScopeGate;
use App\Lib\Engine\Integrity\ScopeVerdict;
use PHPUnit\Framework\TestCase;

final class ScopeGateTest extends TestCase
{
    /**
     * @covers-rule R4
     */
    public function test_a_confident_out_with_a_quote_is_cut(): void
    {
        $r = ScopeGate::sort(['a'], ['a' => new ScopeVerdict('a', 'out', 'wrong trade', 'we sell cars', 0.9)]);
        $this->assertSame([['a', 'wrong trade']], $r['cut']);
        $this->assertSame([], $r['results']);
        $this->assertSame([], $r['needs_check']);
    }

    /**
     * @covers-rule R4
     */
    public function test_an_unsure_row_goes_to_needs_check_with_its_reason(): void
    {
        $r = ScopeGate::sort(['a', 'b'], [
            'a' => new ScopeVerdict('a', 'unsure', 'maybe a shop'),
            'b' => new ScopeVerdict('b', 'out', 'weak', 'q', 0.5),
        ]);
        $this->assertSame([['a', 'maybe a shop'], ['b', 'weak']], $r['needs_check']);
        $this->assertSame([], $r['cut']);
    }

    /**
     * @covers-rule R4
     */
    public function test_a_row_with_no_verdict_is_needs_check_not_dropped(): void
    {
        $r = ScopeGate::sort(['a'], []);
        $this->assertSame([['a', 'not checked']], $r['needs_check']);
    }

    /**
     * @covers-rule R4
     */
    public function test_a_confident_out_without_a_quote_is_needs_check(): void
    {
        $r = ScopeGate::sort(['a'], ['a' => new ScopeVerdict('a', 'out', 'nope', '', 0.99)]);
        $this->assertSame([['a', 'no quote']], $r['needs_check']);
        $this->assertSame([], $r['cut']);
    }

    /**
     * @covers-rule R4
     */
    public function test_in_rows_are_results_and_every_row_lands_in_one_bucket_in_order(): void
    {
        $r = ScopeGate::sort(['a', 'b', 'c', 'd'], [
            'a' => new ScopeVerdict('a', 'in'),
            'b' => new ScopeVerdict('b', 'out', 'r', 'q', 0.8),
            'c' => new ScopeVerdict('c', 'in'),
        ]);
        $this->assertSame(['a', 'c'], $r['results']);
        $this->assertSame([['b', 'r']], $r['cut']);
        $this->assertSame([['d', 'not checked']], $r['needs_check']);
    }

    public function test_the_cut_confidence_comes_from_the_thresholds_file(): void
    {
        $cut = (float) \App\Lib\Engine\Thresholds::get('scope.cut_at');
        $this->assertGreaterThan(0.0, $cut);
        $this->assertLessThanOrEqual(1.0, $cut);
        $at = new ScopeVerdict('a', 'out', 'a franchise network', 'we are a network', $cut);
        $below = new ScopeVerdict('b', 'out', 'a franchise network', 'we are a network', $cut - 0.01);
        $r = ScopeGate::sort(['a', 'b'], ['a' => $at, 'b' => $below]);
        $this->assertSame([['a', 'a franchise network']], $r['cut']);
        $this->assertSame([['b', 'a franchise network']], $r['needs_check']);
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/app/Lib/Engine/Integrity/ScopeGate.php');
        $this->assertDoesNotMatchRegularExpression('/0\.8\b/', $src, 'no cut constant in code');
    }
}
