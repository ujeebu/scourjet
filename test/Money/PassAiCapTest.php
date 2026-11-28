<?php
namespace App\Test\Money;

use App\Lib\Engine\Run\Reconsider;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmTape, TaphraLlm, Usage};
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Money\WorstCost;
use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/**
 * A pass's AI cap (budget.max_llm_usd, hosted under the account's cap of one pass) is held as its credit cap is (release 85):
 * every AI call holds its worst (WorstCost::call: counted input, whole output room) inside what the cap leaves (less what is
 * spent, held, and kept for the pass's end) before it is made; one that does not fit is not made. Before, a call was made
 * whenever the spend was under the cap, so one dear call took the pass past it: on production (2026-11-24, the operator's
 * example searches, engine v2, a $0.057 cap) the deciding model's reconsideration, made at $0.0328 (Marrakech, a31d18150ee41c00)
 * and $0.0231 (Paris, fe5baac9c35899ce), cost $0.075 and $0.061: the passes ended at $0.108 and $0.085.
 */
final class PassAiCapTest extends TestCase
{
    private const CAP = 0.057;

    protected function setUp(): void
    {
        \App\Lib\Harvester\Llm\Models::use(null);
        \App\Lib\Harvester\HarvesterFactory::configureAi(\App\Lib\Harvester\HarvesterConfig::defaults());
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
    }

    /** A tape answering each call with the usage its purpose was recorded with (a reading call, or the reconsideration's), counting them. */
    private static function model(): object
    {
        $tape = new class implements LlmTape {
            /** @var array<string, int> purpose => calls made */
            public array $calls = [];
            public function play(LlmCall $call, callable $live): LlmAnswer
            {
                $this->calls[$call->purpose] = ($this->calls[$call->purpose] ?? 0) + 1;
                // The recorded reconsideration: about 9,000 tokens in and 1,500 out on the deciding model ($0.075 on production).
                $usage = $call->purpose === Reconsider::PURPOSE ? new Usage(6000, 600) : new Usage(12000, 1200, approx: false);
                return LlmAnswer::of('{}', ['changes' => []], $usage);
            }
        };
        ActiveLlmTape::swap($tape);
        return $tape;
    }

    /** The pass's meter as a pass sets it: its cap, the room kept for its end (pass_end_room), the call that ends its AI. */
    private static function meter(): LlmMeter
    {
        $m = new LlmMeter();
        $m->setCapUsd(self::CAP);
        $m->reserveUsd(EngineRunExecutor::passEndRoom(self::CAP));   // $0.0114: its own calls stop at $0.0456
        $m->endsBelow(WorstCost::installed()->readingCall());
        return $m;
    }

    private static function read(LlmMeter $m): array
    {
        return (new TaphraLlm('claude-haiku-5-5', $m, 'extract'))->extract(['type' => 'object'], [['role' => 'user', 'content' => str_repeat('A riad in the medina. ', 400)]]);
    }

    public function test_the_recorded_reconsideration_that_does_not_fit_is_not_made_and_the_pass_reads_on(): void
    {
        $tape = self::model();
        $m = self::meter();
        $m->recordUsage('extract', 'claude-haiku-5-5', new Usage(0, 65600, approx: false));   // $0.0328 spent, as recorded before the call
        $answer = (new TaphraLlm('claude-fable-5-2', $m, Reconsider::PURPOSE))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'the plan so far']],
            Reconsider::callOptions('claude-fable-5-2'));
        $this->assertSame([], $answer, 'its worst (about $0.6) does not fit the $0.0128 left: never made');
        $this->assertArrayNotHasKey(Reconsider::PURPOSE, $tape->calls);
        $this->assertEqualsWithDelta(0.0328, $m->usdSpent(), 1e-9);
        $this->assertFalse($m->overBudget(), 'the pass reads on with its reading model');
        self::read($m);
        $this->assertSame(1, $tape->calls['extract']);
    }

    public function test_a_pass_never_spends_past_its_ai_cap(): void
    {
        $tape = self::model();
        $m = self::meter();
        $calls = 0;
        while (!$m->overBudget() && $calls < 100) {
            self::read($m);
            $calls++;
            if ($calls % 5 === 0) {
                (new TaphraLlm('claude-fable-5-2', $m, Reconsider::PURPOSE))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'the plan so far']],
                    Reconsider::callOptions('claude-fable-5-2'));
            }
        }
        $this->assertTrue($m->overBudget(), 'its AI ends once a reading call does not fit');
        $this->assertLessThanOrEqual(self::CAP - EngineRunExecutor::passEndRoom(self::CAP) + 1e-9, $m->usdSpent(), 'its own calls within the cap less its end\'s room');
        $this->assertGreaterThan(0.02, $m->usdSpent(), 'it read while a reading call fit');
        $this->assertArrayNotHasKey(Reconsider::PURPOSE, $tape->calls);
        $this->assertSame(0.0, $m->heldUsd());
        // The pass's end gets its room back: its checks are made, still within the cap.
        $m->releaseReserve();
        $this->assertFalse($m->overBudget());
        $before = $tape->calls['extract'];
        while (!$m->overBudget() && $tape->calls['extract'] < $before + 20) { self::read($m); }
        $this->assertGreaterThan($before, $tape->calls['extract'], 'the pass end\'s checks fit its room');
        $this->assertLessThanOrEqual(self::CAP + 1e-9, $m->usdSpent(), 'never past the cap');
    }

    public function test_with_no_cap_every_call_is_made(): void
    {
        $tape = self::model();
        $m = new LlmMeter();
        (new TaphraLlm('claude-fable-5-2', $m, Reconsider::PURPOSE))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'x']], Reconsider::callOptions('claude-fable-5-2'));
        $this->assertSame(1, $tape->calls[Reconsider::PURPOSE]);
        $this->assertSame(0.0, $m->heldUsd());
    }
}
