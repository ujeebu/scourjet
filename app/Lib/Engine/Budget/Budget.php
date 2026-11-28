<?php

declare(strict_types=1);

namespace App\Lib\Engine\Budget;

use App\Lib\Clock;
use App\Lib\Engine\Price\PriceBook;

/**
 * One budget for credits, AI dollars and time (rule R5). A share of each money cap is held back
 * for the checks: discovery can never spend it, verification may. Nothing is skipped silently:
 * a check that does not run is written to the skip ledger, and an overrun is written down too.
 */
final class Budget
{
    private const EPS = 1e-9;

    private Cost $spent;
    /** @var array<int, Reservation> */
    private array $open = [];
    private int $nextId = 1;
    private float $startedAt;
    /** @var list<array{purpose: string, reserved: int, actual: int, reserved_usd: float, actual_usd: float, invades_reserve: bool}> */
    private array $overruns = [];
    /** @var list<array{check: string, count: int, reason: string}> */
    private array $skips = [];
    /** @var array<int, array{0: Reservation, 1: Cost}> settled reservations and what they were settled with */
    private array $settled = [];

    public function __construct(
        public readonly PriceBook $prices,
        private readonly int $creditCap,
        private readonly float $aiUsdCap,
        private readonly float $deadlineSeconds,
        private readonly float $reserveShare = 0.15,
    ) {
        $this->spent = new Cost();
        $this->startedAt = Clock::micro();
    }

    /** Hold $c, or null when it does not fit. Discovery must also leave the verification reserve free. */
    public function reserve(Cost $c, string $purpose, bool $verification = false): ?Reservation
    {
        $held = $this->committed();
        $keep = $verification ? 0 : 1;
        $fits = $held->credits + $c->credits <= $this->creditCap - $keep * $this->reserveCredits() + self::EPS
            && $held->aiUsd + $c->aiUsd <= $this->aiUsdCap - $keep * $this->reserveUsd() + self::EPS
            && $this->elapsed() + $this->openSeconds() + $c->seconds <= $this->deadlineSeconds + self::EPS;
        if (!$fits) {
            return null;
        }
        $r = new Reservation($this->nextId++, $c, $purpose, $verification);
        $this->open[$r->id] = $r;
        return $r;
    }

    /**
     * Replace a reservation with what was actually spent; spending past it is recorded as an overrun. Settling the same
     * reservation again with the same actual changes nothing; with another actual, or settling a reservation this
     * budget did not issue, throws: a spend is never dropped silently.
     *
     * @throws \LogicException
     */
    public function settle(Reservation $r, Cost $actual): void
    {
        if (isset($this->settled[$r->id]) && $this->settled[$r->id][0] === $r) {
            $was = $this->settled[$r->id][1];
            if ($was->credits === $actual->credits && abs($was->aiUsd - $actual->aiUsd) <= self::EPS && abs($was->seconds - $actual->seconds) <= self::EPS) {
                return;
            }
            throw new \LogicException("reservation {$r->id} ({$r->purpose}) is already settled, with another actual");
        }
        if (($this->open[$r->id] ?? null) !== $r) {
            throw new \LogicException("this budget did not issue reservation {$r->id} ({$r->purpose})");
        }
        unset($this->open[$r->id]);
        $this->settled[$r->id] = [$r, $actual];
        $this->spent = $this->spent->plus($actual);
        if ($actual->credits > $r->cost->credits || $actual->aiUsd > $r->cost->aiUsd + self::EPS) {
            $this->overruns[] = [
                'purpose' => $r->purpose,
                'reserved' => $r->cost->credits,
                'actual' => $actual->credits,
                'reserved_usd' => $r->cost->aiUsd,
                'actual_usd' => $actual->aiUsd,
                'invades_reserve' => !$r->verification && $this->pastDiscoveryLimit(),
            ];
        }
    }

    public function spent(): Cost
    {
        return $this->spent;
    }

    /** What is left after spending and open reservations; discovery's view also excludes the reserve. */
    public function remaining(bool $verification = false): Cost
    {
        $held = $this->committed();
        $keep = $verification ? 0 : 1;
        return new Cost(
            max(0, $this->creditCap - $held->credits - $keep * $this->reserveCredits()),
            max(0.0, $this->aiUsdCap - $held->aiUsd - $keep * $this->reserveUsd()),
            max(0.0, $this->deadlineSeconds - $this->elapsed() - $this->openSeconds()),
        );
    }

    /** Record a check that did not run, and why. */
    public function skip(string $check, int $count, string $reason): void
    {
        $this->skips[] = ['check' => $check, 'count' => $count, 'reason' => $reason];
    }

    /** @return array{spent: Cost, remaining: Cost, reserve_left: Cost, reserve_invaded: bool, overruns: list<array>, skips: list<array>} */
    public function report(): array
    {
        $all = $this->remaining(true);
        return [
            'spent' => $this->spent,
            'remaining' => $this->remaining(),
            'reserve_left' => new Cost(
                min($this->reserveCredits(), $all->credits),
                min($this->reserveUsd(), $all->aiUsd),
            ),
            'overruns' => $this->overruns,
            'reserve_invaded' => in_array(true, array_column($this->overruns, 'invades_reserve'), true),
            'skips' => $this->skips,
        ];
    }

    /** True when spent plus held is past what discovery may use (the cap less the reserve), on credits or dollars. */
    private function pastDiscoveryLimit(): bool
    {
        $held = $this->committed();
        return $held->credits > $this->creditCap - $this->reserveCredits() + self::EPS
            || $held->aiUsd > $this->aiUsdCap - $this->reserveUsd() + self::EPS;
    }

    /** Spent plus held, in credits and dollars (seconds are read from the clock instead). */
    private function committed(): Cost
    {
        $total = $this->spent;
        foreach ($this->open as $r) {
            $total = $total->plus(new Cost($r->cost->credits, $r->cost->aiUsd));
        }
        return $total;
    }

    private function openSeconds(): float
    {
        $s = 0.0;
        foreach ($this->open as $r) {
            $s += $r->cost->seconds;
        }
        return $s;
    }

    private function elapsed(): float
    {
        return Clock::micro() - $this->startedAt;
    }

    /** The credit reserve in whole credits, rounded up (750 x 0.15 = 112.5 holds 113), after float noise is rounded off. */
    private function reserveCredits(): int
    {
        return (int) ceil(round($this->reserveShare * $this->creditCap, 6));
    }

    private function reserveUsd(): float
    {
        return $this->reserveShare * $this->aiUsdCap;
    }
}
