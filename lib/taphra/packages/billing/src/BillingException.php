<?php
namespace Taphra\Billing;

/**
 * Base exception for all billing errors.
 */
class BillingException extends \RuntimeException
{
    /** @var string|null  Provider-specific error code (e.g. Stripe decline code). */
    private ?string $providerCode;

    /** @var array  Raw provider error payload for debugging. */
    private array $context;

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

    public function getProviderCode(): ?string
    {
        return $this->providerCode;
    }

    public function getContext(): array
    {
        return $this->context;
    }

    // ── Semantic factory methods ───────────────────────────────────────────────

    public static function cardDeclined(string $declineCode = '', array $context = []): self
    {
        return new self("Card declined: $declineCode", $declineCode, $context);
    }

    public static function customerNotFound(string $customerId): self
    {
        return new self("Billing customer not found: $customerId", 'customer_not_found');
    }

    public static function subscriptionNotFound(string $subscriptionId): self
    {
        return new self("Subscription not found: $subscriptionId", 'subscription_not_found');
    }

    public static function webhookSignatureInvalid(): self
    {
        return new self('Webhook signature verification failed', 'webhook_signature_invalid');
    }

    public static function providerNotConfigured(string $name): self
    {
        return new self("Billing provider not configured: $name", 'provider_not_configured');
    }
}
