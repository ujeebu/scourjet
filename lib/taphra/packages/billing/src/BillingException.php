<?php
namespace Taphra\Billing;

/**
 * Base exception for all billing errors.
 */
class BillingException extends \RuntimeException implements \Taphra\TaphraExceptionInterface
{
    /** @var string|null  Provider-specific error code (e.g. Stripe decline code). */
    private ?string $providerCode;

    /** @var array  Raw provider error payload for debugging. */
    private array $context;

    /**
     * Create a billing error.
     *
     * @param string|null $providerCode  Provider error code (e.g. a Stripe decline code)
     *                                   or a normalised one ("webhook_replayed").
     * @param array       $context       Raw provider error payload.
     * @param int         $code          Exception code; providers pass the HTTP status here.
     */
    public function __construct(
        string $message,
        ?string $providerCode = null,
        array $context = [],
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->providerCode = $providerCode;
        $this->context      = $context;
    }

    /** Provider or normalised error code; null when the error had none. */
    public function getProviderCode(): ?string
    {
        return $this->providerCode;
    }

    /** Raw provider error payload ([] when there was none). */
    public function getContext(): array
    {
        return $this->context;
    }

    // ── Semantic factory methods ───────────────────────────────────────────────

    public static function cardDeclined(string $declineCode = '', array $context = []): self
    {
        return new self("Card declined: $declineCode", $declineCode, $context);
    }

    /** No customer with this id at the provider (code customer_not_found). */
    public static function customerNotFound(string $customerId): self
    {
        return new self("Billing customer not found: $customerId", 'customer_not_found');
    }

    /** No subscription with this id at the provider (code subscription_not_found). */
    public static function subscriptionNotFound(string $subscriptionId): self
    {
        return new self("Subscription not found: $subscriptionId", 'subscription_not_found');
    }

    /** The webhook signature did not verify (code webhook_signature_invalid). */
    public static function webhookSignatureInvalid(): self
    {
        return new self('Webhook signature verification failed', 'webhook_signature_invalid');
    }

    /**
     * The webhook event was already accepted (a replayed or duplicate delivery).
     */
    public static function webhookReplayed(string $eventId = ''): self
    {
        return new self(
            'Webhook event already received' . ($eventId !== '' ? ": $eventId" : ''),
            'webhook_replayed'
        );
    }

    /**
     * The provider name is not listed in the billing config, or its driver class
     * was not found (code provider_not_configured).
     */
    public static function providerNotConfigured(string $name): self
    {
        return new self("Billing provider not configured: $name", 'provider_not_configured');
    }
}
