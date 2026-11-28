<?php
namespace App\Lib\Harvester\Llm;

/**
 * What one LLM call gave: the model's raw text, the parsed result (a structured extract), the
 * usage the API reported for it (Usage: estimated only when the provider gave none), or the
 * failure it ended in. A failed answer the model did give (cut at the output limit, unreadable)
 * keeps its usage: it was billed. A live failure keeps its exception (thrown again as it was); a
 * replayed one is an LlmReplayedError with the recorded message and class. $model: the model that
 * answered, as the API named it (null when it did not say: an older recording, a local stand-in);
 * the call is priced at its rates.
 */
final class LlmAnswer
{
    public readonly Usage $usage;

    /** @param array<string,mixed>|null $parsed @param array{class:string,message:string}|null $error */
    public function __construct(
        public readonly string $content,
        public readonly ?array $parsed,
        public readonly int $inTokens,
        public readonly int $outTokens,
        public readonly bool $approx,
        public readonly ?array $error = null,
        public readonly ?\Throwable $thrown = null,
        ?Usage $usage = null,
        public readonly ?string $model = null,
    ) {
        $this->usage = $usage ?? new Usage(max(0, $inTokens), max(0, $outTokens), approx: $approx);
    }

    /** An answer with the usage the API reported (or an estimate, $usage->approx). @param array<string,mixed>|null $parsed */
    public static function of(string $content, ?array $parsed, Usage $usage, ?string $model = null): self
    {
        return new self($content, $parsed, $usage->totalInput(), $usage->output, $usage->approx, null, null, $usage, self::named($model));
    }

    /** A failed call; $usage is what the model's answer used when it gave one (billed though it failed), $model the model that gave it. */
    public static function failed(\Throwable $e, string $content = '', ?Usage $usage = null, ?string $model = null): self
    {
        $usage ??= new Usage(approx: true);
        return new self($content, null, $usage->totalInput(), $usage->output, $usage->approx, ['class' => $e::class, 'message' => $e->getMessage()], $e, $usage, self::named($model));
    }

    /** The model the call is priced at: the one that answered, else $named (the call's). */
    public function pricedAt(string $named): string
    {
        return $this->model ?? $named;
    }

    private static function named(?string $model): ?string
    {
        return is_string($model) && trim($model) !== '' ? trim($model) : null;
    }

    /** Throws the failure the call ended in, if any. */
    public function rethrow(): void
    {
        if ($this->thrown !== null) { throw $this->thrown; }
        if ($this->error !== null) { throw new LlmReplayedError((string) $this->error['message'], (string) $this->error['class']); }
    }

    /** @return array<string,mixed> */
    public function toArray(string $model): array
    {
        return [
            'content' => $this->content,
            'parsed' => $this->parsed,
            'usage' => $this->usage->toArray(),
            'usd' => round(ModelPrices::usd($this->pricedAt($model), $this->usage), 8),
            'error' => $this->error,
        ] + ($this->model !== null ? ['model' => $this->model] : []);
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $usage = Usage::fromArray((array) ($a['usage'] ?? []));
        $error = is_array($a['error'] ?? null) ? ['class' => (string) ($a['error']['class'] ?? ''), 'message' => (string) ($a['error']['message'] ?? '')] : null;
        return new self((string) ($a['content'] ?? ''), is_array($a['parsed'] ?? null) ? $a['parsed'] : null,
            $usage->totalInput(), $usage->output, $usage->approx, $error, null, $usage, self::named(is_string($a['model'] ?? null) ? $a['model'] : null));
    }
}
