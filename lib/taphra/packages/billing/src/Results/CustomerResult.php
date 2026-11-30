<?php
namespace Taphra\Billing\Results;

/**
 * Provider-agnostic customer record.
 *
 * Immutable value object returned by BillingProviderInterface::createCustomer()
 * and ::getCustomer(). Only contains fields meaningful across providers.
 */
readonly class CustomerResult
{
    /** Build a customer record; see each property for what it holds. */
    public function __construct(
        /** Provider-assigned customer ID (e.g. "cus_xxx" for Stripe). */
        public string $id,

        /** Customer email address. */
        public string $email,

        /** Display name; may be empty. */
        public string $name,

        /** Provider name that created this record (e.g. "stripe"). */
        public string $provider,

        /** Raw provider response — use only when you need provider-specific fields. */
        public array $raw = [],
    ) {}

    /**
     * The normalised fields as an array; the raw provider response is left out.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'id'       => $this->id,
            'email'    => $this->email,
            'name'     => $this->name,
            'provider' => $this->provider,
        ];
    }
}
