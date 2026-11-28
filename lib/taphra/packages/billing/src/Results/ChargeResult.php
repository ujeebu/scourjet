<?php
namespace Taphra\Billing\Results;

/**
 * Provider-agnostic one-time charge record.
 *
 * Represents the result of a single payment (charge / payment intent).
 */
readonly class ChargeResult
{
    public function __construct(
        /** Provider-assigned charge or payment-intent ID. */
        public string $id,

        /** Provider customer ID; may be empty for guest charges. */
        public string $customerId,

        /** Amount in the smallest currency unit (e.g. cents for USD). */
        public int $amount,

        /** ISO 4217 currency code, lowercase (e.g. "usd"). */
        public string $currency,

        /**
         * Normalised status.
         * One of: succeeded | pending | failed | refunded
         */
        public string $status,

        /** Optional description / statement descriptor. */
        public string $description,

        /** Timestamp when the charge was created. */
        public int $createdAt,

        /** Provider name (e.g. "stripe"). */
        public string $provider,

        /** Raw provider response. */
        public array $raw = [],
    ) {}

    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    /** Amount as a human-readable decimal string (e.g. "9.99"). */
    public function amountFormatted(): string
    {
        return number_format($this->amount / 100, 2);
    }

    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'customer_id' => $this->customerId,
            'amount'      => $this->amount,
            'currency'    => $this->currency,
            'status'      => $this->status,
            'description' => $this->description,
            'created_at'  => $this->createdAt,
            'provider'    => $this->provider,
        ];
    }
}
