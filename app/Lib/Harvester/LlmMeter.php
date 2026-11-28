<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Llm\{ModelPrices, Usage};

/**
 * Tracks AI usage (calls, tokens and dollars) by role. Each call is recorded with the usage the
 * API reported for it (Llm\Usage: input, output, cache writes and reads), priced at its own
 * model's rates (Llm\ModelPrices) when it is recorded. A count is approximate (~chars/4) only
 * when the provider reported none: a local model, or an old recording replayed.
 */
final class LlmMeter
{
    /** @var array<string,array{calls:int,in:int,out:int,cache_write:int,cache_read:int,usd:float,model:string,approx:bool}> */
    private array $byRole = [];

    /** One call's usage given as input and output tokens (no cache use). */
    public function record(string $role, string $model, int $inTokens, int $outTokens, bool $approx = true): void
    {
        $this->recordUsage($role, $model, new Usage(max(0, $inTokens), max(0, $outTokens), approx: $approx));
    }

    /** One call's usage as the API reported it, priced at $model's rates. */
    public function recordUsage(string $role, string $model, Usage $usage): void
    {
        if (!isset($this->byRole[$role])) {
            $this->byRole[$role] = ['calls' => 0, 'in' => 0, 'out' => 0, 'cache_write' => 0, 'cache_read' => 0, 'usd' => 0.0, 'model' => $model, 'approx' => $usage->approx];
        }
        $r = &$this->byRole[$role];
        $r['calls']++;
        $r['in'] += $usage->input;
        $r['out'] += $usage->output;
        $r['cache_write'] += $usage->cacheWrite5m + $usage->cacheWrite1h;
        $r['cache_read'] += $usage->cacheRead;
        $r['usd'] += ModelPrices::usd($model, $usage);
        // A call of a connection whose rates are not known: its tokens counted apart, never as dollars (Usage::$unpriced).
        if ($usage->unpriced) { $this->unpricedTokens += $usage->tokens(); }
        $r['model'] = $model;
        $r['approx'] = $r['approx'] && $usage->approx;
        unset($r);
        if ($this->onRecorded !== null) { ($this->onRecorded)($this->usdSpent()); }
    }

    /** @var \Closure(float): void|null told the dollars spent in all after each call is recorded */
    private ?\Closure $onRecorded = null;

    /** $fn is told the dollars spent in all after each call (a pass's AI tally); null: nothing. @param \Closure(float): void|null $fn */
    public function onRecorded(?\Closure $fn): void { $this->onRecorded = $fn; }

    public function calls(): int
    {
        return array_sum(array_column($this->byRole, 'calls'));
    }

    /** Input tokens of every kind: at the base rate, written to the cache and read from it. */
    public function inputTokens(): int
    {
        return array_sum(array_column($this->byRole, 'in')) + array_sum(array_column($this->byRole, 'cache_write')) + array_sum(array_column($this->byRole, 'cache_read'));
    }

    public function outputTokens(): int
    {
        return array_sum(array_column($this->byRole, 'out'));
    }

    private float $capUsd = 0.0;

    /** Cap LLM spend for the run (USD). <= 0 disables. Separate from data-provider credits. */
    public function setCapUsd(float $usd): void
    {
        $this->capUsd = max(0.0, $usd);
    }

    /** The run's AI cap in USD (0: none). */
    public function capUsd(): float
    {
        return $this->capUsd;
    }

    /** USD spent so far: each call's usage at its own model's rates. */
    public function usdSpent(): float
    {
        return (float) array_sum(array_column($this->byRole, 'usd'));
    }

    /** The part of the cap the pass keeps for its own end (Service\RunCoordinator::passEndAi gives it back): 0 for none. */
    private float $reserveUsd = 0.0;

    /**
     * Keep $usd of the cap for the pass's end (the parked change pass_end_room): its own calls stop at the cap less it, so the
     * end-of-pass checks (the row-kind net) still have room within the cap. Never more than the cap.
     */
    public function reserveUsd(float $usd): void
    {
        $this->reserveUsd = max(0.0, min($usd, $this->capUsd));
    }

    /** The pass reached its end: the room it kept is its end's (a call refused before it may fit now). */
    public function releaseReserve(): void
    {
        $this->reserveUsd = 0.0;
        $this->refused = false;
    }

    /** The room kept for the pass's end, in USD. */
    public function reserved(): float
    {
        return $this->reserveUsd;
    }

    /**
     * True once the per-run LLM cap (less the room kept for the pass's end) is reached — TaphraLlm then stops calling the
     * model: what it spent reached it, or a call the pass reads with did not fit what it leaves at its worst (hold, endsBelow).
     */
    public function overBudget(): bool
    {
        if ($this->tokenCap > 0 && $this->unpricedTokens >= $this->tokenCap) { return true; }
        return $this->capUsd > 0 && ($this->usdSpent() >= $this->capUsd - $this->reserveUsd || $this->refused);
    }

    /** The tokens of calls at unknown rates (Usage::$unpriced): counted, never priced. */
    private int $unpricedTokens = 0;

    /** The most tokens at unknown rates a pass may use (0: no cap), where no dollar cap can hold them (harvester.yml ai.unpriced_tokens_per_pass). */
    private int $tokenCap = 0;

    public function unpricedTokens(): int
    {
        return $this->unpricedTokens;
    }

    public function setTokenCap(int $tokens): void
    {
        $this->tokenCap = max(0, $tokens);
    }

    public function tokenCap(): int
    {
        return $this->tokenCap;
    }

    /** A call no dearer than endsBelow() did not fit what the cap leaves (until the pass's end gets its room: releaseReserve). */
    private bool $refused = false;

    /** @var array<int, float> hold id => the worst dollars of a call not answered yet */
    private array $held = [];
    private int $nextHold = 1;

    /** @var ?\Closure(float, bool): bool whether the pass's credit cap leaves room for a call's worst dollars (CostMeter::aiFits) */
    private ?\Closure $creditRoom = null;

    /**
     * The pass's credit cap holds its AI too (hosted: CostMeter::countAi): every call's worst must also fit what that cap leaves
     * (asked through $fits, CostMeter::aiFits) before it is made. Null: no such cap.
     * @param ?\Closure(float, bool): bool $fits
     */
    public function shareCreditCap(?\Closure $fits): void
    {
        $this->creditRoom = $fits;
    }

    /** The dearest call whose refusal ends the pass's AI (endsBelow); dearer ones are only not made. */
    private float $endsBelowUsd = INF;

    /**
     * A call no dearer than $usd at its worst (a page reading call: WorstCost::readingCall) that does not fit what a cap leaves
     * means the pass can no longer read with its AI: its cap is reached and the pass ends on it. A dearer call that does not
     * fit (a deciding model's reconsideration) is only not made, and the pass goes on reading.
     */
    public function endsBelow(float $usd): void
    {
        $this->endsBelowUsd = max(0.0, $usd);
    }

    /**
     * Holds a call's worst dollars ($worstUsd: WorstCost::call) inside what the caps leave before it is made, as a pass's page
     * requests hold theirs inside its credit cap: the AI cap less what is spent, held and kept for the pass's end, and hosted
     * the credit cap's room (shareCreditCap). Its hold id (0 with no cap to hold it in), or null when it does not fit; the call
     * must then not be made, and one the pass reads with (endsBelow) ends the pass's AI (overBudget). Given back with
     * release() once the call is answered or failed (its usage recorded: recordUsage).
     */
    public function hold(float $worstUsd): ?int
    {
        $capped = $this->capUsd > 0 && $this->capHolds;
        if (!$capped && $this->creditRoom === null) { return 0; }
        $worst = max(0.0, $worstUsd);
        $ends = $worst <= $this->endsBelowUsd;
        if ($capped && $this->usdSpent() + $this->heldUsd() + $worst > $this->capUsd - $this->reserveUsd + 1e-12) {
            if ($ends) { $this->refused = true; }
            return null;
        }
        if ($this->creditRoom !== null && !($this->creditRoom)($worst, $ends)) { return null; }
        $id = $this->nextHold++;
        $this->held[$id] = $worst;
        return $id;
    }

    /** The hold given back: its call was answered (recordUsage) or failed. Null or 0: nothing was held. */
    public function release(?int $id): void
    {
        if ($id !== null) { unset($this->held[$id]); }
    }

    /** Whether a call's worst is held inside the AI cap (off: the cap is only a backstop, checked on what was spent). */
    private bool $capHolds = true;

    /**
     * A search with an allowance: its spend guard holds every call's worst inside the allowance (TaphraLlm::reserve), and the
     * AI cap is only its backstop (EngineRunExecutor::allowanceCaps): calls are not held inside it ($on false).
     */
    public function holdsInsideCap(bool $on): void
    {
        $this->capHolds = $on;
    }

    /** The worst dollars held for calls not answered yet. */
    public function heldUsd(): float
    {
        return (float) array_sum($this->held);
    }

    /** USD of one call's input and output tokens (no cache use) at its model's rates. */
    public static function usd(string $model, int $inTokens, int $outTokens): float
    {
        return ModelPrices::usd($model, new Usage(max(0, $inTokens), max(0, $outTokens)));
    }

    /** @return array<string,array{calls:int,in:int,out:int,cache_write:int,cache_read:int,usd:float,model:string,approx:bool}> */
    public function byRole(): array
    {
        return $this->byRole;
    }

    /** Rough token estimate from text length (~4 chars/token): only where the provider reports no usage. */
    public static function estimate(string $text): int
    {
        return (int) ceil(mb_strlen($text) / 4);
    }
}
