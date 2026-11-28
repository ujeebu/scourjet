<?php
namespace App\Lib\Harvester;

/**
 * Aggregates data-provider spend across vendors. Drop-in superset of the old CreditMeter
 * (total/byStep/markIteration/iterationDelta/remaining keep working) plus USD and per-instance.
 *
 * It also holds the pass's credit cap (capAt: the pass's scheduler sets it), checked as a spend guard checks an allowance:
 * a request holds its worst cost inside what the cap leaves (spent and held) before it is sent (hold), and gives the hold
 * back once it is billed or failed (release); one whose worst does not fit is not sent, and the pass ends on the cap
 * (capRefused). A crawl job holds its own cap the same way while it runs (holdLess as its pages are billed).
 *
 * Hosted, a search's credit limit counts its AI too (Service\Spend\LimitCredits): the pass's cap then holds both (countAi).
 * The pass's AI in credits at the account's rate (what it spent, what its calls out hold, the room it keeps for its end) is
 * spent from the cap like page credits: a page request's worst must fit what pages and AI leave, and so must an AI call's
 * (aiFits, asked by the AI meter before the call is made: LlmMeter::hold). total() stays the page credits.
 */
final class CostMeter
{
    /** @var array<string,int> endpoint => credits */
    private array $byStep = [];
    /** @var array<string,array{credits:int,usd:float}> instance => totals */
    private array $byInstance = [];
    private int $total = 0;
    private float $totalUsd = 0.0;
    private int $iterationStart = 0;

    public function record(string $instance, string $endpoint, int $credits, float $usd): void
    {
        // The native count of each provider's requests (a pass's requests to each connection, whatever its unit of billing).
        $this->requests[$instance] = ($this->requests[$instance] ?? 0) + 1;
        $this->byStep[$endpoint] = ($this->byStep[$endpoint] ?? 0) + $credits;
        $cur = $this->byInstance[$instance] ?? ['credits' => 0, 'usd' => 0.0];
        $this->byInstance[$instance] = ['credits' => $cur['credits'] + $credits, 'usd' => $cur['usd'] + $usd];
        $this->total += $credits;
        $this->totalUsd += $usd;
    }

    /** @var array<string, int> instance => requests recorded */
    private array $requests = [];

    /** @return array<string, int> each provider instance's requests in this meter (its native usage, beside credits and dollars) */
    public function requests(): array { return $this->requests; }

    public function total(): int { return $this->total; }
    public function totalUsd(): float { return round($this->totalUsd, 4); }
    /** @return array<string,int> */
    public function byStep(): array { return $this->byStep; }
    /** @return array<string,array{credits:int,usd:float}> */
    public function byInstance(): array { return $this->byInstance; }
    public function remaining(int $cap): int { return max(0, $cap - $this->total); }
    public function wouldExceed(int $cap, int $cost): bool { return ($this->total + $cost) > $cap; }
    public function iterationDelta(): int { return $this->total - $this->iterationStart; }
    public function markIteration(): void { $this->iterationStart = $this->total; }

    /** The pass's credit cap (0: none). */
    private int $cap = 0;
    /** @var array<int, int> hold id => credits held for a request (or a crawl job) not billed yet */
    private array $held = [];
    private int $nextHold = 1;
    /** A request did not fit what the cap leaves since the cap was set. */
    private bool $refused = false;

    /** The pass's credit cap from now on (0 or less: none); nothing is refused yet. */
    public function capAt(int $cap): void
    {
        $this->cap = max(0, $cap);
        $this->refused = false;
    }

    /** What the cap leaves for new requests: the cap less what is spent and held, the AI's too when it holds it (never below 0); null with no cap. */
    public function left(): ?int
    {
        return $this->cap > 0 ? max(0, $this->cap - $this->total - $this->held() - $this->aiCredits()) : null;
    }

    /** @var ?\Closure(float): int the pass's AI in credits with $usd more (spent, held, kept for its end), when the cap holds it too */
    private ?\Closure $ai = null;

    /**
     * The cap holds the pass's AI too, from now on: $credits gives its AI in credits (what it spent, what its calls out hold and
     * the room it keeps for its end), with a call's worst dollars more when asked (aiFits); null: pages alone, as before.
     * @param ?\Closure(float): int $credits
     */
    public function countAi(?\Closure $credits): void
    {
        $this->ai = $credits;
    }

    /** The pass's AI in credits the cap holds (0 when it holds pages alone). */
    public function aiCredits(): int
    {
        return $this->ai !== null ? max(0, ($this->ai)(0.0)) : 0;
    }

    /** What the cap counts as spent: the page credits, and the pass's AI in credits when it holds it (countAi). */
    public function capSpent(): int
    {
        return $this->total + $this->aiCredits();
    }

    /**
     * Whether an AI call of $worstUsd at its worst fits what the cap leaves (pages spent and held, and the pass's AI with it);
     * always with no cap or when the cap holds pages alone. One that does not fit is not made; when $endsPass (a call the pass
     * needs to read with: LlmMeter::endsBelow) the cap is reached and the pass ends on it, as for a page request (capRefused).
     */
    public function aiFits(float $worstUsd, bool $endsPass): bool
    {
        if ($this->cap <= 0 || $this->ai === null) { return true; }
        if ($this->total + $this->held() + max(0, ($this->ai)(max(0.0, $worstUsd))) <= $this->cap) { return true; }
        if ($endsPass) { $this->refused = true; }
        return false;
    }

    /** Credits held for requests and crawl jobs not billed yet. */
    public function held(): int { return array_sum($this->held); }

    /**
     * Holds $worst credits (a request's worst cost) inside what the cap leaves: its hold id, 0 with no cap (nothing held), or
     * null when it does not fit; the cap is then reached (capRefused) and the request must not be sent.
     */
    public function hold(int $worst): ?int
    {
        if ($this->cap <= 0) { return 0; }
        $worst = max(0, $worst);
        if ($this->total + $this->held() + $this->aiCredits() + $worst > $this->cap) {
            $this->refused = true;
            return null;
        }
        $id = $this->nextHold++;
        $this->held[$id] = $worst;
        return $id;
    }

    /** A hold made smaller by $credits (a crawl job's pages billed on the meter as it runs); never below 0. */
    public function holdLess(?int $id, int $credits): void
    {
        if ($id !== null && isset($this->held[$id])) { $this->held[$id] = max(0, $this->held[$id] - max(0, $credits)); }
    }

    /** The hold given back: its request was billed (record) or failed. Null or 0: nothing was held. */
    public function release(?int $id): void
    {
        if ($id !== null) { unset($this->held[$id]); }
    }

    /** A request's worst did not fit what the cap left since the cap was set: the pass ends on its cap. */
    public function capRefused(): bool { return $this->refused; }
}
