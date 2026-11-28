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
     * @param  array  $messages  Array of ['role' => 'user|assistant|system', 'content' => '...']
     * @param  array  $options   Provider-specific overrides (model, max_tokens, temperature, tools, …)
     * @return array{
     *   content: string,
     *   role: string,
     *   usage: array{input_tokens: int, output_tokens: int},
     *   stop_reason: string,
     *   raw: array
     * }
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
     * @param  AiTool[]  $tools
     */
    public function withTools(array $tools): self;
}
