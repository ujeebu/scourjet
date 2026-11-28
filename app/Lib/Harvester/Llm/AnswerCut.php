<?php
namespace App\Lib\Harvester\Llm;

/**
 * A structured answer the model's output limit cut short (stop reason max_tokens or length): it
 * is an error, never an empty answer, and it was billed in full. A caller that can ask again for a
 * shorter answer (Planner: a compact plan) tells it from any other failure with is(), live or
 * replayed (a replay throws LlmReplayedError with the recorded class and message).
 */
final class AnswerCut extends \RuntimeException
{
    /** The message's start, as every cut answer was recorded (the same words before this class existed). */
    public const MESSAGE = 'the answer was cut at the output limit';

    public function __construct(public readonly int $maxTokens)
    {
        parent::__construct(self::MESSAGE . ' (' . $maxTokens . ' tokens)');
    }

    /** True when $e (or an exception it wraps) is a cut answer, live or replayed from a recording. */
    public static function is(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof self) { return true; }
            if ($x instanceof LlmReplayedError && str_starts_with($x->getMessage(), self::MESSAGE)) { return true; }
        }
        return false;
    }
}
