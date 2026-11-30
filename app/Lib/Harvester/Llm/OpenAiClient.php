<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\OpenAiProvider;

/**
 * ScourJet's OpenAI client: Taphra's OpenAiProvider (Chat Completions), each request shaped as OpenAI's current models
 * take it before it goes. Those are reasoning models: the output room is max_completion_tokens (they refuse max_tokens),
 * no sampling setting is sent (they refuse temperature, top_p, logprobs and top_logprobs), and the request names the
 * effort its caller named (withEffort, the effort of the call's purpose: reasoning_effort). Their thinking counts in
 * the output room, so a request whose room is SMALL_ROOM or less asks no reasoning (none; the lowest effort for a model
 * that refuses none). A model of a family before the reasoning ones (a GPT generation under FIRST_REASONING: GPT-3.5 to
 * GPT-4.5, ChatGPT-4o, each dated or fine-tuned id of them) is sent its sampling settings and no effort, as before. A
 * structured answer's schema is sent in strict mode only when strict mode takes it (strictFits); Taphra's own client
 * always asks strict mode, which OpenAI refuses for a schema with an optional property or an open object. Without
 * strict mode the schema still shapes the answer, and the answer is checked where it is read (StructuredAnswers). An
 * answer cut at the output limit, its thinking included, ends on finish reason length, which Taphra's client reports as
 * its stop reason: the engine tells it from an unreadable one (AnswerCut). An answer the model declined comes with its
 * refusal in the message and no content: it ends on stop reason refusal, which the engine reads as a declined answer
 * (AnswerRefused), never as an unreadable one. Every other request (an embedding) is sent as Taphra sends it.
 *
 * Self-hosted, Llm\TaphraLlm uses it in place of Taphra's own client (ProviderClients).
 */
class OpenAiClient extends OpenAiProvider implements TakesEffort
{
    use ReadsStructuredAnswers;

    /**
     * Taphra's client on the Chat Completions API, the requests this client shapes (Taphra 1.0 sends a reasoning model of
     * OpenAI's own API to the Responses API instead), unless the configuration names one (api).
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config + ['api' => 'chat']);
    }

    /** The output room, in tokens, at or under which a request asks no reasoning: its answer needs the whole room. */
    public const SMALL_ROOM = 512;

    /** The sampling settings OpenAI's current models refuse. */
    private const SAMPLING = ['temperature', 'top_p', 'logprobs', 'top_logprobs'];

    /** ScourJet's effort levels (Effort) as OpenAI's reasoning_effort. */
    private const EFFORT = ['low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'];

    /** The models that refuse reasoning effort none (their model pages, 2026-11-21), each asked LOWEST in its place. */
    private const REFUSE_NONE = ['gpt-6.2-astra', 'gpt-6.2-sol'];
    private const LOWEST = 'low';

    /** The first GPT generation of OpenAI's reasoning models: an earlier one takes sampling settings and no reasoning effort. */
    private const FIRST_REASONING = 5;

    /** A model id's GPT generation (ChatGPT's too), a fine-tuned id's (ft:) included. */
    private const GENERATION = '/^(?:ft:)?(?:chat)?gpt-(\d+)/';

    /** The effort the requests name (Effort's level), null for none. */
    private ?string $effort = null;

    public function withEffort(?string $effort): static
    {
        $c = clone $this;
        $c->effort = ModelRequest::level($effort);
        return $c;
    }

    /** The keywords whose values are schemas nested in a schema (by name or in a list); `items` holds one, or a list. */
    private const NESTED = ['properties', '$defs', 'definitions', 'anyOf', 'oneOf', 'allOf', 'prefixItems'];

    protected function httpPost(string $url, array $payload, array $headers = []): array
    {
        // Only a chat request is shaped (an embedding goes to another endpoint).
        if (!str_ends_with(rtrim($url, '/'), '/chat/completions')) { return $this->send($url, $payload, $headers); }
        $raw = $this->send($url, $this->shaped($payload), $headers);
        // Taphra reads the finish reason as the stop reason: a declined answer says so.
        $refusal = $raw['choices'][0]['message']['refusal'] ?? null;
        if (is_string($refusal) && trim($refusal) !== '') { $raw['choices'][0]['finish_reason'] = 'refusal'; }
        return $raw;
    }

    /**
     * One request sent: through ScourJet's own transport (AiTransport: bounded retries honouring Retry-After, errors by kind
     * for the routing) on a connection of the install's routing; else as Taphra's client sends it. The decoded answer.
     */
    protected function send(string $url, array $payload, array $headers): array
    {
        return $this->routed ? AiTransport::post($url, $payload, $headers) : parent::httpPost($url, $payload, $headers);
    }

    /** Whether this client is a connection's of the install's routing (ProviderClients::forConnection). */
    protected bool $routed = false;

    /** This client, sending through AiTransport (a connection of the install's routing). */
    public function routed(): static
    {
        $c = clone $this;
        $c->routed = true;
        return $c;
    }

    /**
     * True when strict mode takes $schema: an object at its root, and every object in it, however deep, closed
     * (additionalProperties false) with every one of its properties required.
     * @param array<string, mixed> $schema
     */
    public static function strictFits(array $schema): bool
    {
        return self::isObject($schema) && self::fits($schema);
    }

    /**
     * A chat request as the model takes it: max_tokens sent as max_completion_tokens, in its place; strict mode only for a
     * schema it takes; to a reasoning model, no sampling setting and the request's reasoning effort.
     * @param array<string, mixed> $payload @return array<string, mixed>
     */
    private function shaped(array $payload): array
    {
        $model = strtolower(trim((string) ($payload['model'] ?? '')));
        $reasons = !self::beforeReasoning($model);
        $out = [];
        foreach ($payload as $key => $value) {
            if ($reasons && in_array($key, self::SAMPLING, true)) { continue; }
            $out[$key === 'max_tokens' ? 'max_completion_tokens' : $key] = $value;
        }
        $schema = $out['response_format']['json_schema']['schema'] ?? null;
        if (is_array($schema)) { $out['response_format']['json_schema']['strict'] = self::strictFits($schema); }
        $effort = $reasons ? $this->reasoningEffort($model, $out['max_completion_tokens'] ?? null) : null;
        return $out + ($effort !== null ? ['reasoning_effort' => $effort] : []);
    }

    /**
     * True when $model is of a family before OpenAI's reasoning models: a GPT generation under FIRST_REASONING. The o-series,
     * GPT-5 and every later generation, and an id of no GPT generation, are reasoning models.
     */
    private static function beforeReasoning(string $model): bool
    {
        return preg_match(self::GENERATION, $model, $m) === 1 && (int) $m[1] < self::FIRST_REASONING;
    }

    /** The reasoning effort a request to $model with output room $room names: none for a small room, else the client's (null: none named). */
    private function reasoningEffort(string $model, mixed $room): ?string
    {
        if (is_numeric($room) && (int) $room <= self::SMALL_ROOM) {
            foreach (self::REFUSE_NONE as $id) {
                if (str_contains($model, $id)) { return self::LOWEST; }
            }
            return 'none';
        }
        return $this->effort !== null ? self::EFFORT[$this->effort] : null;
    }

    /** @param array<string, mixed> $schema */
    private static function fits(array $schema): bool
    {
        if (self::isObject($schema)) {
            if (($schema['additionalProperties'] ?? null) !== false) { return false; }
            $properties = is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : [];
            $required = is_array($schema['required'] ?? null) ? array_map('strval', $schema['required']) : [];
            if (array_diff($properties, $required) !== []) { return false; }
        }
        foreach (self::nested($schema) as $inner) {
            if (!self::fits($inner)) { return false; }
        }
        return true;
    }

    /** @param array<string, mixed> $schema */
    private static function isObject(array $schema): bool
    {
        return in_array('object', (array) ($schema['type'] ?? []), true) || is_array($schema['properties'] ?? null);
    }

    /**
     * The schemas nested in $schema: its properties, definitions and choices, and its items.
     * @param array<string, mixed> $schema @return list<array<string, mixed>>
     */
    private static function nested(array $schema): array
    {
        $found = [];
        foreach (self::NESTED as $key) {
            foreach (is_array($schema[$key] ?? null) ? $schema[$key] : [] as $inner) {
                if (is_array($inner)) { $found[] = $inner; }
            }
        }
        $items = $schema['items'] ?? null;
        if (is_array($items)) { array_push($found, ...(array_is_list($items) ? array_values(array_filter($items, 'is_array')) : [$items])); }
        return $found;
    }
}
