<?php
namespace Taphra\Ai;

/**
 * Common contract for all AI providers.
 */
interface ProviderInterface
{
    /**
     * Send a chat/messages request and return the full response.
     *
     * @param  array  $messages  Messages in the provider-neutral format (see Message):
     *                           ['role' => 'user|assistant|system|tool', 'content' => '...', ...]
     * @param  array  $options   Provider-specific overrides (model, max_tokens, temperature, tools, ...)
     * @return array{
     *   content: string,
     *   role: string,
     *   tool_calls: list<array{id: string, name: string, input: array}>,
     *   usage: array{input_tokens: int, output_tokens: int, cache_read_tokens?: int,
     *                cache_write_tokens?: int, uncached_input_tokens?: int, total_input_tokens?: int,
     *                reasoning_tokens?: int, server_tool_use?: array<string, int>},
     *   stop_reason: string,
     *   raw: array,
     *   native?: array,
     *   thinking?: string,
     *   parsed?: array
     * }
     *   "native" is the provider's own copy of the turn, to send back unchanged (see Message);
     *   "parsed" is the decoded structured answer when an output schema is set (see Usage for
     *   the usage keys).
     */
    public function complete(array $messages, array $options = []): array;

    /**
     * Stream a chat/messages request, yielding text chunks as a Generator.
     *
     * @param  array  $messages
     * @param  array  $options
     * @return \Generator<string>  Each yield is a text delta string
     */
    public function stream(array $messages, array $options = []): \Generator;

    /**
     * Generate an embedding vector for the given text.
     *
     * @param  string|string[]  $input  One or more texts to embed
     * @return float[]|float[][]  Single vector or array of vectors
     */
    public function embed($input, array $options = []);

    /**
     * Return the provider name (e.g. 'anthropic', 'openai', 'ollama').
     */
    public function getName(): string;

    /**
     * Return a new instance configured with an output schema for structured output.
     */
    public function withOutputSchema(array $schema): self;

    /**
     * Return a new instance with additional tools available to the model.
     *
     * @param  array<int, AiTool|array>  $tools  AiTool instances, or raw provider tool definitions
     *                                           (server tools) sent to the provider unchanged
     */
    public function withTools(array $tools): self;
}
