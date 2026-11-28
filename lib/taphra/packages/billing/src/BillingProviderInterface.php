<?php
namespace Taphra\Billing;

use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\PaymentMethodResult;
use Taphra\Billing\Results\SubscriptionResult;
use Taphra\Billing\Results\WebhookEvent;

/**
 * Common contract for all billing providers.
 *
 * Adding a new provider (Paddle, Braintree, etc.) means:
 *   1. Implement this interface.
 *   2. Register the class name in billing.yml under providers.<name>.driver.
 *
 * All methods throw BillingException on failure — never raw provider exceptions.
 */
interface BillingProviderInterface
{
    // ── Identity ──────────────────────────────────────────────────────────────

    /** Return the provider name as it appears in billing.yml (e.g. "stripe"). */
    public function getName(): string;

    // ── Customers ─────────────────────────────────────────────────────────────

    /**
     * Create a new customer in the provider.
     *
     * @param  array  $data  Keys: email (required), name, metadata (assoc array)
     * @throws BillingException
     */
    public function createCustomer(array $data): CustomerResult;

    /**
     * Retrieve a customer by provider ID.
     *
     * @throws BillingException
     */
    public function getCustomer(string $customerId): CustomerResult;

    /**
     * Update an existing customer.
     *
     * @param  array  $data  Fields to update (email, name, metadata)
     * @throws BillingException
     */
    public function updateCustomer(string $customerId, array $data): CustomerResult;

    /**
     * Delete a customer and all associated data in the provider.
     *
     * @throws BillingException
     */
    public function deleteCustomer(string $customerId): bool;

    // ── Subscriptions ─────────────────────────────────────────────────────────

    /**
     * Subscribe a customer to a plan.
     *
     * @param  array  $options  Keys: trial_days (int), payment_method (string),
     *                          metadata (array), quantity (int, default 1)
     * @throws BillingException
     */
    public function createSubscription(
        string $customerId,
        string $planId,
        array $options = []
    ): SubscriptionResult;

    /**
     * Retrieve a subscription by provider ID.
     *
     * @throws BillingException
     */
    public function getSubscription(string $subscriptionId): SubscriptionResult;

    /**
     * Update a subscription (e.g. change plan, quantity).
     *
     * @param  array  $data  Keys: plan_id, quantity, proration_behavior
     * @throws BillingException
     */
    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResult;

    /**
     * Cancel a subscription.
     *
     * @param  bool  $atPeriodEnd  When true, cancel at the end of the billing period.
     * @throws BillingException
     */
    public function cancelSubscription(string $subscriptionId, bool $atPeriodEnd = true): SubscriptionResult;

    /**
     * Resume a subscription that was set to cancel at period end.
     *
     * @throws BillingException
     */
    public function resumeSubscription(string $subscriptionId): SubscriptionResult;

    // ── Charges ───────────────────────────────────────────────────────────────

    /**
     * Create a one-time charge.
     *
     * @param  array  $options  Keys: description (string), metadata (array),
     *                          payment_method (string), return_url (string for 3DS)
     * @throws BillingException
     */
    public function charge(
        string $customerId,
        int $amount,
        string $currency,
        array $options = []
    ): ChargeResult;

    /**
     * Refund a charge, fully or partially.
     *
     * @param  int|null  $amount  Cents to refund; null = full refund.
     * @throws BillingException
     */
    public function refund(string $chargeId, ?int $amount = null): ChargeResult;

    // ── Payment Methods ───────────────────────────────────────────────────────

    /**
     * Attach a payment method to a customer.
     *
     * @throws BillingException
     */
    public function attachPaymentMethod(string $customerId, string $paymentMethodId): PaymentMethodResult;

    /**
     * Detach a payment method from a customer.
     *
     * @throws BillingException
     */
    public function detachPaymentMethod(string $paymentMethodId): bool;

    /**
     * List all payment methods attached to a customer.
     *
     * @return PaymentMethodResult[]
     * @throws BillingException
     */
    public function listPaymentMethods(string $customerId): array;

    /**
     * Set the customer's default payment method.
     *
     * @throws BillingException
     */
    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): CustomerResult;

    // ── Webhooks ──────────────────────────────────────────────────────────────

    /**
     * Verify the webhook signature and parse the raw body into a WebhookEvent.
     *
     * @param  string  $payload    Raw request body (do NOT json_decode before passing).
     * @param  string  $signature  Value of the provider's signature header.
     * @throws BillingException  On signature mismatch or parse failure.
     */
    public function parseWebhook(string $payload, string $signature): WebhookEvent;

    // ── Provider-specific portal / checkout ───────────────────────────────────

    /**
     * Generate a URL to the provider's hosted billing portal for the customer.
     * Returns an empty string if the provider does not support hosted portals.
     *
     * @param  string  $returnUrl  URL to return to after the portal session.
     * @throws BillingException
     */
    public function billingPortalUrl(string $customerId, string $returnUrl = ''): string;

    /**
     * Generate a hosted checkout session URL for a plan.
     * Returns an empty string if the provider does not support hosted checkout.
     *
     * @param  array  $options  Keys: success_url, cancel_url, trial_days, metadata
     * @throws BillingException
     */
    public function checkoutUrl(string $customerId, string $planId, array $options = []): string;
}
