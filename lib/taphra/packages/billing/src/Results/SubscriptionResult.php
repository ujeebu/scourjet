<?php
namespace Taphra\Billing\Results;

/**
 * Provider-agnostic subscription record.
 *
 * Immutable value object returned by subscription operations.
 */
readonly class SubscriptionResult
{
    public function __construct(
        /** Provider-assigned subscription ID (e.g. "sub_xxx"). */
        public string $id,

        /** Provider customer ID this subscription belongs to. */
        public string $customerId,

        /** Plan or price identifier as known to the provider. */
        public string $planId,

        /**
         * Normalised status string.
         * One of: active | trialing | past_due | canceled | incomplete | paused
         */
        public string $status,

        /** Timestamp when the current billing period starts; null when unavailable. */
        public ?int $currentPeriodStart,

        /** Timestamp when the current billing period ends; null when unavailable. */
        public ?int $currentPeriodEnd,

        /** Timestamp when a trial ends; null when not on trial. */
        public ?int $trialEnd,

        /** Timestamp when the subscription was canceled; null if not canceled. */
        public ?int $canceledAt,

        /** Provider name (e.g. "stripe"). */
        public string $provider,

        /** Raw provider response. */
        public array $raw = [],
    ) {}

    public function isActive(): bool
    {
        return in_array($this->status, ['active', 'trialing'], true);
    }

    public function onTrial(): bool
    {
        return $this->status === 'trialing'
            || ($this->trialEnd !== null && $this->trialEnd > time());
    }

    public function isCanceled(): bool
    {
        return $this->status === 'canceled';
    }

    public function toArray(): array
    {
        return [
            'id'                   => $this->id,
            'customer_id'          => $this->customerId,
            'plan_id'              => $this->planId,
            'status'               => $this->status,
            'current_period_start' => $this->currentPeriodStart,
            'current_period_end'   => $this->currentPeriodEnd,
            'trial_end'            => $this->trialEnd,
            'canceled_at'          => $this->canceledAt,
            'provider'             => $this->provider,
        ];
    }
}
