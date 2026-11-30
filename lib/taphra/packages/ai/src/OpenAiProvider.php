<?php
namespace Taphra\Ai;

use Taphra\Ai\Schema\JsonSchema;
use Taphra\Ai\Wire\OpenAiChatMessages;
use Taphra\Ai\Wire\OpenAiModels;
use Taphra\Ai\Wire\OpenAiResponsesInput;

/**
 * OpenAI provider, and any OpenAI-compatible server (set base_url).
 *
 * Talks to either of OpenAI's two APIs:
 *   - Responses (/v1/responses): used by default for OpenAI's reasoning models (o-series,
 *     GPT-5 and later) on api.openai.com. Tool calls on those models need it.
 *   - Chat Completions (/v1/chat/completions): used for earlier models (GPT-4o, GPT-4.1, ...)
 *     and for every other base_url, since compatible servers implement this one.
 * Force one with config or option 'api' => 'responses' | 'chat'.
 *
 * Parameters follow the model family: reasoning models get max_completion_tokens (Chat) or
 * max_output_tokens (Responses), the reasoning effort when one is set, and no sampling
 * settings, which they reject. Earlier models get max_tokens and temperature / top_p as before.
 * Override the family detection with 'reasoning_model' => true | false.
 *
 * Other config keys (or per-call options): api_key, base_url, model, max_tokens, temperature,
 * top_p, effort (low | medium | high ...), strict (true | false; default: strict only when the
 * schema meets strict mode's rules), store (Responses API).
 *
 * Supports: messages, streaming, function calling, server tools (raw tool definitions, e.g.
 * ['type' => 'web_search'] on the Responses API), structured output, and embeddings.
 */
class OpenAiProvider extends AbstractProvider
{
    private const DEFAULT_MODEL = 'gpt-4o';
    private const DEFAULT_MAX   = 4096;
    private const SAMPLING      = ['temperature', 'top_p'];

    /**
     * The provider name: 'openai'.
     */
    public function getName(): string
    {
        return 'openai';
    }

    /**
     * Send one request through the Responses or the Chat Completions API (see resolveApi()) and
     * return the provider-neutral response. With an output schema set, the decoded answer is
     * checked and added as "parsed".
     *
     * @throws AiRateLimitException When HTTP 429 persists after the configured retries
     * @throws AiException On any other HTTP or provider error
     * @throws AiStructuredOutputException When the structured answer is declined, cut, not JSON, or off-schema
     */
    public function complete(array $messages, array $options = []): array
    {
        $headers = ['Authorization' => 'Bearer ' . ($this->config['api_key'] ?? '')];

        if ($this->resolveApi($options) === 'responses') {
            $raw = $this->httpPost($this->url('/responses'), $this->buildResponsesPayload($messages, $options), $headers);
            return $this->checkStructuredAnswer($this->normalizeResponsesResponse($raw));
        }

        $raw = $this->httpPost($this->url('/chat/completions'), $this->buildPayload($messages, $options), $headers);
        return $this->checkStructuredAnswer($this->normalizeResponse($raw));
    }

    /**
     * Stream the answer's text deltas from the Responses or the Chat Completions API. Only text
     * is yielded: tool calls and usage are not reported while streaming.
     */
    public function stream(array $messages, array $options = []): \Generator
    {
        $headers = ['Authorization' => 'Bearer ' . ($this->config['api_key'] ?? '')];

        if ($this->resolveApi($options) === 'responses') {
            return $this->httpPostStream($this->url('/responses'), $this->buildResponsesPayload($messages, $options), $headers);
        }
        return $this->httpPostStream($this->url('/chat/completions'), $this->buildPayload($messages, $options), $headers);
    }

    /**
     * Embed one text or a list of texts with the embeddings endpoint (text-embedding-3-small
     * unless $options['model'] names another model). A string gives one vector, a list gives
     * one vector per text; an answer without data gives an empty array.
     */
    public function embed($input, array $options = [])
    {
        $payload = [
            'model' => $options['model'] ?? 'text-embedding-3-small',
            'input' => $input,
        ];

        $raw     = $this->httpPost($this->url('/embeddings'), $payload, ['Authorization' => 'Bearer ' . ($this->config['api_key'] ?? '')]);
        $vectors = array_column($raw['data'] ?? [], 'embedding');
        return is_array($input) ? $vectors : ($vectors[0] ?? []);
    }

    // ── API and model family ──────────────────────────────────────────────────

    /**
     * 'responses' or 'chat' for a request with these options.
     */
    private function resolveApi(array $options): string
    {
        $api = $options['api'] ?? $this->config['api'] ?? null;
        if ($api === 'responses' || $api === 'chat') {
            return $api;
        }
        $host     = (string) parse_url($this->url(''), PHP_URL_HOST);
        $official = $host === 'api.openai.com';
        return $official && $this->isReasoning($this->model($options), $options) ? 'responses' : 'chat';
    }

    /**
     * Whether $model is a reasoning model (o-series, GPT-5 and later), which takes different
     * parameters. The reasoning_model option or setting, when a bool, overrides the name check.
     */
    private function isReasoning(string $model, array $options): bool
    {
        $flag = $options['reasoning_model'] ?? $this->config['reasoning_model'] ?? null;
        return is_bool($flag) ? $flag : OpenAiModels::isReasoning($model);
    }

    /**
     * The model for this request: the per-call option, else the config, else gpt-4o.
     */
    private function model(array $options): string
    {
        return (string) ($options['model'] ?? $this->config['model'] ?? self::DEFAULT_MODEL);
    }

    /**
     * The full endpoint URL for $path under the configured base URL (default https://api.openai.com/v1).
     */
    private function url(string $path): string
    {
        return $this->configuredBaseUrl('https://api.openai.com/v1') . $path;
    }

    // ── Chat Completions ──────────────────────────────────────────────────────

    private function buildPayload(array $messages, array $options): array
    {
        $model     = $this->model($options);
        $reasoning = $this->isReasoning($model, $options);
        $maxTokens = (int) ($options['max_tokens'] ?? $this->config['max_tokens'] ?? self::DEFAULT_MAX);

        $payload = [
            'model'    => $model,
            'messages' => OpenAiChatMessages::convert($messages),
        ];
        $payload[$reasoning ? 'max_completion_tokens' : 'max_tokens'] = $maxTokens;

        if ($reasoning) {
            $effort = $this->effort($options);
            if ($effort !== null) {
                $payload['reasoning_effort'] = $effort;
            }
        } else {
            $payload += $this->sampling($options);
        }

        $tools = $this->requestTools($options);
        if ($tools !== []) {
            $payload['tools'] = $this->openAiToolsPayload($tools);
        }
        if (isset($options['tool_choice'])) {
            $payload['tool_choice'] = $options['tool_choice'];
        }

        if ($this->outputSchema !== null) {
            $payload['response_format'] = [
                'type'        => 'json_schema',
                'json_schema' => [
                    'name'   => 'structured_output',
                    'schema' => JsonSchema::forWire($this->outputSchema),
                    'strict' => $this->strict($options),
                ],
            ];
        }

        return $payload;
    }

    /**
     * Turn a Chat Completions answer into the provider-neutral response (see
     * ProviderInterface::complete()). A non-empty refusal sets stop_reason to 'refusal'.
     */
    private function normalizeResponse(array $raw): array
    {
        $choice    = $raw['choices'][0] ?? [];
        $message   = $choice['message'] ?? [];
        $toolCalls = [];

        foreach ($message['tool_calls'] ?? [] as $tc) {
            $toolCalls[] = [
                'id'    => (string) ($tc['id'] ?? ''),
                'name'  => (string) ($tc['function']['name'] ?? ''),
                'input' => $this->decodeArguments($tc['function']['arguments'] ?? '{}'),
            ];
        }

        $stop    = $choice['finish_reason'] ?? 'stop';
        $refusal = $message['refusal'] ?? null;
        if (is_string($refusal) && trim($refusal) !== '') {
            $stop = 'refusal';
        }

        $usage = $raw['usage'] ?? [];
        return [
            'content'     => (string) ($message['content'] ?? ''),
            'role'        => 'assistant',
            'tool_calls'  => $toolCalls,
            'stop_reason' => $stop,
            'usage'       => Usage::make(
                (int) ($usage['prompt_tokens'] ?? 0),
                (int) ($usage['completion_tokens'] ?? 0),
                (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0),
                0,
                (int) ($usage['completion_tokens_details']['reasoning_tokens'] ?? 0),
                [],
                true,
            ),
            'raw'         => $raw,
        ];
    }

    // ── Responses API ─────────────────────────────────────────────────────────

    private function buildResponsesPayload(array $messages, array $options): array
    {
        $model     = $this->model($options);
        $reasoning = $this->isReasoning($model, $options);
        $converted = OpenAiResponsesInput::convert($messages);

        $payload = ['model' => $model, 'input' => $converted['input']];
        if ($converted['instructions'] !== '') {
            $payload['instructions'] = $converted['instructions'];
        }
        $payload['max_output_tokens'] = (int) ($options['max_tokens'] ?? $this->config['max_tokens'] ?? self::DEFAULT_MAX);

        if ($reasoning) {
            $effort = $this->effort($options);
            if ($effort !== null) {
                $payload['reasoning'] = ['effort' => $effort];
            }
        } else {
            $payload += $this->sampling($options);
        }

        $tools = $this->requestTools($options);
        if ($tools !== []) {
            $payload['tools'] = array_map(function ($t) {
                if (!$t instanceof AiTool) {
                    return $t;
                }
                // Strict only when the schema meets strict mode's rules (the API rejects it otherwise).
                return [
                    'type'        => 'function',
                    'name'        => $t->name(),
                    'description' => $t->description(),
                    'parameters'  => JsonSchema::forToolInput($t->inputSchema()),
                    'strict'      => JsonSchema::fitsStrict($t->inputSchema()),
                ];
            }, $tools);
        }
        if (isset($options['tool_choice'])) {
            $payload['tool_choice'] = $options['tool_choice'];
        }

        if ($this->outputSchema !== null) {
            $payload['text'] = ['format' => [
                'type'   => 'json_schema',
                'name'   => 'structured_output',
                'schema' => JsonSchema::forWire($this->outputSchema),
                'strict' => $this->strict($options),
            ]];
        }

        $store = $options['store'] ?? $this->config['store'] ?? null;
        if (is_bool($store)) {
            $payload['store'] = $store;
            if ($store === false && $reasoning) {
                // Without stored state, reasoning items travel back encrypted.
                $payload['include'] = ['reasoning.encrypted_content'];
            }
        }

        return $payload;
    }

    /**
     * Turn a Responses API answer into the provider-neutral response: output text, function
     * calls, and reasoning summaries as "thinking". Hosted tool calls (web_search_call ...) count
     * as server tool use, an answer cut by max_output_tokens gets stop_reason 'length', and the
     * output items are kept as "native" so the turn can be sent back unchanged.
     */
    private function normalizeResponsesResponse(array $raw): array
    {
        $content   = '';
        $thinking  = '';
        $toolCalls = [];
        $refused   = false;
        $serverUse = [];

        foreach ($raw['output'] ?? [] as $item) {
            $type = (string) ($item['type'] ?? '');
            if ($type === 'message') {
                foreach ($item['content'] ?? [] as $part) {
                    if (($part['type'] ?? '') === 'output_text') {
                        $content .= (string) ($part['text'] ?? '');
                    } elseif (($part['type'] ?? '') === 'refusal') {
                        $refused = true;
                    }
                }
            } elseif ($type === 'function_call') {
                $toolCalls[] = [
                    'id'    => (string) ($item['call_id'] ?? $item['id'] ?? ''),
                    'name'  => (string) ($item['name'] ?? ''),
                    'input' => $this->decodeArguments($item['arguments'] ?? '{}'),
                ];
            } elseif ($type === 'reasoning') {
                foreach ($item['summary'] ?? [] as $part) {
                    $thinking .= (string) ($part['text'] ?? '');
                }
            } elseif (str_ends_with($type, '_call')) {
                // A hosted tool the API ran itself (web_search_call, file_search_call, ...)
                $key             = substr($type, 0, -5) . '_requests';
                $serverUse[$key] = ($serverUse[$key] ?? 0) + 1;
            }
        }

        $status = (string) ($raw['status'] ?? 'completed');
        if ($refused) {
            $stop = 'refusal';
        } elseif ($status === 'incomplete') {
            $reason = (string) ($raw['incomplete_details']['reason'] ?? '');
            $stop   = $reason === 'max_output_tokens' ? 'length' : ($reason !== '' ? $reason : 'incomplete');
        } elseif ($toolCalls !== []) {
            $stop = 'tool_calls';
        } else {
            $stop = 'stop';
        }

        $usage    = $raw['usage'] ?? [];
        $response = [
            'content'     => $content,
            'role'        => 'assistant',
            'tool_calls'  => $toolCalls,
            'stop_reason' => $stop,
            'usage'       => Usage::make(
                (int) ($usage['input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0),
                0,
                (int) ($usage['output_tokens_details']['reasoning_tokens'] ?? 0),
                $serverUse,
                true,
            ),
            'raw'         => $raw,
            'native'      => ['format' => Message::NATIVE_OPENAI_RESPONSES, 'items' => $raw['output'] ?? []],
        ];
        if ($thinking !== '') {
            $response['thinking'] = $thinking;
        }
        return $response;
    }

    // ── Shared ────────────────────────────────────────────────────────────────

    private function effort(array $options): ?string
    {
        $effort = $options['effort'] ?? $this->config['effort'] ?? null;
        return is_string($effort) && $effort !== '' ? $effort : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function sampling(array $options): array
    {
        $out = [];
        foreach (self::SAMPLING as $key) {
            if (isset($options[$key]) || isset($this->config[$key])) {
                $out[$key] = $options[$key] ?? $this->config[$key];
            }
        }
        return $out;
    }

    /**
     * Whether to ask strict schema mode: as configured, else only when the schema meets
     * strict mode's rules (OpenAI rejects a strict request whose schema does not).
     */
    private function strict(array $options): bool
    {
        $strict = $options['strict'] ?? $this->config['strict'] ?? null;
        if (is_bool($strict)) {
            return $strict;
        }
        return JsonSchema::fitsStrict((array) $this->outputSchema);
    }

    /**
     * @param mixed $arguments
     * @return array<mixed>
     */
    private function decodeArguments($arguments): array
    {
        if (is_array($arguments)) {
            return $arguments;
        }
        $decoded = json_decode((string) $arguments, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The error message of a Responses API 'error' or 'response.failed' event, else the generic
     * check of AbstractProvider. Null when the event is not an error.
     */
    protected function streamError(array $event): ?string
    {
        $type = $event['type'] ?? null;
        if ($type === 'error') {
            return (string) ($event['message'] ?? $event['error']['message'] ?? $event['code'] ?? 'unknown error');
        }
        if ($type === 'response.failed') {
            return (string) ($event['response']['error']['message'] ?? 'the response failed');
        }
        return parent::streamError($event);
    }

    /**
     * The text delta of a stream event: response.output_text.delta on the Responses API,
     * choices[0].delta.content on Chat Completions. Null for events without text.
     */
    protected function extractStreamChunk(array $chunk): ?string
    {
        $type = $chunk['type'] ?? null;
        if (is_string($type) && str_starts_with($type, 'response.')) {
            // Responses API: text arrives in response.output_text.delta events
            return $type === 'response.output_text.delta' ? ($chunk['delta'] ?? null) : null;
        }
        // Chat Completions: choices[0].delta.content
        return $chunk['choices'][0]['delta']['content'] ?? null;
    }
}
