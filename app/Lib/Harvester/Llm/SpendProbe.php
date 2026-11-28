<?php
namespace App\Lib\Harvester\Llm;

/**
 * The AI dollars spent while a probe is open, whatever meter (or none) the calls were made with:
 * every TaphraLlm call adds its usage, priced at its model's rates, to each open probe. A part of
 * the app that records what its own calls cost (a pass's self-check, the reading of a request)
 * opens one around them, instead of estimating the cost from the text it sent. Probes nest; one
 * left open by mistake is closed by the next stop() of an outer one.
 */
final class SpendProbe
{
    /** @var list<self> */
    private static array $open = [];

    private float $usd = 0.0;
    private int $calls = 0;

    /** @param \Closure(): void|null $onCall told as each call is attempted and after each call this probe counts (a pass end's sign of life) */
    private function __construct(private readonly ?\Closure $onCall = null) {}

    /** @param \Closure(): void|null $onCall told after each call the probe counts */
    public static function start(?\Closure $onCall = null): self
    {
        $p = new self($onCall);
        self::$open[] = $p;
        return $p;
    }

    /** An AI call is about to be made (TaphraLlm), whatever it comes to: every open probe's listener is told (a sign of life). */
    public static function attempt(): void
    {
        foreach (self::$open as $p) {
            if ($p->onCall === null) { continue; }
            try { ($p->onCall)(); } catch (\Throwable $e) { error_log('SJ spend probe: a listener failed: ' . $e::class . ': ' . $e->getMessage()); }
        }
    }

    /** One call's usage, added to every open probe (TaphraLlm): true when a probe counted it. */
    public static function add(string $model, Usage $usage): bool
    {
        if (self::$open === []) { return false; }
        $usd = ModelPrices::usd($model, $usage);
        foreach (self::$open as $p) { $p->usd += $usd; $p->calls++; }
        foreach (self::$open as $p) {
            if ($p->onCall === null) { continue; }
            try { ($p->onCall)(); } catch (\Throwable $e) { error_log('SJ spend probe: a listener failed: ' . $e::class . ': ' . $e->getMessage()); }
        }
        return true;
    }

    /** True while a probe is open: a call made now is counted. */
    public static function anyOpen(): bool { return self::$open !== []; }

    /** What was spent so far, the probe still open. */
    public function usd(): float { return $this->usd; }

    public function calls(): int { return $this->calls; }

    /** Closes the probe (and any opened after it): what it spent. */
    public function stop(): float
    {
        $i = array_search($this, self::$open, true);
        if ($i !== false) { self::$open = array_slice(self::$open, 0, (int) $i); }
        return $this->usd;
    }
}
