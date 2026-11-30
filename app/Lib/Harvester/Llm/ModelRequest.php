<?php
namespace App\Lib\Harvester\Llm;

/**
 * What a request may carry and how its answer is read, by the model it is sent to (the provider's
 * API: Anthropic's model migration guide for Claude Sonnet 5, Claude Sonnet 5.5 and Claude Haiku 5.5).
 *
 * The current Claude models (claude-haiku-5-5, claude-sonnet-5-5, claude-sonnet-5, claude-opus-4-7 and
 * later, the Fable and Mythos models):
 * - refuse a sampling parameter (a temperature, top_p or top_k other than the default is a 400): none is
 *   sent, and the prompt alone keeps an answer to its format (a structured answer is its schema's);
 * - think adaptively when the request says nothing of thinking, and the thinking counts toward
 *   max_tokens, while a structured answer asked through a forced tool starts with the tool and does not
 *   think (Claude Haiku 5.5): the output room has the thinking's on top when the model may think;
 * - count the same text as about 30% more tokens (TOKEN_RATIO): a room sized for an older model is
 *   raised by as much, so the same answer fits;
 * - take an effort (output_config.effort: how much they think), sent when the caller names one;
 * - may decline (stop reason refusal), which the caller tells from every other answer (AnswerRefused).
 * Claude Sonnet 5.5, Claude Opus 5.5 and the Fable and Mythos 5.1 and 5.2 models also refuse a forced
 * tool_choice (a 400): a structured answer is asked with its tool offered (auto) and an instruction to
 * call it; an answer without the call is read from its text when that is JSON, else asked once more.
 *
 * Every other model (claude-haiku-4-5-20251001, claude-sonnet-4-6, OpenAI's, a local one) is asked
 * exactly as before: its temperature, no effort, its output room, the payload as Taphra builds it.
 */
final class ModelRequest
{
    /** The current Claude models, by id (a provider prefix and a version suffix left out: id()). */
    private const CURRENT = '/^claude-(haiku-5-5|sonnet-5|sonnet-5-5|opus-4-7|opus-4-8|opus-5|opus-5-5|fable-5(-\d+)?|mythos-5(-\d+)?)$/';

    /** The ones that refuse a forced tool_choice ({type: any} or a named tool). */
    private const NO_FORCED_TOOL = '/^claude-(sonnet-5-5|opus-5-5|fable-5-[12]|mythos-5-[12])$/';

    /** The current models whose effort, when none is sent, is medium (the others': high). */
    private const MEDIUM_BY_DEFAULT = ['claude-haiku-5-5', 'claude-opus-5-5'];

    /** The sampling parameters a current model refuses. */
    public const SAMPLING = ['temperature', 'top_p', 'top_k'];

    /** About how many more tokens a current model counts for the same text. */
    public const TOKEN_RATIO = 1.3;

    /** The most output a current model gives in one answer. */
    public const MAX_OUTPUT = 128000;

    /** The effort levels, least first. */
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /** The room for thinking a call may use on top of its answer's, by effort. */
    public const THINKING_ROOM = ['low' => 2048, 'medium' => 8192, 'high' => 16384, 'xhigh' => 32768, 'max' => 65536];

    /** The tool Taphra's client asks a structured answer through. */
    public const OUTPUT_TOOL = '__json_output__';

    /** The instruction a structured request without a forced tool carries in its system prompt. */
    public const OUTPUT_TOOL_RULE = 'Give your answer by calling the __json_output__ tool once, with the whole answer as its input.';

    /** What the request asked again carries too, when the first answer made no call. */
    public const OUTPUT_TOOL_AGAIN = 'Your answer must be a call of the __json_output__ tool: an answer in text cannot be read.';

    /** The Anthropic beta header Taphra sent with tools before 1.0 (generally available: a current model is sent none, one a configuration names included). */
    private const TOOLS_BETA = 'tools-2024-04-04';

    /** $model's id: lower case, without a provider's prefix (anthropic., us.anthropic.) or version suffix (a date, -v1:0, @date). */
    public static function id(string $model): string
    {
        $l = strtolower(trim($model));
        return (string) preg_replace(['/^(?:[a-z]{2}\.)?anthropic\./', '/@\d{8}$/', '/-v\d+(?::\d+)?$/', '/-\d{8}$/'], '', $l);
    }

    /** True for a current Claude model (no sampling parameter, adaptive thinking, an effort, the new tokenizer). */
    public static function isCurrent(string $model): bool
    {
        return preg_match(self::CURRENT, self::id($model)) === 1;
    }

    /** True when $model takes a temperature, top_p or top_k (every model but the current Claude ones). */
    public static function takesSampling(string $model): bool
    {
        return !self::isCurrent($model);
    }

    /** True when $model takes an effort (output_config.effort). */
    public static function takesEffort(string $model): bool
    {
        return self::isCurrent($model);
    }

    /** True when $model accepts a forced tool_choice (every model but Claude Sonnet 5.5, Opus 5.5 and Fable, Mythos 5.1 and 5.2). */
    public static function forcesTools(string $model): bool
    {
        return preg_match(self::NO_FORCED_TOOL, self::id($model)) !== 1;
    }

    /** An effort level as sent: $effort when it is one, else null (none named). */
    public static function level(?string $effort): ?string
    {
        return in_array($effort, self::EFFORTS, true) ? $effort : null;
    }

    /** The effort $model thinks at with $effort named (none: its own default). */
    public static function effortOf(string $model, ?string $effort): string
    {
        return self::level($effort) ?? (in_array(self::id($model), self::MEDIUM_BY_DEFAULT, true) ? 'medium' : 'high');
    }

    /** True when $model may think before its answer to a call of $kind (extract: a structured answer; complete: text). */
    public static function mayThink(string $model, string $kind): bool
    {
        return self::isCurrent($model) && ($kind !== 'extract' || !self::forcesTools($model));
    }

    /**
     * The options a provider is given for $model: the caller's, without a sampling parameter when $model refuses one.
     * @param array<string, mixed> $opts @return array<string, mixed>
     */
    public static function options(string $model, array $opts): array
    {
        return self::takesSampling($model) ? $opts : array_diff_key($opts, array_flip(self::SAMPLING));
    }

    /**
     * The output room a call of $kind asks of $model for an answer the caller gave $max tokens: $max on a model that counts
     * as before; on a current one, the same text's worth of its tokens (TOKEN_RATIO more), and room for its thinking at
     * $effort on top when it may think first (mayThink), within MAX_OUTPUT.
     */
    public static function outputRoom(string $model, string $kind, int $max, ?string $effort): int
    {
        if (!self::isCurrent($model)) { return $max; }
        $room = (int) ceil($max * self::TOKEN_RATIO) + (self::mayThink($model, $kind) ? self::THINKING_ROOM[self::effortOf($model, $effort)] : 0);
        return min(self::MAX_OUTPUT, $room);
    }

    /**
     * An Anthropic Messages request as Taphra's client built it ($payload, $headers), shaped for its model: unchanged for a
     * model that is not current. For a current one: no sampling parameter, the effort when one is named
     * (output_config.effort), no tools beta header, and on a model that refuses a forced tool_choice, the structured
     * answer's tool offered (auto) with the instruction to call it at the end of the system prompt.
     *
     * @param array<string, mixed> $payload @param array<string, string> $headers
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function anthropic(array $payload, array $headers, ?string $effort): array
    {
        $model = (string) ($payload['model'] ?? '');
        if (!self::isCurrent($model)) { return [$payload, $headers]; }
        $payload = array_diff_key($payload, array_flip(self::SAMPLING));
        if (($level = self::level($effort)) !== null) {
            $payload['output_config'] = (array) ($payload['output_config'] ?? []) + ['effort' => $level];
        }
        if (($headers['anthropic-beta'] ?? null) === self::TOOLS_BETA) { unset($headers['anthropic-beta']); }
        if (!self::forcesTools($model) && self::forcedOutput($payload)) {
            $payload['tool_choice'] = ['type' => 'auto'];
            $payload['system'] = trim((string) ($payload['system'] ?? '') . "\n\n" . self::OUTPUT_TOOL_RULE);
        }
        return [$payload, $headers];
    }

    /** True when $payload forces the structured answer's tool (Taphra's structured output). @param array<string, mixed> $payload */
    public static function forcedOutput(array $payload): bool
    {
        $choice = $payload['tool_choice'] ?? null;
        return is_array($choice) && ($choice['type'] ?? null) === 'tool' && ($choice['name'] ?? null) === self::OUTPUT_TOOL;
    }

    /** True when $payload offers the structured answer's tool without forcing it (anthropic() made it so). @param array<string, mixed> $payload */
    public static function offersOutput(array $payload): bool
    {
        $choice = $payload['tool_choice'] ?? null;
        if (!is_array($choice) || ($choice['type'] ?? null) !== 'auto') { return false; }
        foreach ((array) ($payload['tools'] ?? []) as $t) {
            if (is_array($t) && ($t['name'] ?? null) === self::OUTPUT_TOOL) { return true; }
        }
        return false;
    }

    /** The request asked again when its answer made no call: the same, with the instruction said once more. @param array<string, mixed> $payload @return array<string, mixed> */
    public static function insisting(array $payload): array
    {
        $payload['system'] = trim((string) ($payload['system'] ?? '') . "\n\n" . self::OUTPUT_TOOL_AGAIN);
        return $payload;
    }

    /**
     * The answer to a request that offered the structured answer's tool (offersOutput), read as Taphra reads a forced one:
     * when the model called the tool, the answer without its text blocks (a remark around the call is no part of the
     * answer, and Taphra would add it to the tool's JSON); when it did not and its text is JSON, or it ended on a refusal
     * or the output limit (said by its stop reason), the answer as it is; else null: it is asked once more.
     *
     * @param array<string, mixed> $raw @return array<string, mixed>|null
     */
    public static function outputAnswer(array $raw): ?array
    {
        $blocks = array_values(array_filter((array) ($raw['content'] ?? []), 'is_array'));
        foreach ($blocks as $b) {
            if (($b['type'] ?? '') === 'tool_use' && ($b['name'] ?? '') === self::OUTPUT_TOOL) {
                $raw['content'] = array_values(array_filter($blocks, static fn(array $x): bool => ($x['type'] ?? '') !== 'text'));
                return $raw;
            }
        }
        if (in_array((string) ($raw['stop_reason'] ?? ''), ['refusal', 'max_tokens'], true)) { return $raw; }
        $text = implode('', array_map(static fn(array $b): string => ($b['type'] ?? '') === 'text' ? (string) ($b['text'] ?? '') : '', $blocks));
        return self::isJson($text) ? $raw : null;
    }

    /**
     * Two answers to one call (asked once more: outputAnswer): the second one, with the usage of both (each was billed).
     * @param array<string, mixed> $first @param array<string, mixed> $second @return array<string, mixed>
     */
    public static function merged(array $first, array $second): array
    {
        $second['usage'] = self::added((array) ($first['usage'] ?? []), (array) ($second['usage'] ?? []));
        return $second;
    }

    /** Two usage maps added up, field by field (numbers at every level). @param array<string, mixed> $a @param array<string, mixed> $b @return array<string, mixed> */
    private static function added(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if (is_array($v)) { $a[$k] = self::added(is_array($a[$k] ?? null) ? $a[$k] : [], $v); }
            elseif (is_int($v) || is_float($v)) { $a[$k] = (is_int($a[$k] ?? null) || is_float($a[$k] ?? null) ? $a[$k] : 0) + $v; }
            elseif (!array_key_exists($k, $a)) { $a[$k] = $v; }
        }
        return $a;
    }

    /** True when $text is JSON, read as StructuredAnswers reads an answer (a code fence around it left out). */
    private static function isJson(string $text): bool
    {
        $t = trim($text);
        if (str_contains($t, '```')) {
            $t = trim((string) preg_replace(['/^```(?:json)?\s*/m', '/```\s*$/m'], '', $t));
        }
        return $t !== '' && json_decode($t, true) !== null;
    }
}
