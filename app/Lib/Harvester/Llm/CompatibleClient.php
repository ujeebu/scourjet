<?php
namespace App\Lib\Harvester\Llm;

/**
 * ScourJet's client for an OpenAI-compatible endpoint (Settings: an OpenAI-compatible connection: Ollama, LM Studio, vLLM,
 * OpenRouter, Groq, Mistral, Together, Gemini's compatibility endpoint...): Chat Completions at the connection's address,
 * with its key when it has one (no Authorization header without), sent through AiTransport. The protocol subset it uses,
 * and the only one promised: POST <address>/chat/completions with model, messages, max_tokens and temperature, and a
 * structured answer asked either as response_format json_schema (the default; strict mode only for a schema strict mode
 * takes) or, for a server that takes no schema (the connection's json option `object`), as response_format json_object
 * with the schema written into the instructions; the answer read from choices[0].message.content, its usage from
 * prompt_tokens and completion_tokens. No tool calls, no streaming, no reasoning settings. An answer that is no JSON of the
 * schema fails where it is read (StructuredAnswers), plainly. An answer cut at the output limit says so (finish_reason
 * length).
 */
final class CompatibleClient extends OpenAiClient
{
    protected function httpPost(string $url, array $payload, array $headers = []): array
    {
        if (!str_ends_with(rtrim($url, '/'), '/chat/completions')) { return $this->send($url, $payload, $headers); }
        $schema = $payload['response_format']['json_schema']['schema'] ?? null;
        if (is_array($schema)) {
            if (($this->config['json'] ?? 'schema') === 'object') {
                $payload['response_format'] = ['type' => 'json_object'];
                $payload['messages'] = self::withSchemaRule((array) ($payload['messages'] ?? []), $schema);
            } else {
                $payload['response_format']['json_schema']['strict'] = self::strictFits($schema);
            }
        }
        $raw = $this->send($url, $payload, $headers);
        $refusal = $raw['choices'][0]['message']['refusal'] ?? null;
        if (is_string($refusal) && trim($refusal) !== '') { $raw['choices'][0]['finish_reason'] = 'refusal'; }
        return $raw;
    }

    /**
     * What each address has said it wants instead of the plain Chat Completions parameters, learned from its own 400s:
     * max_completion_tokens in place of max_tokens, no temperature (OpenAI's API on its current models; most other
     * compatible servers take both). @var array<string, list<string>>
     */
    private static array $adapted = [];

    protected function send(string $url, array $payload, array $headers): array
    {
        if (trim((string) ($this->config['api_key'] ?? '')) === '') { unset($headers['Authorization']); }
        // A server that refuses a parameter is asked again without it, once per kind of refusal, and the address keeps the
        // adaptation for its next calls; any other error, or a second refusal of the same kind, goes up as it was.
        for ($tries = 0; ; $tries++) {
            try {
                return AiTransport::post($url, self::adapt($url, $payload), $headers);
            } catch (AiCallError $e) {
                $fix = $tries < 2 ? self::fixFor($e) : null;
                if ($fix === null || in_array($fix, self::$adapted[$url] ?? [], true)) { throw $e; }
                self::$adapted[$url][] = $fix;
            }
        }
    }

    /** The adaptation a server's refusal asks for, or null: a 400 naming max_tokens for max_completion_tokens, or the temperature. */
    private static function fixFor(AiCallError $e): ?string
    {
        if ($e->status !== 400) { return null; }
        $m = $e->getMessage();
        if (str_contains($m, 'max_tokens') && str_contains($m, 'max_completion_tokens')) { return 'max_completion_tokens'; }
        if (stripos($m, 'temperature') !== false && preg_match('/unsupported|not supported|does not support|only the default/i', $m) === 1) { return 'no_temperature'; }
        return null;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> the payload as the address wants it (self::$adapted) */
    private static function adapt(string $url, array $payload): array
    {
        foreach (self::$adapted[$url] ?? [] as $fix) {
            if ($fix === 'max_completion_tokens' && array_key_exists('max_tokens', $payload)) {
                $payload['max_completion_tokens'] = $payload['max_tokens'];
                unset($payload['max_tokens']);
            }
            if ($fix === 'no_temperature') { unset($payload['temperature']); }
        }
        return $payload;
    }

    /**
     * The messages with the answer's schema said in the instructions (JSON mode: the server is asked for JSON, not for this
     * shape). @param list<array<string, mixed>> $messages @param array<string, mixed> $schema @return list<array<string, mixed>>
     */
    private static function withSchemaRule(array $messages, array $schema): array
    {
        $rule = 'Answer with one JSON object only, no other text, matching this JSON schema: '
            . json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (($messages[0]['role'] ?? '') === 'system' && is_string($messages[0]['content'] ?? null)) {
            $messages[0]['content'] .= "\n\n" . $rule;
            return $messages;
        }
        return [['role' => 'system', 'content' => $rule], ...$messages];
    }
}
