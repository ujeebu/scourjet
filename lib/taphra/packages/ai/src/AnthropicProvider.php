<?php
namespace Taphra\Ai;

/**
 * Anthropic Claude provider.
 *
 * Supports: messages, streaming, tool use, structured output (JSON mode),
 * and text embeddings via voyage-3 (Anthropic's embedding endpoint).
 */
class AnthropicProvider extends AbstractProvider
{
    private const API_VERSION = '2023-06-01';
    private const BETA_TOOLS  = 'tools-2024-04-04';

    public function getName(): string
    {
        return 'anthropic';
    }

    public function complete(array $messages, array $options = []): array
    {
        $url     = rtrim($this->config['base_url'] ?? 'https://api.anthropic.com/v1', '/') . '/messages';
        $apiKey  = $this->config['api_key'] ?? '';
        $payload = $this->buildPayload($messages, $options);

        $headers = [
            'x-api-key'         => $apiKey,
            'anthropic-version' => self::API_VERSION,
        ];
        if (!empty($payload['tools'])) {
            $headers['anthropic-beta'] = self::BETA_TOOLS;
        }

        $raw = $this->httpPost($url, $payload, $headers);

        return $this->normalizeResponse($raw);
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        $url     = rtrim($this->config['base_url'] ?? 'https://api.anthropic.com/v1', '/') . '/messages';
        $apiKey  = $this->config['api_key'] ?? '';
        $payload = $this->buildPayload($messages, $options);

        $headers = [
            'x-api-key'         => $apiKey,
            'anthropic-version' => self::API_VERSION,
        ];

        return $this->httpPostStream($url, $payload, $headers);
    }

    public function embed($input, array $options = [])
    {
        // Anthropic partners with Voyage AI for embeddings
        $url    = 'https://api.voyageai.com/v1/embeddings';
        $apiKey = $this->config['voyage_api_key'] ?? getenv('VOYAGE_API_KEY') ?? '';

        if (empty($apiKey)) {
            throw new AiException(
                'Anthropic embeddings require a Voyage AI API key. ' .
                'Set voyage_api_key in ai.yml or VOYAGE_API_KEY env var.'
            );
        }

        $payload = [
            'input' => is_array($input) ? $input : [$input],
            'model' => $options['model'] ?? 'voyage-3',
        ];

        $raw = $this->httpPost($url, $payload, ['Authorization' => 'Bearer ' . $apiKey]);

        $vectors = array_column($raw['data'] ?? [], 'embedding');
        return is_array($input) ? $vectors : ($vectors[0] ?? []);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * Serialize a content block array to Anthropic's multimodal format.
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
                    $out[] = ['type' => 'image', 'source' => [
                        'type'       => 'base64',
                        'media_type' => $block['mime'] ?? 'image/jpeg',
                        'data'       => $block['base64'],
                    ]];
                } elseif (!empty($block['url'])) {
                    $out[] = ['type' => 'image', 'source' => [
                        'type' => 'url',
                        'url'  => $block['url'],
                    ]];
                }
            }
        }
        return $out;
    }

    private function buildPayload(array $messages, array $options): array
    {
        // Separate system messages from conversation
        $system  = '';
        $convMsgs = [];
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'system') {
                $system = is_array($m['content']) ? ($m['content'][0]['text'] ?? '') : $m['content'];
            } else {
                // Normalize multimodal content arrays
                $msg = $m;
                if (is_array($m['content'] ?? null)) {
                    $msg['content'] = $this->serializeContentBlocks($m['content']);
                }
                $convMsgs[] = $msg;
            }
        }

        $payload = [
            'model'      => $options['model']      ?? $this->config['model']      ?? 'claude-opus-4-6',
            'max_tokens' => $options['max_tokens'] ?? $this->config['max_tokens'] ?? 4096,
            'messages'   => $convMsgs,
        ];

        if ($system !== '') {
            $payload['system'] = $system;
        }

        if (isset($options['temperature']) || isset($this->config['temperature'])) {
            $payload['temperature'] = $options['temperature'] ?? $this->config['temperature'];
        }

        // Tool use
        $tools = array_merge($this->tools, $options['tools'] ?? []);
        if (!empty($tools)) {
            $this->tools    = $tools;
            $payload['tools'] = $this->buildToolsPayload();
        }

        // Structured output via JSON mode
        if ($this->outputSchema !== null) {
            $payload['tools'] = [[
                'name'        => '__json_output__',
                'description' => 'Output structured JSON matching the provided schema.',
                'input_schema' => $this->outputSchema,
            ]];
            $payload['tool_choice'] = ['type' => 'tool', 'name' => '__json_output__'];
        }

        return $payload;
    }

    private function normalizeResponse(array $raw): array
    {
        $content    = '';
        $toolCalls  = [];
        $stopReason = $raw['stop_reason'] ?? 'end_turn';

        foreach ($raw['content'] ?? [] as $block) {
            if ($block['type'] === 'text') {
                $content .= $block['text'];
            } elseif ($block['type'] === 'tool_use') {
                // Structured output extraction
                if ($block['name'] === '__json_output__') {
                    $content = json_encode($block['input']);
                } else {
                    $toolCalls[] = [
                        'id'    => $block['id'],
                        'name'  => $block['name'],
                        'input' => $block['input'],
                    ];
                }
            }
        }

        return [
            'content'    => $content,
            'role'       => 'assistant',
            'tool_calls' => $toolCalls,
            'stop_reason' => $stopReason,
            'usage'      => [
                'input_tokens'  => $raw['usage']['input_tokens']  ?? 0,
                'output_tokens' => $raw['usage']['output_tokens'] ?? 0,
            ],
            'raw'        => $raw,
        ];
    }

    protected function extractStreamChunk(array $chunk): ?string
    {
        // Anthropic SSE: content_block_delta events
        if (($chunk['type'] ?? '') === 'content_block_delta') {
            return $chunk['delta']['text'] ?? null;
        }
        return null;
    }
}
