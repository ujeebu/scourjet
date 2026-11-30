<?php
namespace Taphra\Billing\Results;

/**
 * Provider-agnostic one-time charge record.
 *
 * Represents the result of a single payment (charge / payment intent).
 */
readonly class ChargeResult
{
    /**
     * Currencies whose smallest unit is the whole unit (Stripe's zero-decimal
     * list): an amount of 500 JPY is 500 yen, not 5.00.
     */
    public const ZERO_DECIMAL_CURRENCIES = [
        'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
        'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
    ];

    /** Build a charge record; see each property for what it holds. */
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

    /** True when the payment went through (status "succeeded"). */
    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    /**
     * Amount as a human-readable string: "9.99" for 999 USD, "1,000" for
     * 1000 JPY (no decimals for ZERO_DECIMAL_CURRENCIES), with a comma
     * between thousands.
     */
    public function amountFormatted(): string
    {
        if (in_array(strtolower($this->currency), self::ZERO_DECIMAL_CURRENCIES, true)) {
            return number_format($this->amount, 0);
        }
        return number_format($this->amount / 100, 2);
    }

    /**
     * The normalised fields as an array; the raw provider response is left out.
     *
     * @return array<string, int|string>
     */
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
