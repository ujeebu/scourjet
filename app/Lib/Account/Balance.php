<?php
namespace App\Lib\Account;

/**
 * GET /accounts/{id}/balance: the one credit balance, the plan, the trial, the account's price
 * per credit and the AI margin (both live on the Ujeebu side: ScourJet keeps no price table),
 * what is owed after a debit larger than the balance (owed_credits: it blocks the next pass),
 * and Ujeebu's own verdict on starting a pass (can_start_pass; null from a provider that gives
 * none), whether a paid plan may go into overage, the AI cap of one pass (ai_pass_cap_usd; null:
 * not said, the configured fallback applies) and the hard limit of one pass (ai_hard_limit_usd:
 * Ujeebu refuses a debit above it; null: twice the cap, as the contract defines it), and the
 * limits of the account's ScourJet key (limits; null: unknown, never "no limit"). trialCredits
 * null with trialActive false: no trial (trial: null), or the provider gives no size.
 */
final class Balance
{
    public function __construct(
        public readonly int $credits,
        public readonly string $plan,
        public readonly bool $trialActive = false,
        public readonly ?int $trialEndsAt = null,
        public readonly ?int $trialCredits = null,
        public readonly float $pricePerCreditUsd = 0.0,
        public readonly float $aiMargin = 0.0,
        public readonly int $owed = 0,
        public readonly ?bool $canStartPass = null,
        public readonly bool $overageAllowed = false,
        public readonly ?float $aiPassCapUsd = null,
        public readonly ?float $aiHardLimitUsd = null,
        public readonly ?KeyLimits $limits = null,
    ) {}

    /** The AI cap of one pass for this account. */
    public function passCapUsd(): float
    {
        return $this->aiPassCapUsd !== null && $this->aiPassCapUsd > 0 ? $this->aiPassCapUsd : \App\Lib\Edition\Extensions::billing()->aiPassCapFallbackUsd();
    }

    /** The most AI one pass may ever be charged: Ujeebu's ai_hard_limit_usd, else twice the pass cap (the contract's definition). */
    public function hardLimitUsd(): float
    {
        return $this->aiHardLimitUsd !== null && $this->aiHardLimitUsd > 0 ? $this->aiHardLimitUsd : 2 * $this->passCapUsd();
    }

    /**
     * Why no pass may start, or null when one may: out_of_credits (nothing left, or credits owed:
     * a top-up fixes it), key_cap (the ScourJet key reached its monthly cap), account_blocked
     * (Ujeebu blocked the account). Unknown limits (null) refuse nothing.
     */
    public function refusal(): ?string
    {
        if ($this->blocked()) { return 'out_of_credits'; }
        if ($this->limits?->keyCapped()) { return 'key_cap'; }
        if ($this->limits?->accountBlocked()) { return 'account_blocked'; }
        return null;
    }

    /** No pass may start: Ujeebu says so (can_start_pass), else nothing left or something owed. */
    public function blocked(): bool
    {
        if ($this->canStartPass !== null) { return !$this->canStartPass || $this->owed > 0; }
        return ($this->credits <= 0 && !$this->overageAllowed) || $this->owed > 0;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['credits' => $this->credits, 'plan' => $this->plan, 'trialActive' => $this->trialActive, 'trialEndsAt' => $this->trialEndsAt,
            'trialCredits' => $this->trialCredits, 'price' => $this->pricePerCreditUsd, 'margin' => $this->aiMargin, 'owed' => $this->owed,
            'canStartPass' => $this->canStartPass, 'overageAllowed' => $this->overageAllowed, 'aiPassCap' => $this->aiPassCapUsd,
            'aiHardLimit' => $this->aiHardLimitUsd, 'limits' => $this->limits?->toArray()];
    }

    /** @param array<string,mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self((int) ($d['credits'] ?? 0), (string) ($d['plan'] ?? ''), (bool) ($d['trialActive'] ?? false),
            isset($d['trialEndsAt']) ? (int) $d['trialEndsAt'] : null, isset($d['trialCredits']) ? (int) $d['trialCredits'] : null,
            (float) ($d['price'] ?? 0), (float) ($d['margin'] ?? 0), (int) ($d['owed'] ?? 0),
            isset($d['canStartPass']) ? (bool) $d['canStartPass'] : null, (bool) ($d['overageAllowed'] ?? false),
            isset($d['aiPassCap']) ? (float) $d['aiPassCap'] : null, isset($d['aiHardLimit']) ? (float) $d['aiHardLimit'] : null,
            is_array($d['limits'] ?? null) ? KeyLimits::fromArray($d['limits']) : null);
    }
}
