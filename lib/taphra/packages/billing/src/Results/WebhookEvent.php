<?php
namespace Taphra\Billing\Results;

/**
 * Normalised, provider-agnostic webhook event.
 *
 * Returned by BillingProviderInterface::parseWebhook(). The $type property
 * maps provider-specific event names to normalised billing.* names so that
 * application code does not need to know which provider is in use.
 *
 * Normalised event types
 * ──────────────────────
 *   billing.subscription.created
 *   billing.subscription.updated
 *   billing.subscription.canceled
 *   billing.subscription.trial_ending
 *   billing.charge.succeeded
 *   billing.charge.failed
 *   billing.charge.refunded
 *   billing.payment_method.attached
 *   billing.payment_method.detached
 *   billing.invoice.payment_succeeded
 *   billing.invoice.payment_failed
 *   billing.unknown   (for provider events not yet mapped)
 */
readonly class WebhookEvent
{
    /** Build a webhook event; see each property for what it holds. */
    public function __construct(
        /** Provider-assigned event ID (e.g. "evt_xxx" for Stripe). */
        public string $id,

        /**
         * Normalised event type (billing.* namespace).
         * @see class-level docblock for the full list.
         */
        public string $type,

        /** Provider-original event type string (e.g. "customer.subscription.created"). */
        public string $providerType,

        /**
         * The related object — a SubscriptionResult, ChargeResult, etc.
         * Null for unmapped events.
         */
        public SubscriptionResult|ChargeResult|PaymentMethodResult|null $object,

        /** Raw provider event payload for advanced use. */
        public array $raw,

        /** Provider name (e.g. "stripe"). */
        public string $provider,

        /** Unix timestamp when the event occurred. */
        public int $createdAt,
    ) {}

    /**
     * The event as an array, with the related object as its own toArray() (or
     * null). The raw payload is left out.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'type'          => $this->type,
            'provider_type' => $this->providerType,
            'provider'      => $this->provider,
            'created_at'    => $this->createdAt,
            'object'        => $this->object?->toArray(),
        ];
    }
}
