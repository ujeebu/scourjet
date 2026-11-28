<?php
namespace App\Lib\Harvester\Llm;

/**
 * An answer the model declined to give (stop reason refusal: the provider's safety classifiers, new
 * with the current Claude models; its category, such as cyber or bio, when the answer names one). It is
 * an error with a plain message, never an empty answer nor an unreadable one, and it was billed: its
 * usage is kept. A caller tells it from any other failure with is(), live or replayed (a replay throws
 * LlmReplayedError with the recorded class and message).
 */
final class AnswerRefused extends \RuntimeException
{
    /** The message's start, as every refused answer is recorded. */
    public const MESSAGE = 'the model declined to answer (stop reason refusal';

    public function __construct(public readonly string $category = '')
    {
        parent::__construct(self::MESSAGE . ($category !== '' ? ', category ' . $category : '') . ')');
    }

    /** The refusal a raw answer ends on (its stop reason refusal), or null. @param array<string, mixed> $raw */
    public static function of(array $raw): ?self
    {
        if ((string) ($raw['stop_reason'] ?? '') !== 'refusal') { return null; }
        $details = is_array($raw['stop_details'] ?? null) ? $raw['stop_details'] : [];
        return new self(preg_replace('/[^a-z0-9_-]/i', '', (string) ($details['category'] ?? '')) ?? '');
    }

    /** True when $e (or an exception it wraps) is a refused answer, live or replayed from a recording. */
    public static function is(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof self) { return true; }
            if ($x instanceof LlmReplayedError && str_starts_with($x->getMessage(), self::MESSAGE)) { return true; }
        }
        return false;
    }
}
