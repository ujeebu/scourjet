<?php
namespace Taphra\Ai;

use Taphra\Ai\Schema\JsonSchema;
use Taphra\Ai\Stream\NdjsonParser;
use Taphra\Ai\Stream\StreamParser;
use Taphra\Ai\Wire\OllamaMessages;

/**
 * Ollama provider: local model inference, no cloud dependency.
 *
 * Requires Ollama running at http://localhost:11434 (configurable with base_url).
 * Supports: messages, streaming (NDJSON), tool calling, structured output (the schema is sent
 * as Ollama's "format" and the answer is checked against it), and embeddings.
 *
 * Config keys (or per-call options): base_url, model, max_tokens, temperature, think, keep_alive.
 */
class OllamaProvider extends AbstractProvider
{
    private const DEFAULT_MODEL = 'llama3';

    /**
     * The provider name: 'ollama'.
     */
    public function getName(): string
    {
        return 'ollama';
    }

    /**
     * Send one /api/chat request to the Ollama server and return the provider-neutral response.
     *
     * @throws AiException On an HTTP error or an answer that is not JSON
     * @throws AiStructuredOutputException When the structured answer is not JSON or off-schema
     */
    public function complete(array $messages, array $options = []): array
    {
        $url     = $this->configuredBaseUrl('http://localhost:11434') . '/api/chat';
        $payload = $this->buildPayload($messages, $options);
        $raw     = $this->httpPost($url, $payload, []);

        return $this->checkStructuredAnswer($this->normalizeResponse($raw));
    }

    /**
     * Stream the answer's text from /api/chat. Ollama streams NDJSON lines, not Server-Sent Events.
     */
    public function stream(array $messages, array $options = []): \Generator
    {
        $url     = $this->configuredBaseUrl('http://localhost:11434') . '/api/chat';
        $payload = $this->buildPayload($messages, $options);
        return $this->httpPostStream($url, $payload, []);
    }

    /**
     * Embed one text or a list of texts with /api/embeddings, one request per text. The model is
     * $options['model'], else the configured chat model. A string gives one vector, a list gives
     * one vector per text.
     */
    public function embed($input, array $options = [])
    {
        $url     = $this->configuredBaseUrl('http://localhost:11434') . '/api/embeddings';
        $inputs  = is_array($input) ? $input : [$input];
        $model   = $options['model'] ?? $this->config['model'] ?? self::DEFAULT_MODEL;

        $vectors = [];
        foreach ($inputs as $text) {
            $raw       = $this->httpPost($url, ['model' => $model, 'prompt' => $text], []);
            $vectors[] = $raw['embedding'] ?? [];
        }

        return is_array($input) ? $vectors : ($vectors[0] ?? []);
    }

    /**
     * Ollama streams one JSON object per line (NDJSON).
     */
    protected function streamParser(): StreamParser
    {
        return new NdjsonParser();
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function buildPayload(array $messages, array $options): array
    {
        // A structured answer is most reliable at temperature 0, unless the caller set one.
        $temperature = $options['temperature'] ?? $this->config['temperature']
            ?? ($this->outputSchema !== null ? 0 : 0.8);

        $payload = [
            'model'    => $options['model'] ?? $this->config['model'] ?? self::DEFAULT_MODEL,
            'messages' => OllamaMessages::convert($messages),
            'stream'   => false,
            'options'  => [
                'temperature' => $temperature,
                'num_predict' => $options['max_tokens'] ?? $this->config['max_tokens'] ?? 4096,
            ],
        ];

        $tools = $this->requestTools($options);
        if ($tools !== []) {
            $payload['tools'] = $this->openAiToolsPayload($tools);
        }

        if ($this->outputSchema !== null) {
            $payload['format'] = JsonSchema::forWire($this->outputSchema);
        }

        foreach (['think', 'keep_alive'] as $key) {
            $value = $options[$key] ?? $this->config[$key] ?? null;
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    /**
     * Turn an /api/chat answer into the provider-neutral response. Tool calls get ids call_0,
     * call_1 ... (Ollama gives none) and stop_reason becomes 'tool_calls' when the model called
     * tools.
     */
    private function normalizeResponse(array $raw): array
    {
        $message   = $raw['message'] ?? [];
        $toolCalls = [];
        foreach ($message['tool_calls'] ?? [] as $i => $tc) {
            $arguments = $tc['function']['arguments'] ?? [];
            if (is_string($arguments)) {
                $arguments = json_decode($arguments, true);
            }
            $toolCalls[] = [
                // Ollama gives tool calls no id: number them so results can be matched.
                'id'    => (string) ($tc['id'] ?? ('call_' . $i)),
                'name'  => (string) ($tc['function']['name'] ?? ''),
                'input' => is_array($arguments) ? $arguments : [],
            ];
        }

        $stop = $raw['done_reason'] ?? null;
        if (!is_string($stop) || $stop === '') {
            $stop = ($raw['done'] ?? true) ? 'stop' : 'length';
        }
        if ($toolCalls !== [] && $stop === 'stop') {
            $stop = 'tool_calls';
        }

        $response = [
            'content'     => (string) ($message['content'] ?? ''),
            'role'        => 'assistant',
            'tool_calls'  => $toolCalls,
            'stop_reason' => $stop,
            'usage'       => Usage::make(
                (int) ($raw['prompt_eval_count'] ?? 0),
                (int) ($raw['eval_count'] ?? 0),
            ),
            'raw'         => $raw,
        ];
        if (!empty($message['thinking']) && is_string($message['thinking'])) {
            $response['thinking'] = $message['thinking'];
        }
        return $response;
    }

    /**
     * The message.content of one NDJSON line, or null when it has none.
     */
    protected function extractStreamChunk(array $chunk): ?string
    {
        // Ollama streaming: message.content in each NDJSON line
        return $chunk['message']['content'] ?? null;
    }
}
