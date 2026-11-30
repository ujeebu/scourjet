<?php
namespace Taphra\Ai;

use Taphra\Ai\Schema\JsonSchema;
use Taphra\Ai\Wire\AnthropicMessages;
use Taphra\Ai\Wire\AnthropicModels;

/**
 * Anthropic provider (Messages API).
 *
 * Supports: messages, streaming, tool use (client tools and server tools such as web search),
 * adaptive thinking, structured output, prompt cache usage, and text embeddings through
 * Voyage AI.
 *
 * Config keys (ai.yml providers.anthropic, or the constructor array):
 *   api_key, base_url, model, max_tokens, temperature, top_p, top_k
 *   thinking           e.g. ['type' => 'adaptive', 'display' => 'summarized']
 *   effort             low | medium | high | xhigh | max (sent as output_config.effort)
 *   betas              list of anthropic-beta values
 *   api_version        anthropic-version header (default 2023-06-01)
 *   structured_output  'output_format' (default for Anthropic models from 4.1 on) or 'tool'
 *   max_continuations  how many times a turn paused by server tools is resumed (default 5)
 * Each can also be passed per call in $options.
 */
class AnthropicProvider extends AbstractProvider
{
    private const API_VERSION         = '2023-06-01';
    private const NO_SAMPLING_VERSION = '2026-10-21';
    private const DEFAULT_MODEL       = 'claude-opus-5-5';
    private const DEFAULT_MAX         = 16000;
    private const MAX_CONTINUATIONS   = 5;
    private const JSON_TOOL           = '__json_output__';
    private const SAMPLING            = ['temperature', 'top_p', 'top_k'];

    /**
     * The provider name: 'anthropic'.
     */
    public function getName(): string
    {
        return 'anthropic';
    }

    /**
     * Send one Messages API request and return the provider-neutral response. A turn paused by
     * server tools (stop_reason pause_turn) is sent back and resumed up to max_continuations
     * times; the content blocks and the usage of all those calls are merged into one response.
     *
     * @throws AiRateLimitException When HTTP 429 persists after the configured retries
     * @throws AiException On any other HTTP or provider error
     * @throws AiStructuredOutputException When the structured answer is declined, cut, not JSON, or off-schema
     */
    public function complete(array $messages, array $options = []): array
    {
        $url     = $this->configuredBaseUrl('https://api.anthropic.com/v1') . '/messages';
        $payload = $this->buildPayload($messages, $options);
        $headers = $this->headers($options);

        $raw    = $this->httpPost($url, $payload, $headers);
        $blocks = is_array($raw['content'] ?? null) ? $raw['content'] : [];
        $usage  = $this->usage($raw['usage'] ?? []);

        // A turn paused by the server tool loop: send it back as it is and the API resumes it.
        $max  = (int) ($options['max_continuations'] ?? $this->config['max_continuations'] ?? self::MAX_CONTINUATIONS);
        $base = $payload['messages'];
        for ($i = 0; $i < $max && ($raw['stop_reason'] ?? null) === 'pause_turn'; $i++) {
            $payload['messages'] = array_merge($base, [[
                'role'    => 'assistant',
                'content' => AnthropicMessages::replay($blocks),
            ]]);
            $raw    = $this->httpPost($url, $payload, $headers);
            $blocks = array_merge($blocks, is_array($raw['content'] ?? null) ? $raw['content'] : []);
            $usage  = Usage::sum($usage, $this->usage($raw['usage'] ?? []));
        }

        $raw['content'] = $blocks;
        return $this->checkStructuredAnswer($this->normalizeResponse($raw, $usage));
    }

    /**
     * Stream the answer's text deltas from the Messages API. Only text deltas are yielded:
     * thinking, tool input and usage are not reported while streaming.
     */
    public function stream(array $messages, array $options = []): \Generator
    {
        $url     = $this->configuredBaseUrl('https://api.anthropic.com/v1') . '/messages';
        $payload = $this->buildPayload($messages, $options);

        return $this->httpPostStream($url, $payload, $this->headers($options));
    }

    /**
     * Embed one text or a list of texts through Voyage AI (voyage-3 unless $options['model']
     * names another model), since Anthropic has no embeddings API. A string gives one vector,
     * a list gives one vector per text.
     *
     * @throws AiException When no Voyage AI key is set (voyage_api_key or VOYAGE_API_KEY)
     */
    public function embed($input, array $options = [])
    {
        // Anthropic partners with Voyage AI for embeddings
        $url    = 'https://api.voyageai.com/v1/embeddings';
        $apiKey = $this->config['voyage_api_key'] ?? (getenv('VOYAGE_API_KEY') ?: '');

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
     * @return array<string, string>
     */
    private function headers(array $options): array
    {
        $headers = [
            'x-api-key'         => (string) ($this->config['api_key'] ?? ''),
            'anthropic-version' => (string) ($this->config['api_version'] ?? self::API_VERSION),
        ];
        $betas = $options['betas'] ?? $this->config['betas'] ?? [];
        $betas = is_string($betas) ? array_map('trim', explode(',', $betas)) : (array) $betas;
        $betas = array_values(array_filter($betas, fn($b) => is_string($b) && $b !== ''));
        if ($betas !== []) {
            $headers['anthropic-beta'] = implode(',', $betas);
        }
        return $headers;
    }

    /**
     * The Messages API request body for these messages and options. Sampling settings are sent
     * only where the model and API version accept them, and an output schema becomes either
     * output_config.format or a forced tool call, depending on structuredMode().
     */
    private function buildPayload(array $messages, array $options): array
    {
        $converted = AnthropicMessages::convert($messages);
        $model     = (string) ($options['model'] ?? $this->config['model'] ?? self::DEFAULT_MODEL);

        $payload = [
            'model'      => $model,
            'max_tokens' => (int) ($options['max_tokens'] ?? $this->config['max_tokens'] ?? self::DEFAULT_MAX),
            'messages'   => $converted['messages'],
        ];

        if ($converted['system'] !== '') {
            $payload['system'] = $converted['system'];
        }

        // Sampling settings only for models that take them (Opus 4.7 and later reject them),
        // and never on API version 2026-10-21 or later, which rejects them on every model.
        $version = (string) ($this->config['api_version'] ?? self::API_VERSION);
        if (AnthropicModels::acceptsSampling($model) && strcmp($version, self::NO_SAMPLING_VERSION) < 0) {
            foreach (self::SAMPLING as $key) {
                $value = $options[$key] ?? $this->config[$key] ?? null;
                if ($value !== null) {
                    $payload[$key] = $value;
                }
            }
        }

        $thinking = $options['thinking'] ?? $this->config['thinking'] ?? null;
        if (is_array($thinking) && $thinking !== []) {
            $payload['thinking'] = $thinking;
        }

        $outputConfig = [];
        $effort       = $options['effort'] ?? $this->config['effort'] ?? null;
        if (is_string($effort) && $effort !== '') {
            $outputConfig['effort'] = $effort;
        }

        $tools = $this->requestTools($options);
        if ($tools !== []) {
            $payload['tools'] = $this->anthropicToolsPayload($tools);
        }
        if (isset($options['tool_choice'])) {
            $payload['tool_choice'] = $options['tool_choice'];
        }

        if ($this->outputSchema !== null) {
            if ($this->structuredMode($model, $options) === 'tool') {
                // Older models: the schema as a tool the model must call.
                $payload['tools'] = [[
                    'name'         => self::JSON_TOOL,
                    'description'  => 'Output structured JSON matching the provided schema.',
                    'input_schema' => JsonSchema::forToolInput($this->outputSchema),
                ]];
                $payload['tool_choice'] = ['type' => 'tool', 'name' => self::JSON_TOOL];
            } else {
                $outputConfig['format'] = [
                    'type'   => 'json_schema',
                    'schema' => JsonSchema::forWire(JsonSchema::closeObjects($this->outputSchema)),
                ];
            }
        }

        if ($outputConfig !== []) {
            $payload['output_config'] = $outputConfig;
        }

        return $payload;
    }

    /**
     * How to ask for a structured answer: 'output_format' (native JSON schema output) or 'tool'
     * (a forced call of a tool whose input is the schema). The structured_output setting wins,
     * else the model decides.
     */
    private function structuredMode(string $model, array $options): string
    {
        $mode = $options['structured_output'] ?? $this->config['structured_output'] ?? null;
        if ($mode === 'tool' || $mode === 'output_format') {
            return $mode;
        }
        return AnthropicModels::supportsOutputFormat($model) ? 'output_format' : 'tool';
    }

    /**
     * The provider-neutral usage for a Messages API usage block, cache and server tool counts included.
     */
    private function usage(array $raw): array
    {
        return Usage::make(
            (int) ($raw['input_tokens'] ?? 0),
            (int) ($raw['output_tokens'] ?? 0),
            (int) ($raw['cache_read_input_tokens'] ?? 0),
            (int) ($raw['cache_creation_input_tokens'] ?? 0),
            0,
            Usage::counts($raw['server_tool_use'] ?? []),
        );
    }

    /**
     * Turn a Messages API answer into the provider-neutral response. In 'tool' structured mode
     * the forced tool call's input becomes the content as JSON instead of a tool call. $usage,
     * when given, replaces the usage of $raw (complete() passes the sum over resumed turns).
     */
    private function normalizeResponse(array $raw, ?array $usage = null): array
    {
        $content   = '';
        $thinking  = '';
        $toolCalls = [];

        foreach ($raw['content'] ?? [] as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'text') {
                $content .= $block['text'] ?? '';
            } elseif ($type === 'thinking') {
                $thinking .= $block['thinking'] ?? '';
            } elseif ($type === 'tool_use') {
                // Structured output extraction (forced-tool mode)
                if (($block['name'] ?? '') === self::JSON_TOOL) {
                    $content = (string) json_encode($block['input'] ?? new \stdClass());
                } else {
                    $toolCalls[] = [
                        'id'    => (string) ($block['id'] ?? ''),
                        'name'  => (string) ($block['name'] ?? ''),
                        'input' => is_array($block['input'] ?? null) ? $block['input'] : [],
                    ];
                }
            }
        }

        $response = [
            'content'     => $content,
            'role'        => 'assistant',
            'tool_calls'  => $toolCalls,
            'stop_reason' => $raw['stop_reason'] ?? 'end_turn',
            'usage'       => $usage ?? $this->usage($raw['usage'] ?? []),
            'raw'         => $raw,
            'native'      => ['format' => Message::NATIVE_ANTHROPIC, 'blocks' => $raw['content'] ?? []],
        ];
        if ($thinking !== '') {
            $response['thinking'] = $thinking;
        }
        return $response;
    }

    /**
     * The text of a content_block_delta event carrying a text delta, or null for any other event.
     */
    protected function extractStreamChunk(array $chunk): ?string
    {
        // Anthropic SSE: text deltas arrive in content_block_delta events
        if (($chunk['type'] ?? '') === 'content_block_delta' && ($chunk['delta']['type'] ?? 'text_delta') === 'text_delta') {
            return $chunk['delta']['text'] ?? null;
        }
        return null;
    }
}
