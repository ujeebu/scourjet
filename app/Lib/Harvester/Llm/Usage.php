<?php
namespace App\Lib\Harvester\Llm;

/**
 * What one AI call used, as the API counts it (its `usage` fields): input tokens read at the base
 * rate, output tokens, input written to the prompt cache (for 5 minutes or for an hour, priced
 * apart) and input read from it. `approx` marks a count estimated from text length (about 4
 * characters a token) because the provider reported none: an old recording's structured call, or
 * a local model that counts nothing. `local` marks a call a local provider answered (Ollama, on the
 * person's own hardware: ModelPrices::isLocalProvider): counted, it costs nothing. `rates` are the
 * dollars per million input and output tokens of the connection that answered, when its rates are
 * the person's (an OpenAI-compatible endpoint's, Settings\Connection::rates); `unpriced` marks a call
 * of a connection whose rates are not known: its tokens are counted, its dollars stay unknown (never
 * guessed, never added to dollars: LlmMeter::unpricedTokens). ModelPrices turns the rest into dollars.
 */
final class Usage
{
    public function __construct(
        public readonly int $input = 0,
        public readonly int $output = 0,
        public readonly int $cacheWrite5m = 0,
        public readonly int $cacheWrite1h = 0,
        public readonly int $cacheRead = 0,
        public readonly bool $approx = false,
        public readonly bool $local = false,
        /** @var array{0: float, 1: float}|null */
        public readonly ?array $rates = null,
        public readonly bool $unpriced = false,
    ) {}

    /**
     * This usage as the connection that answered prices it: at $rates (US dollars per million input and output tokens), or,
     * for a connection priced only by the person's rates ($own) that has none, unpriced. Any other: as it is (the table's).
     * @param array{0: float, 1: float}|null $rates
     */
    public function pricedBy(?array $rates, bool $own): self
    {
        if ($rates === null && !$own) { return $this; }
        return new self($this->input, $this->output, $this->cacheWrite5m, $this->cacheWrite1h, $this->cacheRead, $this->approx, $this->local,
            $rates, $rates === null);
    }

    /** All the tokens of the call, input of every kind and output. */
    public function tokens(): int
    {
        return $this->totalInput() + $this->output;
    }

    /** This usage, of a call a local provider answered: it costs nothing. */
    public function onLocalModel(): self
    {
        return new self($this->input, $this->output, $this->cacheWrite5m, $this->cacheWrite1h, $this->cacheRead, $this->approx, true, $this->rates, $this->unpriced);
    }

    /** A count estimated from text length (the provider reported none). */
    public static function estimated(int $input, int $output): self
    {
        return new self(max(0, $input), max(0, $output), approx: true);
    }

    /**
     * The usage an answer reports, or null when it reports none. Read: Anthropic's fields
     * (input_tokens, output_tokens, cache_creation_input_tokens with its cache_creation split by
     * duration, cache_read_input_tokens), OpenAI's (prompt_tokens with its cached part and the part
     * written to the cache, completion_tokens) and the providers' normalised input_tokens and
     * output_tokens.
     *
     * @param array<string,mixed> $u
     */
    public static function fromApi(array $u): ?self
    {
        $int = static fn(mixed $v): int => is_numeric($v) ? max(0, (int) $v) : 0;
        if (isset($u['prompt_tokens']) || isset($u['completion_tokens'])) {
            $prompt = $int($u['prompt_tokens'] ?? 0);
            $cached = min($int($u['prompt_tokens_details']['cached_tokens'] ?? 0), $prompt);
            // A write is billed at its own rate; Chat Completions does not split it by duration, so it is the default 30-minute one.
            $write = min($int($u['prompt_tokens_details']['cache_write_tokens'] ?? 0), $prompt - $cached);
            $usage = new self($prompt - $cached - $write, $int($u['completion_tokens'] ?? 0), $write, cacheRead: $cached);
        } else {
            $write = $int($u['cache_creation_input_tokens'] ?? 0);
            $split = is_array($u['cache_creation'] ?? null) ? $u['cache_creation'] : null;
            $w1h = $split !== null ? $int($split['ephemeral_1h_input_tokens'] ?? 0) : 0;
            // Without the split by duration, every write is a 5-minute one (the API's default).
            $w5m = $split !== null ? max($int($split['ephemeral_5m_input_tokens'] ?? 0), $write - $w1h) : $write;
            $usage = new self($int($u['input_tokens'] ?? 0), $int($u['output_tokens'] ?? 0), $w5m, $w1h, $int($u['cache_read_input_tokens'] ?? 0));
        }
        return $usage->isZero() ? null : $usage;
    }

    /** All the input the call read: at the base rate, written to the cache and read from it. */
    public function totalInput(): int
    {
        return $this->input + $this->cacheWrite5m + $this->cacheWrite1h + $this->cacheRead;
    }

    public function isZero(): bool
    {
        return $this->totalInput() === 0 && $this->output === 0;
    }

    public function plus(self $o): self
    {
        return new self($this->input + $o->input, $this->output + $o->output, $this->cacheWrite5m + $o->cacheWrite5m,
            $this->cacheWrite1h + $o->cacheWrite1h, $this->cacheRead + $o->cacheRead, $this->approx || $o->approx, $this->local && $o->local,
            $this->rates === $o->rates ? $this->rates : null, $this->unpriced || $o->unpriced);
    }

    /**
     * As a recording keeps it: in, out and approx as before, the cache fields only when the call
     * used the cache, and local only for a local provider's call (any other call is stored exactly as it was).
     *
     * @return array{in:int, out:int, approx:bool, cache_write_5m?:int, cache_write_1h?:int, cache_read?:int, local?:true}
     */
    public function toArray(): array
    {
        return ['in' => $this->input, 'out' => $this->output, 'approx' => $this->approx]
            + array_filter(['cache_write_5m' => $this->cacheWrite5m, 'cache_write_1h' => $this->cacheWrite1h, 'cache_read' => $this->cacheRead])
            + ($this->local ? ['local' => true] : [])
            + ($this->rates !== null ? ['rates' => $this->rates] : [])
            + ($this->unpriced ? ['unpriced' => true] : []);
    }

    /** @param array<string,mixed> $a a recording's usage (toArray); a recording without one is an estimate of nothing */
    public static function fromArray(array $a): self
    {
        return new self((int) ($a['in'] ?? 0), (int) ($a['out'] ?? 0), (int) ($a['cache_write_5m'] ?? 0), (int) ($a['cache_write_1h'] ?? 0),
            (int) ($a['cache_read'] ?? 0), (bool) ($a['approx'] ?? true), ($a['local'] ?? false) === true,
            is_array($a['rates'] ?? null) && count($a['rates']) === 2 ? [(float) $a['rates'][0], (float) $a['rates'][1]] : null, ($a['unpriced'] ?? false) === true);
    }
}
