<?php
namespace Taphra\Ai;

/**
 * Shared base for all AI providers.
 * Handles logging, rate-limiting, retry, output schema, and tool registration.
 */
abstract class AbstractProvider implements ProviderInterface
{
    /** @var array */
    protected $config = [];

    /** @var array|null JSON Schema for structured output */
    protected $outputSchema = null;

    /** @var AiTool[] */
    protected $tools = [];

    /** @var bool */
    protected $loggingEnabled = true;

    public function __construct(array $config = [])
    {
        $this->config         = $config;
        $this->loggingEnabled = (bool) AiConfig::get('logging.enabled', true);
    }

    public function withOutputSchema(array $schema): ProviderInterface
    {
        $clone               = clone $this;
        $clone->outputSchema = $schema;
        return $clone;
    }

    public function withTools(array $tools): ProviderInterface
    {
        $clone        = clone $this;
        $clone->tools = $tools;
        return $clone;
    }

    // ── HTTP helpers ──────────────────────────────────────────────────────────

    protected function httpPost(string $url, array $payload, array $headers = []): array
    {
        $attempts    = (int) AiConfig::get('rate_limiting.retry_attempts', 3);
        $baseDelayMs = (int) AiConfig::get('rate_limiting.retry_base_delay_ms', 500);

        $lastError = null;
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $result = $this->curlPost($url, $payload, $headers);
                $this->logRequest($url, $payload, $result);
                return $result;
            } catch (AiRateLimitException $e) {
                $lastError = $e;
                $delayMs   = $baseDelayMs * (2 ** $i);
                usleep($delayMs * 1000);
            } catch (\Throwable $e) {
                throw $e;
            }
        }

        throw $lastError ?? new AiException('AI request failed after retries');
    }

    protected function httpPostStream(string $url, array $payload, array $headers = []): \Generator
    {
        $this->logRequest($url, $payload, ['streaming' => true]);
        return $this->curlStream($url, $payload, $headers);
    }

    private function curlPost(string $url, array $payload, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => $this->buildHeaders($headers),
            CURLOPT_TIMEOUT        => (int) AiConfig::get('agent.timeout_seconds', 120),
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $body    = curl_exec($ch);
        $status  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            throw new AiException("cURL error: $curlErr");
        }

        $data = json_decode((string) $body, true);
        if ($data === null) {
            throw new AiException("Invalid JSON response from AI provider (status $status): $body");
        }

        if ($status === 429) {
            throw new AiRateLimitException('Rate limit exceeded');
        }

        if ($status >= 400) {
            $msg = $data['error']['message'] ?? $data['error'] ?? "HTTP $status";
            throw new AiException("AI provider error: $msg");
        }

        return $data;
    }

    private function curlStream(string $url, array $payload, array $headers): \Generator
    {
        $payload['stream'] = true;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => $this->buildHeaders($headers),
            CURLOPT_TIMEOUT        => (int) AiConfig::get('agent.timeout_seconds', 120),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_WRITEFUNCTION  => null, // will be handled by callback
        ]);

        // Use a pipe to buffer SSE lines
        $buffer = '';
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use (&$buffer) {
            $buffer .= $data;
            return strlen($data);
        });

        curl_exec($ch);
        curl_close($ch);

        // Parse SSE data lines
        foreach (explode("\n", $buffer) as $line) {
            $line = trim($line);
            if (strpos($line, 'data: ') === 0) {
                $json = substr($line, 6);
                if ($json === '[DONE]') {
                    break;
                }
                $chunk = json_decode($json, true);
                if ($chunk !== null) {
                    $text = $this->extractStreamChunk($chunk);
                    if ($text !== null) {
                        yield $text;
                    }
                }
            }
        }
    }

    private function buildHeaders(array $extra): array
    {
        $base = ['Content-Type: application/json'];
        foreach ($extra as $k => $v) {
            $base[] = "$k: $v";
        }
        return $base;
    }

    /**
     * Extract the text delta from a streaming chunk. Provider-specific.
     */
    abstract protected function extractStreamChunk(array $chunk): ?string;

    // ── Logging ───────────────────────────────────────────────────────────────

    private function logRequest(string $url, array $payload, array $response): void
    {
        if (!$this->loggingEnabled) {
            return;
        }

        $redact = AiConfig::get('logging.redact_fields', ['api_key', 'authorization']);
        $safe   = $this->redactPayload($payload, (array) $redact);

        $entry = [
            'time'     => date('Y-m-d H:i:s'),
            'provider' => $this->getName(),
            'url'      => $url,
            'request'  => $safe,
            'response' => isset($response['streaming']) ? 'stream' : ($response['usage'] ?? ''),
        ];

        if (defined('APP_TMP_PATH')) {
            $logFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'ai.log';
            @file_put_contents($logFile, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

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

    // ── Tool schema helpers ───────────────────────────────────────────────────

    protected function buildToolsPayload(): array
    {
        return array_map(fn(AiTool $t) => [
            'name'        => $t->name(),
            'description' => $t->description(),
            'input_schema' => $t->inputSchema(),
        ], $this->tools);
    }

    protected function buildToolsPayloadOpenAi(): array
    {
        return array_map(fn(AiTool $t) => [
            'type'     => 'function',
            'function' => [
                'name'        => $t->name(),
                'description' => $t->description(),
                'parameters'  => $t->inputSchema(),
            ],
        ], $this->tools);
    }

    protected function findTool(string $name): ?AiTool
    {
        foreach ($this->tools as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }
        return null;
    }
}
