<?php
namespace Taphra\Ai;

use Taphra\Ai\Http\CurlTransport;
use Taphra\Ai\Http\HttpRequest;
use Taphra\Ai\Http\HttpStatusException;
use Taphra\Ai\Http\HttpTransport;
use Taphra\Ai\Schema\JsonSchema;
use Taphra\Ai\Schema\StructuredAnswer;
use Taphra\Ai\Stream\SseParser;
use Taphra\Ai\Stream\StreamParser;

/**
 * Shared base for all AI providers.
 * Handles the HTTP transport, logging, retry on rate limits, streaming, output schema,
 * and tool registration.
 */
abstract class AbstractProvider implements ProviderInterface
{
    /** Default total time allowed for a streamed response, in seconds. */
    private const STREAM_TIMEOUT = 600;

    /** @var array */
    protected $config = [];

    /** @var array|null JSON Schema for structured output */
    protected $outputSchema = null;

    /** @var array<int, AiTool|array> AiTool instances and raw provider tool definitions */
    protected $tools = [];

    /** @var bool */
    protected $loggingEnabled = true;

    /** Whether ai.log also gets the prompts and answers (logging.payloads, off by default). */
    protected bool $logPayloads = false;

    /** @var HttpTransport|null Null until first use: CurlTransport by default */
    protected ?HttpTransport $transport = null;

    /**
     * Keep the provider settings (api_key, model, base_url ...) and read the logging switches
     * from ai.yml. A 'transport' entry holding an HttpTransport replaces the default cURL
     * transport.
     */
    public function __construct(array $config = [])
    {
        $this->config         = $config;
        $this->loggingEnabled = (bool) AiConfig::get('logging.enabled', true);
        $this->logPayloads    = (bool) AiConfig::get('logging.payloads', false);
        if (($config['transport'] ?? null) instanceof HttpTransport) {
            $this->transport = $config['transport'];
        }
    }

    /**
     * Return a new instance that asks for answers matching this JSON Schema. complete() then
     * checks each answer against it and adds the decoded value to the response as "parsed".
     */
    public function withOutputSchema(array $schema): ProviderInterface
    {
        $clone               = clone $this;
        $clone->outputSchema = $schema;
        return $clone;
    }

    /**
     * Return a new instance with these tools available to the model.
     *
     * Each tool is an AiTool (run by your code) or a raw provider tool definition array, sent to
     * the provider as it is. Use raw definitions for provider server tools, e.g.
     * ['type' => 'web_search_20260209', 'name' => 'web_search'] for Anthropic or
     * ['type' => 'web_search'] for the OpenAI Responses API.
     *
     * @param array<int, AiTool|array> $tools
     */
    public function withTools(array $tools): ProviderInterface
    {
        foreach ($tools as $tool) {
            if (!$tool instanceof AiTool && !is_array($tool)) {
                throw new \InvalidArgumentException(
                    'A tool must be an AiTool or a raw provider tool definition array, got ' . get_debug_type($tool) . '.'
                );
            }
        }
        $clone        = clone $this;
        $clone->tools = array_values($tools);
        return $clone;
    }

    /**
     * What, besides the messages and the per-call options, changes this
     * provider's answer: its class, its settings (model, max_tokens,
     * temperature, base URL ...), the output schema and the tools.
     * CachedProvider builds its cache key from it. Credentials and the HTTP
     * transport are left out.
     *
     * @return array<string, mixed>
     */
    public function cacheIdentity(): array
    {
        $config = $this->config;
        foreach (array_keys($config) as $name) {
            if ($name === 'transport' || preg_match('/^(api_?key|api_?secret|secret|password|token|access_token|auth|authorization)$/i', (string) $name)) {
                unset($config[$name]);
            }
        }
        return [
            'class'  => static::class,
            'config' => $config,
            'schema' => $this->outputSchema,
            'tools'  => array_map(static fn($tool) => $tool instanceof AiTool
                ? ['name' => $tool->name(), 'description' => $tool->description(), 'input' => $tool->inputSchema()]
                : $tool, $this->tools),
        ];
    }

    /**
     * Return a new instance that sends its requests through $transport.
     */
    public function withTransport(HttpTransport $transport): static
    {
        $clone            = clone $this;
        $clone->transport = $transport;
        return $clone;
    }

    // ── HTTP helpers ──────────────────────────────────────────────────────────

    protected function transport(): HttpTransport
    {
        return $this->transport ??= new CurlTransport();
    }

    /**
     * POST a JSON payload and return the decoded JSON answer. Retries on HTTP 429.
     */
    protected function httpPost(string $url, array $payload, array $headers = []): array
    {
        $attempts    = max(1, (int) AiConfig::get('rate_limiting.retry_attempts', 3));
        $baseDelayMs = (int) AiConfig::get('rate_limiting.retry_base_delay_ms', 500);

        $lastError = null;
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $result = $this->sendJson($url, $payload, $headers);
                $this->logRequest($url, $payload, $result);
                return $result;
            } catch (AiRateLimitException $e) {
                $lastError = $e;
                if ($i < $attempts - 1) {
                    usleep($baseDelayMs * (2 ** $i) * 1000);
                }
            } catch (\Throwable $e) {
                $this->logRequest($url, $payload, [], $e);
                throw $e;
            }
        }

        $lastError ??= new AiException('AI request failed after retries');
        $this->logRequest($url, $payload, [], $lastError);
        throw $lastError;
    }

    /**
     * POST a JSON payload with streaming on and yield text deltas as they arrive.
     *
     * @return \Generator<int, string>
     */
    protected function httpPostStream(string $url, array $payload, array $headers = []): \Generator
    {
        $payload['stream'] = true;
        $this->logRequest($url, $payload, ['streaming' => true]);
        return $this->streamEvents($url, $payload, $headers);
    }

    /**
     * The parser for this provider's stream format. Server-Sent Events by default.
     */
    protected function streamParser(): StreamParser
    {
        return new SseParser();
    }

    /**
     * The error message a stream event carries, or null when it is not an error event.
     * Matches {"type": "error", "error": {...}} (Anthropic), {"error": {...}} (OpenAI) and
     * {"error": "..."} (Ollama).
     */
    protected function streamError(array $event): ?string
    {
        if (!array_key_exists('error', $event) || $event['error'] === null) {
            return null;
        }
        $error = $event['error'];
        if (is_string($error)) {
            return $error;
        }
        if (is_array($error)) {
            return (string) ($error['message'] ?? $error['type'] ?? json_encode($error));
        }
        return 'unknown error';
    }

    /**
     * Extract the text delta from a streaming chunk. Provider-specific.
     */
    abstract protected function extractStreamChunk(array $chunk): ?string;

    /**
     * The exception for an HTTP error answer: the provider's own message when it has one.
     */
    protected function providerError(int $status, string $body): AiException
    {
        if ($status === 429) {
            return new AiRateLimitException('Rate limit exceeded' . $this->errorDetail($body));
        }
        $message = $this->errorMessage($body);
        return new AiException("AI provider error (HTTP $status): " . ($message ?? 'no error message'));
    }

    /**
     * Base URL from config, without a trailing slash.
     */
    protected function configuredBaseUrl(string $default): string
    {
        return rtrim((string) ($this->config['base_url'] ?? $default), '/');
    }

    /**
     * POST the payload once (no retry) and return the decoded JSON answer.
     *
     * @throws AiRateLimitException On HTTP 429
     * @throws AiException On any other HTTP error, or a body that is not a JSON object or array
     */
    private function sendJson(string $url, array $payload, array $headers): array
    {
        $response = $this->transport()->post(new HttpRequest(
            $url,
            $this->buildHeaders($headers),
            $this->encode($payload),
            $this->timeout(false),
        ));

        if ($response->status === 429 || $response->status >= 400) {
            throw $this->providerError($response->status, $response->body);
        }

        $data = json_decode($response->body, true);
        if (!is_array($data)) {
            $shown = strlen($response->body) > 500 ? substr($response->body, 0, 500) . '...' : $response->body;
            throw new AiException("Invalid JSON response from AI provider (status {$response->status}): $shown");
        }
        return $data;
    }

    /**
     * @return \Generator<int, string>
     */
    private function streamEvents(string $url, array $payload, array $headers): \Generator
    {
        $request = new HttpRequest($url, $this->buildHeaders($headers), $this->encode($payload), $this->timeout(true));
        $parser  = $this->streamParser();

        try {
            foreach ($this->transport()->stream($request) as $chunk) {
                foreach ($parser->feed($chunk) as $event) {
                    $text = $this->streamEventText($event);
                    if ($text !== null) {
                        yield $text;
                    }
                }
                if ($parser->done()) {
                    return;
                }
            }
        } catch (HttpStatusException $e) {
            throw $this->providerError($e->status, $e->responseBody);
        }

        foreach ($parser->finish() as $event) {
            $text = $this->streamEventText($event);
            if ($text !== null) {
                yield $text;
            }
        }
    }

    /**
     * The text one stream event carries, or null when it carries none.
     *
     * @throws AiException When the event is an error event (see streamError())
     */
    private function streamEventText(array $event): ?string
    {
        $error = $this->streamError($event);
        if ($error !== null) {
            throw new AiException("AI provider stream error: $error");
        }
        return $this->extractStreamChunk($event);
    }

    /**
     * The request timeout in seconds: the timeout setting, else agent.timeout_seconds (120).
     * A streamed answer can take minutes, so it gets stream_timeout, by default at least 600.
     */
    private function timeout(bool $streaming): int
    {
        $base = (int) ($this->config['timeout'] ?? AiConfig::get('agent.timeout_seconds', 120));
        if (!$streaming) {
            return $base;
        }
        return (int) ($this->config['stream_timeout'] ?? max($base, self::STREAM_TIMEOUT));
    }

    /**
     * The payload as a JSON string.
     *
     * @throws AiException When it cannot be encoded (invalid UTF-8, for example)
     */
    private function encode(array $payload): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new AiException('The request could not be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(array $extra): array
    {
        $headers = ['Content-Type' => 'application/json'];
        foreach ($extra as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }
        return $headers;
    }

    /**
     * The provider's message in an error body: error.message, a string error, or message,
     * else the raw body cut to 500 characters. Null when the body is empty.
     */
    private function errorMessage(string $body): ?string
    {
        $data = json_decode($body, true);
        if (is_array($data)) {
            $error = $data['error'] ?? null;
            if (is_array($error) && isset($error['message'])) {
                return (string) $error['message'];
            }
            if (is_string($error) && $error !== '') {
                return $error;
            }
            if (isset($data['message']) && is_string($data['message'])) {
                return $data['message'];
            }
        }
        $body = trim($body);
        if ($body === '') {
            return null;
        }
        return strlen($body) > 500 ? substr($body, 0, 500) . '...' : $body;
    }

    /**
     * The error message of $body as a ": message" suffix, or '' when there is none.
     */
    private function errorDetail(string $body): string
    {
        $message = $this->errorMessage($body);
        return $message === null ? '' : ": $message";
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    /**
     * One line in app/tmp/Log/ai.log per request (logging.enabled, on by
     * default): time, provider, URL, model, and the usage or the error.
     * Prompts and answers can hold personal data, so they are logged only
     * with logging.payloads: true (with logging.redact_fields removed).
     */
    private function logRequest(string $url, array $payload, array $response, ?\Throwable $error = null): void
    {
        if (!$this->loggingEnabled) {
            return;
        }

        $entry = [
            'time'     => date('Y-m-d H:i:s'),
            'provider' => $this->getName(),
            'url'      => $url,
            'model'    => $payload['model'] ?? ($this->config['model'] ?? null),
        ];
        if ($error !== null) {
            $entry['error'] = get_class($error) . ': ' . $error->getMessage();
        } else {
            $entry['usage'] = isset($response['streaming']) ? 'stream' : ($response['usage'] ?? null);
        }
        if ($this->logPayloads) {
            $redact            = (array) AiConfig::get('logging.redact_fields', ['api_key', 'authorization']);
            $entry['request']  = $this->redactPayload($payload, $redact);
            $entry['response'] = isset($response['streaming']) ? 'stream' : $this->redactPayload($response, $redact);
        }

        if (defined('APP_TMP_PATH')) {
            $logDir = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0775, true);
            }
            @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'ai.log', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * Replace with '[REDACTED]' every value whose key contains one of $fields (case-insensitive),
     * at any depth. Only leaf values are replaced: a matching key that holds an array keeps its
     * contents, which are checked key by key.
     */
    private function redactPayload(array $data, array $fields): array
    {
        array_walk_recursive($data, function (&$v, $k) use ($fields) {
            foreach ($fields as $f) {
                if (stripos((string) $k, $f) !== false) {
                    $v = '[REDACTED]';
                }
            }
        });
        return $data;
    }

    // ── Structured output ─────────────────────────────────────────────────────

    /**
     * When an output schema is set, decode the answer, check it against the schema and add it
     * to the response as "parsed". A turn that calls tools is returned as it is.
     *
     * The exception carries the response (response(), usage()), so a billed call whose answer
     * fails the check can still be counted.
     *
     * @throws AiStructuredOutputException When the answer is declined, cut, not JSON, or off-schema
     */
    protected function checkStructuredAnswer(array $response): array
    {
        if ($this->outputSchema === null || !empty($response['tool_calls'])) {
            return $response;
        }
        try {
            $response['parsed'] = StructuredAnswer::fromResponse($response, $this->outputSchema);
        } catch (AiStructuredOutputException $e) {
            throw AiStructuredOutputException::withResponse($e, $response);
        }
        return $response;
    }

    // ── Tool schema helpers ───────────────────────────────────────────────────

    /**
     * The tools for one request: the instance's tools plus $options['tools'].
     *
     * @return array<int, AiTool|array>
     */
    protected function requestTools(array $options): array
    {
        return array_values(array_merge($this->tools, (array) ($options['tools'] ?? [])));
    }

    /**
     * The instance's tools in Anthropic's format. Raw definitions pass through unchanged.
     */
    protected function buildToolsPayload(): array
    {
        return $this->anthropicToolsPayload($this->tools);
    }

    /**
     * The instance's tools in OpenAI Chat Completions' format. Raw definitions pass through unchanged.
     */
    protected function buildToolsPayloadOpenAi(): array
    {
        return $this->openAiToolsPayload($this->tools);
    }

    /**
     * @param array<int, AiTool|array> $tools
     */
    protected function anthropicToolsPayload(array $tools): array
    {
        return array_map(fn($t) => $t instanceof AiTool ? [
            'name'         => $t->name(),
            'description'  => $t->description(),
            'input_schema' => JsonSchema::forToolInput($t->inputSchema()),
        ] : $t, array_values($tools));
    }

    /**
     * @param array<int, AiTool|array> $tools
     */
    protected function openAiToolsPayload(array $tools): array
    {
        return array_map(fn($t) => $t instanceof AiTool ? [
            'type'     => 'function',
            'function' => [
                'name'        => $t->name(),
                'description' => $t->description(),
                'parameters'  => JsonSchema::forToolInput($t->inputSchema()),
            ],
        ] : $t, array_values($tools));
    }

    /**
     * The AiTool named $name among this instance's tools, or null. Raw provider tool definitions
     * and per-call tools are not searched.
     */
    protected function findTool(string $name): ?AiTool
    {
        foreach ($this->tools as $tool) {
            if ($tool instanceof AiTool && $tool->name() === $name) {
                return $tool;
            }
        }
        return null;
    }
}
