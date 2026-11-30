<?php
namespace Taphra\Billing\Results;

/**
 * Provider-agnostic payment method (card, bank account, etc.).
 */
readonly class PaymentMethodResult
{
    /** Build a payment method record; see each property for what it holds. */
    public function __construct(
        /** Provider-assigned payment method ID. */
        public string $id,

        /** Provider customer ID this method is attached to. */
        public string $customerId,

        /**
         * Normalised type string.
         * Common values: card | bank_account | sepa_debit | us_bank_account
         */
        public string $type,

        /** Last 4 digits of a card or account number; empty when unavailable. */
        public string $last4,

        /** Card brand (e.g. "visa", "mastercard"); empty for non-card types. */
        public string $brand,

        /** Expiry month as integer (1-12); 0 when not applicable. */
        public int $expMonth,

        /** Expiry year as 4-digit integer; 0 when not applicable. */
        public int $expYear,

        /** Whether this is the customer's default payment method. */
        public bool $isDefault,

        /** Provider name (e.g. "stripe"). */
        public string $provider,

        /** Raw provider response. */
        public array $raw = [],
    ) {}

    /**
     * True once the expiry month is over (checked against the server's local
     * time). Methods without an expiry year never expire.
     */
    public function isExpired(): bool
    {
        if ($this->expYear === 0) {
            return false;
        }
        $expiry = mktime(0, 0, 0, $this->expMonth + 1, 1, $this->expYear);
        return $expiry < time();
    }

    /**
     * The normalised fields as an array; the raw provider response is left out.
     *
     * @return array<string, int|string|bool>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'customer_id' => $this->customerId,
            'type'        => $this->type,
            'last4'       => $this->last4,
            'brand'       => $this->brand,
            'exp_month'   => $this->expMonth,
            'exp_year'    => $this->expYear,
            'is_default'  => $this->isDefault,
            'provider'    => $this->provider,
        ];
    }
}
