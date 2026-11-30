<?php
namespace Taphra\Ai;

/**
 * Builds the normalized "usage" array every provider response carries.
 *
 *   input_tokens          Input tokens as the provider reports them (kept as before: Anthropic
 *                         counts only uncached input here, OpenAI and Ollama count all input)
 *   output_tokens         Output tokens, reasoning included
 *   cache_read_tokens     Input tokens served from the prompt cache
 *   cache_write_tokens    Input tokens written to the prompt cache
 *   uncached_input_tokens Input tokens billed at the base input rate
 *   total_input_tokens    All input tokens: uncached + cache read + cache write
 *   reasoning_tokens      Part of output_tokens spent on reasoning, when the provider says
 *   server_tool_use       Server tool calls by kind, e.g. ['web_search_requests' => 2]
 *
 * To price a call: uncached_input_tokens, cache_read_tokens, cache_write_tokens and
 * output_tokens at their rates, plus the server tool calls at theirs.
 */
final class Usage
{
    /**
     * @param array<string, int> $serverToolUse
     * @return array<string, mixed>
     */
    public static function make(
        int $inputTokens,
        int $outputTokens,
        int $cacheReadTokens = 0,
        int $cacheWriteTokens = 0,
        int $reasoningTokens = 0,
        array $serverToolUse = [],
        bool $inputIncludesCache = false,
    ): array {
        $uncached = $inputIncludesCache
            ? max(0, $inputTokens - $cacheReadTokens - $cacheWriteTokens)
            : $inputTokens;

        return [
            'input_tokens'          => $inputTokens,
            'output_tokens'         => $outputTokens,
            'cache_read_tokens'     => $cacheReadTokens,
            'cache_write_tokens'    => $cacheWriteTokens,
            'uncached_input_tokens' => $uncached,
            'total_input_tokens'    => $uncached + $cacheReadTokens + $cacheWriteTokens,
            'reasoning_tokens'      => $reasoningTokens,
            'server_tool_use'       => $serverToolUse,
        ];
    }

    /**
     * Two usage arrays added together (for a turn made of several requests).
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    public static function sum(array $a, array $b): array
    {
        $out = $a;
        foreach ($b as $key => $value) {
            if (is_int($value)) {
                $out[$key] = (int) ($out[$key] ?? 0) + $value;
            } elseif (is_array($value)) {
                $out[$key] = self::sum(is_array($out[$key] ?? null) ? $out[$key] : [], $value);
            }
        }
        return $out;
    }

    /**
     * Integer counts from a provider's server tool usage object, e.g. Anthropic's
     * {"web_search_requests": 2, "web_fetch_requests": 1}.
     *
     * @param mixed $raw
     * @return array<string, int>
     */
    public static function counts($raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $key => $value) {
            if (is_int($value)) {
                $out[(string) $key] = $value;
            }
        }
        return $out;
    }
}
