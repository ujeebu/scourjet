<?php
namespace Taphra\Ai;

/**
 * OpenAI provider (GPT-4o family).
 *
 * Supports: messages, streaming, function calling, structured output
 * (JSON mode / response_format), and text-embedding-3-small/large.
 */
class OpenAiProvider extends AbstractProvider
{
    public function getName(): string
    {
        return 'openai';
    }

    public function complete(array $messages, array $options = []): array
    {
        $url    = rtrim($this->config['base_url'] ?? 'https://api.openai.com/v1', '/') . '/chat/completions';
        $apiKey = $this->config['api_key'] ?? '';

        $payload = $this->buildPayload($messages, $options);
        $raw     = $this->httpPost($url, $payload, ['Authorization' => 'Bearer ' . $apiKey]);

        return $this->normalizeResponse($raw);
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        $url    = rtrim($this->config['base_url'] ?? 'https://api.openai.com/v1', '/') . '/chat/completions';
        $apiKey = $this->config['api_key'] ?? '';

        $payload = $this->buildPayload($messages, $options);
        return $this->httpPostStream($url, $payload, ['Authorization' => 'Bearer ' . $apiKey]);
    }

    public function embed($input, array $options = [])
    {
        $url    = rtrim($this->config['base_url'] ?? 'https://api.openai.com/v1', '/') . '/embeddings';
        $apiKey = $this->config['api_key'] ?? '';

        $payload = [
            'model' => $options['model'] ?? 'text-embedding-3-small',
            'input' => $input,
        ];

        $raw     = $this->httpPost($url, $payload, ['Authorization' => 'Bearer ' . $apiKey]);
        $vectors = array_column($raw['data'] ?? [], 'embedding');
        return is_array($input) ? $vectors : ($vectors[0] ?? []);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * Serialize a content block array to OpenAI's multimodal format.
     *
     * Internal format:
     *   ['type' => 'image', 'url' => '...']
     *   ['type' => 'image', 'base64' => '...', 'mime' => 'image/png']
     *   ['type' => 'text',  'text'   => '...']
     */
    private function serializeContentBlocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? 'text';
            if ($type === 'text') {
                $out[] = ['type' => 'text', 'text' => $block['text'] ?? ''];
            } elseif ($type === 'image') {
                if (!empty($block['base64'])) {
                    $mime = $block['mime'] ?? 'image/jpeg';
                    $out[] = ['type' => 'image_url', 'image_url' => [
                        'url' => "data:{$mime};base64,{$block['base64']}",
                    ]];
                } elseif (!empty($block['url'])) {
                    $out[] = ['type' => 'image_url', 'image_url' => ['url' => $block['url']]];
                }
            }
        }
        return $out;
    }

    private function buildPayload(array $messages, array $options): array
    {
        // Normalize multimodal content arrays
        $normalizedMessages = [];
        foreach ($messages as $m) {
            if (is_array($m['content'] ?? null)) {
                $m['content'] = $this->serializeContentBlocks($m['content']);
            }
            $normalizedMessages[] = $m;
        }

        $payload = [
            'model'    => $options['model']      ?? $this->config['model']      ?? 'gpt-4o',
            'messages' => $normalizedMessages,
            'max_tokens' => $options['max_tokens'] ?? $this->config['max_tokens'] ?? 4096,
        ];

        if (isset($options['temperature']) || isset($this->config['temperature'])) {
            $payload['temperature'] = $options['temperature'] ?? $this->config['temperature'];
        }

        // Function/tool calling
        $tools = array_merge($this->tools, $options['tools'] ?? []);
        if (!empty($tools)) {
            $this->tools       = $tools;
            $payload['tools']  = $this->buildToolsPayloadOpenAi();
        }

        // Structured output — JSON mode
        if ($this->outputSchema !== null) {
            $payload['response_format'] = [
                'type'        => 'json_schema',
                'json_schema' => [
                    'name'   => 'structured_output',
                    'schema' => $this->outputSchema,
                    'strict' => true,
                ],
            ];
        }

        return $payload;
    }

    private function normalizeResponse(array $raw): array
    {
        $choice    = $raw['choices'][0] ?? [];
        $message   = $choice['message'] ?? [];
        $content   = $message['content'] ?? '';
        $toolCalls = [];

        foreach ($message['tool_calls'] ?? [] as $tc) {
            $toolCalls[] = [
                'id'    => $tc['id'],
                'name'  => $tc['function']['name'],
                'input' => json_decode($tc['function']['arguments'] ?? '{}', true) ?? [],
            ];
        }

        return [
            'content'    => (string) $content,
            'role'       => 'assistant',
            'tool_calls' => $toolCalls,
            'stop_reason' => $choice['finish_reason'] ?? 'stop',
            'usage'      => [
                'input_tokens'  => $raw['usage']['prompt_tokens']     ?? 0,
                'output_tokens' => $raw['usage']['completion_tokens'] ?? 0,
            ],
            'raw'        => $raw,
        ];
    }

    protected function extractStreamChunk(array $chunk): ?string
    {
        // OpenAI SSE: choices[0].delta.content
        return $chunk['choices'][0]['delta']['content'] ?? null;
    }
}
