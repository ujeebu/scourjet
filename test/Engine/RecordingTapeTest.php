<?php

declare(strict_types=1);

namespace App\Test\Engine;

use App\Lib\Harvester\Llm\{ActiveLlmTape, FakeLlm, LlmAnswer, LlmCall, LlmTape, TaphraLlm, Usage};
use PHPUnit\Framework\TestCase;

final class RecordingTapeTest extends TestCase
{
    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
    }

    /**
     * @covers-rule R9
     */
    public function test_engine_llm_calls_go_through_the_recording_tape(): void
    {
        $fake = (new FakeLlm())->pushComplete('verdict');
        $tape = new class($fake) implements LlmTape {
            /** @var list<LlmCall> */
            public array $calls = [];
            public function __construct(private readonly FakeLlm $fake) {}
            public function play(LlmCall $call, callable $live): LlmAnswer
            {
                $this->calls[] = $call;
                return LlmAnswer::of($this->fake->complete($call->messages), null, Usage::estimated(1, 1));
            }
        };
        ActiveLlmTape::swap($tape);

        $answer = (new TaphraLlm(role: 'v2.judge'))->complete([['role' => 'user', 'content' => 'is it in scope?']], ['model' => 'm']);

        self::assertSame('verdict', $answer);
        self::assertCount(1, $tape->calls);
        self::assertSame('v2.judge', $tape->calls[0]->purpose);
        self::assertSame('complete', $tape->calls[0]->kind);
    }
}
