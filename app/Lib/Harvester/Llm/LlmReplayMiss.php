<?php
namespace App\Lib\Harvester\Llm;

/**
 * A replayed run asked the LLM something its recording does not hold (a changed prompt, schema,
 * model or parameters, or a call the run never made). The call fails: a replay never answers
 * from a stand-in. Counted per purpose (LlmReplay::stats()), like a refused network call.
 */
final class LlmReplayMiss extends \RuntimeException
{
}
