<?php
namespace App\Test\Support;

use App\Lib\Harvester\Llm\{LlmAnswer, LlmCall, LlmTape};

/** A tape that runs $hook before each call (another process's step at that moment, in a test), then answers as $inner does. */
final class HookTape implements LlmTape
{
    /** @param ?\Closure(LlmCall): void $hook */
    public function __construct(private readonly LlmTape $inner, public ?\Closure $hook = null) {}

    public function play(LlmCall $call, callable $live): LlmAnswer
    {
        if ($this->hook !== null) { ($this->hook)($call); }
        return $this->inner->play($call, $live);
    }
}
