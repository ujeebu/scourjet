<?php
namespace App\Test\Eval\Replay;

use Taphra\Ai\ProviderInterface;

/**
 * Every LLM the engine calls during a replay, at the AI layer (TaphraLlm resolves its provider at
 * each call): no model is reached. Calls are told apart by the answer they ask for:
 * - a page's entries (`rows` with `_detail_url`) or its single record: ReplayOracle, from what the
 *   run saved;
 * - the row gate's verdicts: every row on target and plausible, escalated when it misses a field
 *   (the run's gate let through every entry it saved, and the oracle answers only those);
 * - the evaluator: no new query, no diminishing returns (the run's queries all came from its plan);
 * - anything else (field mapping, a single-record page, ...): an empty answer of the right shape.
 */
final class OracleAiProvider implements ProviderInterface
{
    private array $schema = [];

    /** @param \ArrayObject<string, int> $calls by kind, shared by the copies withOutputSchema() makes */
    public function __construct(private readonly ReplayOracle $oracle, private readonly \ArrayObject $calls) {}

    public function withOutputSchema(array $schema): ProviderInterface
    {
        $copy = clone $this;
        $copy->schema = $schema;
        return $copy;
    }

    public function withTools(array $tools): ProviderInterface
    {
        return $this;
    }

    public function getName(): string
    {
        return 'replay-oracle';
    }

    public function complete(array $messages, array $options = []): array
    {
        $system = '';
        $user = '';
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'system') { $system .= (string) ($m['content'] ?? ''); } else { $user .= (string) ($m['content'] ?? ''); }
        }
        $props = (array) ($this->schema['properties'] ?? []);
        $text = str_starts_with($user, "PAGE TEXT:\n") ? substr($user, 11) : $user;
        [$kind, $answer] = match (true) {
            isset($props['rows']['items']['properties']['_detail_url']) => ['read_listing', ['rows' => $this->oracle->rows($text)]],
            str_starts_with($system, 'Extract the single record described by this web page') => ['read_record', (object) $this->oracle->record($text)],
            isset($props['verdicts']) => ['gate', ['verdicts' => self::verdicts($user)]],
            isset($props['on_target']) => ['gate', self::verdict([])],
            isset($props['next_queries'], $props['diminishing_returns']) => ['evaluator', ['next_queries' => [], 'diminishing_returns' => false, 'notes' => '']],
            $this->schema === [] => ['text', null],
            default => ['other', self::empty($this->schema)],
        };
        $this->calls[$kind] = ($this->calls[$kind] ?? 0) + 1;
        $content = $answer === null ? '' : (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ['content' => $content, 'usage' => ['input_tokens' => 0, 'output_tokens' => 0]];
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        throw new \LogicException('a replay streams no LLM answer');
    }

    public function embed($input, array $options = [])
    {
        throw new \LogicException('a replay embeds nothing');
    }

    /** @return list<array<string, mixed>> one verdict per row of the gate's batch */
    private static function verdicts(string $user): array
    {
        $rows = preg_match('/^ROWS: (.*)$/m', $user, $m) ? (array) json_decode($m[1], true) : [];
        return array_map(static fn(array $r): array => ['index' => (int) ($r['index'] ?? 0)] + self::verdict((array) ($r['missing'] ?? [])), $rows);
    }

    private static function verdict(array $missing): array
    {
        return ['completeness' => $missing === [] ? 1.0 : 0.6, 'on_target' => true, 'plausible' => true, 'confidence' => 0.9,
            'missing_fields' => array_values(array_map('strval', $missing)), 'escalate' => $missing !== []];
    }

    /** An empty answer of the schema's shape: every required property present. */
    private static function empty(array $schema): object
    {
        $out = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $p) {
            $out[$name] = match ($p['type'] ?? 'string') {
                'array' => [], 'object' => new \stdClass(), 'boolean' => false, 'number', 'integer' => 0, default => '',
            };
        }
        return (object) $out;
    }
}
