<?php
namespace App\Lib\Harvester\Llm;

/**
 * One LLM call as a recording keys it: what it is for (the caller's role: extract, judge,
 * evaluator, single_record, reveal, planner, llm, ...), the model, the kind (a completion or a
 * structured extract), the messages, the output schema and the other parameters.
 *
 * The key is the sha256 of all of that, normalised: line ends and trailing blanks of the
 * messages, the order of keys in the schema and parameters, and the model option (the model is
 * keyed on its own). Secret-looking parameters (keys, tokens, auth headers) are left out of the
 * key and of what is stored (params()). Any other change to the prompt is another key, by
 * design: a replay then misses and says which purpose to record again.
 */
final class LlmCall
{
    /** Parameter names never stored nor keyed: credentials and headers. */
    private const SECRET_PARAM = '/^(x-)?(api[_-]?key|key|auth|authori[sz]ation|bearer|headers?|cookies?|password|secret|client[_-]?secret|(access|auth|api|refresh|bearer|session)?[_-]?token)$/i';

    /**
     * @param list<array{role?:string,content?:mixed}> $messages
     * @param array<string,mixed>|null $schema null for a completion
     * @param array<string,mixed> $params the call's options
     * @param string $caller the class that asked (reports only, not keyed)
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $model,
        public readonly string $kind,
        public readonly array $messages,
        public readonly ?array $schema,
        public readonly array $params = [],
        public readonly string $caller = '',
    ) {}

    public function key(): string
    {
        return hash('sha256', (string) json_encode([
            'v' => 1,
            'purpose' => $this->purpose,
            'model' => $this->model,
            'kind' => $this->kind,
            'messages' => $this->normalisedMessages(),
            'schema' => self::canonical($this->schema),
            'params' => self::canonical($this->params()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The key of what the call is about, whatever it is told to do with it: the purpose, the kind,
     * the schema's fingerprint (schemaFingerprint) and the text of every message that is not the
     * system prompt (a page's text, a batch of rows). A replay falls back to it when the exact key
     * misses (LlmReplay): an edit to the instructions keeps the same content key, so the recorded
     * answer for the same page is served and reported as content-keyed (it may not reflect the
     * new instructions: the live canary checks that). The model is left out too.
     */
    public function contentKey(): string
    {
        $content = array_values(array_filter($this->normalisedMessages(), static fn(array $m): bool => $m['role'] !== 'system'));
        return hash('sha256', (string) json_encode([
            'v' => 1,
            'purpose' => $this->purpose,
            'kind' => $this->kind,
            'schema' => self::schemaFingerprint($this->schema),
            'content' => array_column($content, 'content'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The key of the instructions alone (the prompt's version): the purpose, the kind, the model,
     * the system prompt, the schema and the parameters, without the content. The canary records
     * the prompt keys a live run asked with (bin/canary.php); a replay that served a content-keyed
     * answer under a prompt key no canary has seen relies on answers to an untested prompt.
     */
    public function promptKey(): string
    {
        $system = array_values(array_filter($this->normalisedMessages(), static fn(array $m): bool => $m['role'] === 'system'));
        return hash('sha256', (string) json_encode([
            'v' => 1,
            'purpose' => $this->purpose,
            'kind' => $this->kind,
            'model' => $this->model,
            'system' => array_column($system, 'content'),
            'schema' => self::canonical($this->schema),
            'params' => self::canonical($this->params()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * A schema's shape as the names of its properties at every depth (sorted), without the
     * descriptions, the types and the engine's own markers (a name starting with "_"): a reworded
     * field description or a new marker keeps it, a column added or removed changes it. '' for a
     * completion (no schema).
     */
    public static function schemaFingerprint(?array $schema): string
    {
        if ($schema === null) { return ''; }
        $names = [];
        $walk = static function (mixed $node, string $path) use (&$walk, &$names): void {
            if (!is_array($node)) { return; }
            foreach ((array) ($node['properties'] ?? []) as $name => $sub) {
                if (str_starts_with((string) $name, '_')) { continue; }
                $names[] = $path . $name;
                $walk($sub, $path . $name . '.');
            }
            if (is_array($node['items'] ?? null)) { $walk($node['items'], $path . '[].'); }
        };
        $walk($schema, '');
        sort($names);
        return implode(',', $names);
    }

    /**
     * Spend and time in a prompt (a pass summary's credits, cost and seconds, as JSON fields): a
     * replay cannot give them back (its saved pages cost nothing, it runs in no time), and they
     * are no data the answer is about.
     */
    private const VOLATILE = '/"(credits|usd|llm_usd|cost|seconds|active_seconds|est_seconds|elapsed|duration_ms)"(\s*):(\s*)-?\d+(\.\d+)?/';

    /**
     * The key without the spend and time a prompt carries (VOLATILE): the same instructions about
     * the same content, asked by a replay whose meters read otherwise. A replay matches on it right
     * after the exact key, and counts it apart (LlmReplay: `answered_volatile`); it is still the
     * prompt as recorded, so it is no content-keyed answer.
     */
    public function volatileKey(): string
    {
        $messages = array_map(static fn(array $m): array => ['role' => $m['role'], 'content' => (string) preg_replace(self::VOLATILE, '"$1"$2:${3}0', $m['content'])],
            $this->normalisedMessages());
        return hash('sha256', (string) json_encode([
            'v' => 1,
            'purpose' => $this->purpose,
            'model' => $this->model,
            'kind' => $this->kind,
            'messages' => $messages,
            'schema' => self::canonical($this->schema),
            'params' => self::canonical($this->params()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return list<array{role:string,content:string}> */
    public function normalisedMessages(): array
    {
        return array_map(static fn($m): array => [
            'role' => (string) ($m['role'] ?? ''),
            'content' => self::normaliseText(is_string($m['content'] ?? null) ? $m['content'] : (string) json_encode($m['content'] ?? '')),
        ], array_values($this->messages));
    }

    /** The parameters that are kept: the model option and anything secret-looking left out. @return array<string,mixed> */
    public function params(): array
    {
        return self::withoutSecrets(array_diff_key($this->params, ['model' => true]));
    }

    /** The messages' text, for the diagnostic nearest match. */
    public function text(): string
    {
        return implode("\n", array_column($this->normalisedMessages(), 'content'));
    }

    private static function normaliseText(string $s): string
    {
        return trim((string) preg_replace('/[ \t]+$/m', '', str_replace(["\r\n", "\r"], "\n", $s)));
    }

    /** $a without the entries named like credentials, at every level. */
    public static function withoutSecrets(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_PARAM, $k) === 1) { continue; }
            $out[$k] = is_array($v) ? self::withoutSecrets($v) : $v;
        }
        return $out;
    }

    /** Keys sorted at every level of a map (lists keep their order). */
    public static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) { return $v; }
        if (!array_is_list($v)) { ksort($v); }
        return array_map(self::canonical(...), $v);
    }
}
