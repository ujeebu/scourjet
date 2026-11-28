<?php
namespace Taphra\Ai;

/**
 * Ollama provider — local model inference, no cloud dependency.
 *
 * Requires Ollama running at http://localhost:11434 (configurable).
 * Supports: messages, streaming, embeddings.
 */
class OllamaProvider extends AbstractProvider
{
    public function getName(): string
    {
        return 'ollama';
    }

    public function complete(array $messages, array $options = []): array
    {
        $url     = rtrim($this->config['base_url'] ?? 'http://localhost:11434', '/') . '/api/chat';
        $payload = $this->buildPayload($messages, $options);
        $raw     = $this->httpPost($url, $payload, []);

        return $this->normalizeResponse($raw);
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        $url     = rtrim($this->config['base_url'] ?? 'http://localhost:11434', '/') . '/api/chat';
        $payload = $this->buildPayload($messages, $options);
        return $this->httpPostStream($url, $payload, []);
    }

    public function embed($input, array $options = [])
    {
        $url     = rtrim($this->config['base_url'] ?? 'http://localhost:11434', '/') . '/api/embeddings';
        $inputs  = is_array($input) ? $input : [$input];
        $model   = $options['model'] ?? $this->config['model'] ?? 'llama3';

        $vectors = [];
        foreach ($inputs as $text) {
            $raw       = $this->httpPost($url, ['model' => $model, 'prompt' => $text], []);
            $vectors[] = $raw['embedding'] ?? [];
        }

        return is_array($input) ? $vectors : ($vectors[0] ?? []);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function buildPayload(array $messages, array $options): array
    {
        return [
            'model'    => $options['model']      ?? $this->config['model']      ?? 'llama3',
            'messages' => $messages,
            'stream'   => false,
            'options'  => [
                'temperature' => $options['temperature'] ?? $this->config['temperature'] ?? 0.8,
                'num_predict' => $options['max_tokens']  ?? $this->config['max_tokens']  ?? 4096,
            ],
        ];
    }

    private function normalizeResponse(array $raw): array
    {
        $message = $raw['message'] ?? [];

        return [
            'content'    => $message['content'] ?? '',
            'role'       => 'assistant',
            'tool_calls' => [],
            'stop_reason' => $raw['done'] ? 'stop' : 'length',
            'usage'      => [
                'input_tokens'  => $raw['prompt_eval_count']  ?? 0,
                'output_tokens' => $raw['eval_count']         ?? 0,
            ],
            'raw'        => $raw,
        ];
    }

    protected function extractStreamChunk(array $chunk): ?string
    {
        // Ollama streaming: message.content in each chunk
        return $chunk['message']['content'] ?? null;
    }
}
