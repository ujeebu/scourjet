<?php
namespace App\Test;

use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;

class LlmMeterTest extends TestCase
{
    public function test_aggregates_by_role_and_totals(): void
    {
        $m = new LlmMeter();
        $m->record('judge', 'haiku', 100, 20);
        $m->record('judge', 'haiku', 50, 10);
        $m->record('planner', 'sonnet', 300, 80, approx: false);

        $this->assertSame(3, $m->calls());
        $this->assertSame(450, $m->inputTokens());
        $this->assertSame(110, $m->outputTokens());

        $by = $m->byRole();
        $this->assertSame(2, $by['judge']['calls']);
        $this->assertSame(150, $by['judge']['in']);
        $this->assertFalse($by['planner']['approx']);
    }

    public function test_estimate_is_about_four_chars_per_token(): void
    {
        $this->assertSame(3, LlmMeter::estimate('abcdefghijkl')); // 12 chars / 4
    }

    public function test_the_room_a_pass_keeps_for_its_end_stops_its_own_calls_earlier_and_is_given_back_at_its_end(): void
    {
        $m = new LlmMeter();
        $m->setCapUsd(0.45);
        $m->reserveUsd(0.08);
        $m->recordUsage('extract', 'claude-haiku-4-5-20251001', new \App\Lib\Harvester\Llm\Usage(370000, 0));   // $0.37
        $this->assertTrue($m->overBudget(), 'the pass\'s own calls stop at the cap less the room');
        $m->releaseReserve();
        $this->assertFalse($m->overBudget(), 'its end has the room');
        $this->assertSame(0.45, $m->capUsd(), 'the cap never moves');
        $m->reserveUsd(1.0);
        $this->assertSame(0.45, $m->reserved(), 'never more room than the cap');
    }
}
