<?php
namespace App\Lib\Harvester\Llm;

/**
 * Where TaphraLlm's calls go while a run is recorded (LlmRecorder: the model answers, the answer
 * is kept) or replayed (LlmReplay: the recording answers, the model is never reached). The tape
 * in use is process-wide (ActiveLlmTape); without one, TaphraLlm calls the model as it always did.
 */
interface LlmTape
{
    /** The call's answer: $live() asks the model (a recorder calls it, a replay never does). @param callable(): LlmAnswer $live */
    public function play(LlmCall $call, callable $live): LlmAnswer;
}
