<?php
namespace App\Test\Eval\ContentPolicy;

use App\Lib\Harvester\Llm\{LlmAnswer, LlmCall, LlmTape, Usage};

/**
 * A tape that answers every call itself, never reaching the model: $answer gets the call and returns
 * the classifier's structured answer (or throws, as a failed call would), with the usage it reports.
 * The tests' stand-in for the model, through the real TaphraLlm, so the cost is metered as live.
 */
final class AnsweringTape implements LlmTape
{
    /** @var list<LlmCall> */
    public array $calls = [];

    /** @param \Closure(LlmCall): array<string, mixed> $answer */
    public function __construct(private readonly \Closure $answer, private readonly Usage $usage = new Usage(1500, 40)) {}

    public function play(LlmCall $call, callable $live): LlmAnswer
    {
        $this->calls[] = $call;
        try {
            $parsed = ($this->answer)($call);
        } catch (\Throwable $e) {
            return LlmAnswer::failed($e);
        }
        return LlmAnswer::of((string) json_encode($parsed), $parsed, $this->usage);
    }

    /** The person's text block of $call's user message. */
    public static function personText(LlmCall $call): string
    {
        $user = (string) ($call->messages[1]['content'] ?? '');
        return preg_match('~<person_text>\n(.*?)\n</person_text>~s', $user, $m) === 1 ? $m[1] : $user;
    }
}
