<?php
namespace Taphra\Billing\Results;

/**
 * Provider-agnostic subscription record.
 *
 * Immutable value object returned by subscription operations.
 */
readonly class SubscriptionResult
{
    /** Build a subscription record; see each property for what it holds. */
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

    /** True while the subscription grants access: status active or trialing. */
    public function isActive(): bool
    {
        return in_array($this->status, ['active', 'trialing'], true);
    }

    /** True when the status is trialing or the trial end is still in the future. */
    public function onTrial(): bool
    {
        return $this->status === 'trialing'
            || ($this->trialEnd !== null && $this->trialEnd > time());
    }

    /**
     * True once the subscription has ended (status canceled). A subscription set
     * to cancel at period end is still active until then.
     */
    public function isCanceled(): bool
    {
        return $this->status === 'canceled';
    }

    /**
     * The normalised fields as an array (timestamps or null); the raw provider
     * response is left out.
     *
     * @return array<string, int|string|null>
     */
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
