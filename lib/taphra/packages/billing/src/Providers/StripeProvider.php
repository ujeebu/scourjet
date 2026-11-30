<?php
namespace Taphra\Billing\Providers;

use Taphra\Billing\AbstractBillingProvider;
use Taphra\Billing\BillingException;
use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\PaymentMethodResult;
use Taphra\Billing\Results\SubscriptionResult;
use Taphra\Billing\Results\WebhookEvent;

/**
 * Stripe billing provider.
 *
 * Uses Stripe's REST API directly via cURL (no stripe/stripe-php SDK required,
 * though the SDK can be layered on top later by overriding curlRequest calls
 * with $stripe->customers->create() etc.).
 *
 * Config keys (from billing.yml providers.stripe):
 *   secret_key         — sk_live_xxx or sk_test_xxx (required)
 *   webhook_secret     — whsec_xxx for signature verification (required for webhooks)
 *   api_version        — Stripe API date version (default: 2024-06-20)
 *   timeout            — cURL timeout in seconds (default: 30)
 *   webhook_tolerance  — max age of a webhook timestamp in seconds (default: 300)
 */
class StripeProvider extends AbstractBillingProvider
{
    private const API_BASE    = 'https://api.stripe.com/v1';
    private const API_VERSION = '2024-06-20';

    /** Most pages of 100 that listPaymentMethods() reads. */
    private const PAYMENT_METHOD_PAGES = 10;

    // ── Identity ──────────────────────────────────────────────────────────────

    public function getName(): string
    {
        return 'stripe';
    }

    // ── Customers ─────────────────────────────────────────────────────────────

    public function createCustomer(array $data): CustomerResult
    {
        $params = array_filter([
            'email'    => $data['email'] ?? null,
            'name'     => $data['name']  ?? null,
        ]);

        if (!empty($data['metadata'])) {
            foreach ($data['metadata'] as $k => $v) {
                $params["metadata[$k]"] = $v;
            }
        }

        $response = $this->stripePost('/customers', $params);
        $this->log('create_customer', ['customer_id' => $response['id']]);
        return $this->hydrateCustomer($response);
    }

    /** Fetch a Stripe customer by id (cus_...). */
    public function getCustomer(string $customerId): CustomerResult
    {
        $response = $this->stripeGet('/customers/' . rawurlencode($customerId));
        return $this->hydrateCustomer($response);
    }

    /**
     * Update a Stripe customer's email, name and metadata. Empty email or name
     * values are left out, so they cannot be used to clear a field; metadata keys
     * are merged into the existing metadata.
     */
    public function updateCustomer(string $customerId, array $data): CustomerResult
    {
        $params = array_filter([
            'email' => $data['email'] ?? null,
            'name'  => $data['name']  ?? null,
        ]);

        if (!empty($data['metadata'])) {
            foreach ($data['metadata'] as $k => $v) {
                $params["metadata[$k]"] = $v;
            }
        }

        $response = $this->stripePost('/customers/' . rawurlencode($customerId), $params);
        return $this->hydrateCustomer($response);
    }

    /** Delete a Stripe customer. Returns Stripe's `deleted` flag. */
    public function deleteCustomer(string $customerId): bool
    {
        $response = $this->stripeDelete('/customers/' . rawurlencode($customerId));
        return (bool) ($response['deleted'] ?? false);
    }

    // ── Subscriptions ─────────────────────────────────────────────────────────

    public function createSubscription(string $customerId, string $planId, array $options = []): SubscriptionResult
    {
        $params = [
            'customer'      => $customerId,
            'items[0][price]' => $planId,
        ];

        if (isset($options['trial_days']) && $options['trial_days'] > 0) {
            $params['trial_period_days'] = (int) $options['trial_days'];
        }
        if (!empty($options['payment_method'])) {
            $params['default_payment_method'] = $options['payment_method'];
        }
        if (!empty($options['quantity'])) {
            $params['items[0][quantity]'] = (int) $options['quantity'];
        }
        if (!empty($options['metadata'])) {
            foreach ($options['metadata'] as $k => $v) {
                $params["metadata[$k]"] = $v;
            }
        }

        $response = $this->stripePost('/subscriptions', $params);
        $this->log('create_subscription', ['subscription_id' => $response['id']]);
        return $this->hydrateSubscription($response);
    }

    /** Fetch a Stripe subscription by id (sub_...). */
    public function getSubscription(string $subscriptionId): SubscriptionResult
    {
        $response = $this->stripeGet('/subscriptions/' . rawurlencode($subscriptionId));
        return $this->hydrateSubscription($response);
    }

    /**
     * Change the plan, quantity or proration behaviour of a subscription.
     *
     * A plan or quantity change applies to the first subscription item, so it
     * costs an extra request to read that item's id first (Stripe adds an item
     * sent without an id as a new one).
     *
     * @throws BillingException  With provider code subscription_item_not_found
     *                           when a plan or quantity change is asked for and
     *                           the subscription has no item.
     */
    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResult
    {
        $params = [];

        if (!empty($data['plan_id']) || isset($data['quantity'])) {
            // Stripe changes an existing item only when given its id: fetch it first.
            $current = $this->stripeGet('/subscriptions/' . rawurlencode($subscriptionId));
            $itemId  = $current['items']['data'][0]['id'] ?? null;
            if (!$itemId) {
                throw new BillingException(
                    "Subscription $subscriptionId has no item to change the plan or quantity of",
                    'subscription_item_not_found'
                );
            }
            $params['items[0][id]'] = $itemId;
            if (!empty($data['plan_id'])) {
                $params['items[0][price]'] = $data['plan_id'];
            }
        }
        if (isset($data['quantity'])) {
            $params['items[0][quantity]'] = (int) $data['quantity'];
        }
        if (!empty($data['proration_behavior'])) {
            $params['proration_behavior'] = $data['proration_behavior'];
        }

        $response = $this->stripePost('/subscriptions/' . rawurlencode($subscriptionId), $params);
        return $this->hydrateSubscription($response);
    }

    /**
     * Cancel a subscription: at the end of the current period (the subscription
     * stays active until then) or, with $atPeriodEnd false, right away.
     */
    public function cancelSubscription(string $subscriptionId, bool $atPeriodEnd = true): SubscriptionResult
    {
        if ($atPeriodEnd) {
            $response = $this->stripePost('/subscriptions/' . rawurlencode($subscriptionId), [
                'cancel_at_period_end' => 'true',
            ]);
        } else {
            $response = $this->stripeDelete('/subscriptions/' . rawurlencode($subscriptionId));
        }

        $this->log('cancel_subscription', ['subscription_id' => $subscriptionId, 'at_period_end' => $atPeriodEnd]);
        return $this->hydrateSubscription($response);
    }

    /**
     * Undo a cancellation at period end by clearing `cancel_at_period_end`.
     * A subscription that is already canceled cannot be resumed.
     */
    public function resumeSubscription(string $subscriptionId): SubscriptionResult
    {
        $response = $this->stripePost('/subscriptions/' . rawurlencode($subscriptionId), [
            'cancel_at_period_end' => 'false',
        ]);
        return $this->hydrateSubscription($response);
    }

    // ── Charges ───────────────────────────────────────────────────────────────

    public function charge(string $customerId, int $amount, string $currency, array $options = []): ChargeResult
    {
        // Use Payment Intents (recommended over legacy Charges API)
        $params = [
            'amount'               => $amount,
            'currency'             => strtolower($currency),
            'customer'             => $customerId,
            'confirm'              => 'true',
            'automatic_payment_methods[enabled]' => 'true',
        ];

        if (!empty($options['payment_method'])) {
            $params['payment_method'] = $options['payment_method'];
            unset($params['automatic_payment_methods[enabled]']);
        }
        if (!empty($options['description'])) {
            $params['description'] = $options['description'];
        }
        if (!empty($options['return_url'])) {
            $params['return_url'] = $options['return_url'];
        }
        if (!empty($options['metadata'])) {
            foreach ($options['metadata'] as $k => $v) {
                $params["metadata[$k]"] = $v;
            }
        }

        $response = $this->stripePost('/payment_intents', $params);
        $this->log('charge', ['payment_intent_id' => $response['id'], 'amount' => $amount]);
        return $this->hydrateCharge($response);
    }

    /**
     * Refund a payment intent, fully or by $amount (smallest currency unit).
     *
     * $chargeId is the payment intent id (pi_...) that charge() returns. The
     * payment intent is fetched again after the refund, so the result describes
     * the payment, not the refund.
     */
    public function refund(string $chargeId, ?int $amount = null): ChargeResult
    {
        $params = ['payment_intent' => $chargeId];
        if ($amount !== null) {
            $params['amount'] = $amount;
        }

        $refund = $this->stripePost('/refunds', $params);
        // Re-fetch the payment intent to return consistent ChargeResult
        $pi = $this->stripeGet('/payment_intents/' . rawurlencode($chargeId));
        return $this->hydrateCharge($pi);
    }

    // ── Payment Methods ───────────────────────────────────────────────────────

    public function attachPaymentMethod(string $customerId, string $paymentMethodId): PaymentMethodResult
    {
        $response = $this->stripePost(
            '/payment_methods/' . rawurlencode($paymentMethodId) . '/attach',
            ['customer' => $customerId]
        );
        return $this->hydratePaymentMethod($response, $customerId);
    }

    /**
     * Detach a payment method from its customer. True when Stripe returned the
     * payment method.
     */
    public function detachPaymentMethod(string $paymentMethodId): bool
    {
        $response = $this->stripePost(
            '/payment_methods/' . rawurlencode($paymentMethodId) . '/detach',
            []
        );
        return isset($response['id']);
    }

    /**
     * The customer's card payment methods, with the invoice default marked.
     *
     * Only cards are listed. Stripe's pages of 100 are followed until the last
     * one, up to PAYMENT_METHOD_PAGES pages (1,000 cards); a customer with more
     * gets the first 1,000. Costs one request per page plus one for the
     * customer, to find the default payment method.
     *
     * @return PaymentMethodResult[]
     */
    public function listPaymentMethods(string $customerId): array
    {
        $methods = [];
        $query   = [
            'customer' => $customerId,
            'type'     => 'card',
            'limit'    => 100,
        ];
        for ($page = 0; $page < self::PAYMENT_METHOD_PAGES; $page++) {
            $response = $this->stripeGet('/payment_methods', $query);
            $data     = $response['data'] ?? [];
            array_push($methods, ...$data);

            $last = end($data);
            if (empty($response['has_more']) || !is_array($last) || empty($last['id'])) {
                break;
            }
            $query['starting_after'] = $last['id'];
        }

        // Determine the default payment method
        $customer  = $this->stripeGet('/customers/' . rawurlencode($customerId));
        $defaultId = $customer['invoice_settings']['default_payment_method'] ?? null;

        return array_map(
            fn($pm) => $this->hydratePaymentMethod($pm, $customerId, $pm['id'] === $defaultId),
            $methods
        );
    }

    /** Make a payment method the customer's default for invoices and subscriptions. */
    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): CustomerResult
    {
        $response = $this->stripePost('/customers/' . rawurlencode($customerId), [
            'invoice_settings[default_payment_method]' => $paymentMethodId,
        ]);
        return $this->hydrateCustomer($response);
    }

    // ── Webhooks ──────────────────────────────────────────────────────────────

    /**
     * Verify and parse a Stripe webhook.
     *
     * The Stripe-Signature header must carry a timestamp within the tolerance
     * (300 seconds by default, `webhook_tolerance` in the config) and at
     * least one v1 signature that matches the payload; Stripe sends one v1
     * per active signing secret while a secret is being rolled.
     *
     * Each event id is accepted once: a second delivery of the same event
     * within the tolerance window throws BillingException with the provider
     * code `webhook_replayed`. See setWebhookCache() for where ids are kept.
     *
     * @throws BillingException  On a missing secret, a bad or stale signature,
     *                           invalid JSON, a missing event id or a replay.
     */
    public function parseWebhook(string $payload, string $signature): WebhookEvent
    {
        $secret = $this->cfg('webhook_secret', '');
        if (empty($secret)) {
            throw new BillingException('Stripe webhook_secret is not configured', 'provider_not_configured');
        }

        if (!$this->verifyStripeSignature($payload, $signature, (string) $secret)) {
            throw BillingException::webhookSignatureInvalid();
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new BillingException('Webhook payload is not valid JSON');
        }

        $eventId = $event['id'] ?? '';
        if (!is_string($eventId) || $eventId === '') {
            throw new BillingException('Webhook payload has no event id', 'webhook_invalid');
        }

        // The window in which a captured request still passes the timestamp
        // check runs from (t - tolerance) to (t + tolerance), so remember the
        // id for twice the tolerance, plus a minute for clock drift.
        if (!$this->claimWebhookEvent($eventId, 2 * $this->webhookTolerance() + 60)) {
            throw BillingException::webhookReplayed($eventId);
        }

        return $this->hydrateWebhookEvent($event);
    }

    // ── Hosted portal / checkout ──────────────────────────────────────────────

    public function billingPortalUrl(string $customerId, string $returnUrl = ''): string
    {
        $params = ['customer' => $customerId];
        if ($returnUrl) {
            $params['return_url'] = $returnUrl;
        }
        $session = $this->stripePost('/billing_portal/sessions', $params);
        return $session['url'] ?? '';
    }

    /**
     * Create a Stripe Checkout session in subscription mode and return its URL.
     *
     * Options: success_url, cancel_url, quantity (default 1), trial_days and
     * metadata (set on the subscription). Returns '' when Stripe sends no URL.
     */
    public function checkoutUrl(string $customerId, string $planId, array $options = []): string
    {
        $params = [
            'mode'                => 'subscription',
            'customer'            => $customerId,
            'line_items[0][price]'    => $planId,
            'line_items[0][quantity]' => (int) ($options['quantity'] ?? 1),
            'success_url'         => $options['success_url'] ?? '',
            'cancel_url'          => $options['cancel_url']  ?? '',
        ];

        if (!empty($options['trial_days'])) {
            $params['subscription_data[trial_period_days]'] = (int) $options['trial_days'];
        }
        if (!empty($options['metadata'])) {
            foreach ($options['metadata'] as $k => $v) {
                $params["subscription_data[metadata][$k]"] = $v;
            }
        }

        $session = $this->stripePost('/checkout/sessions', $params);
        return $session['url'] ?? '';
    }

    // ── Hydration ─────────────────────────────────────────────────────────────

    private function hydrateCustomer(array $data): CustomerResult
    {
        return new CustomerResult(
            id:       $data['id'],
            email:    $data['email'] ?? '',
            name:     $data['name']  ?? '',
            provider: 'stripe',
            raw:      $data,
        );
    }

    /**
     * Build a SubscriptionResult from a Stripe subscription object. The plan is
     * the price (or legacy plan) of the first subscription item.
     */
    private function hydrateSubscription(array $data): SubscriptionResult
    {
        $item   = $data['items']['data'][0] ?? [];
        $planId = $item['price']['id'] ?? $item['plan']['id'] ?? '';

        return new SubscriptionResult(
            id:                 $data['id'],
            customerId:         $data['customer'],
            planId:             $planId,
            status:             $this->normalizeSubscriptionStatus($data['status'] ?? ''),
            currentPeriodStart: $data['current_period_start'] ?? null,
            currentPeriodEnd:   $data['current_period_end']   ?? null,
            trialEnd:           $data['trial_end']            ?? null,
            canceledAt:         $data['canceled_at']          ?? null,
            provider:           'stripe',
            raw:                $data,
        );
    }

    /**
     * Map a Stripe subscription status to the normalised set: incomplete_expired
     * becomes incomplete, unpaid becomes past_due, and unknown values pass through.
     */
    private function normalizeSubscriptionStatus(string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'active'            => 'active',
            'trialing'          => 'trialing',
            'past_due'          => 'past_due',
            'canceled'          => 'canceled',
            'incomplete'        => 'incomplete',
            'incomplete_expired'=> 'incomplete',
            'unpaid'            => 'past_due',
            'paused'            => 'paused',
            default             => $stripeStatus,
        };
    }

    /** Build a ChargeResult from a Stripe payment intent (or charge) object. */
    private function hydrateCharge(array $data): ChargeResult
    {
        return new ChargeResult(
            id:          $data['id'],
            customerId:  $data['customer'] ?? '',
            amount:      (int) ($data['amount'] ?? 0),
            currency:    $data['currency'] ?? 'usd',
            status:      $this->normalizeChargeStatus($data['status'] ?? ''),
            description: $data['description'] ?? '',
            createdAt:   (int) ($data['created'] ?? time()),
            provider:    'stripe',
            raw:         $data,
        );
    }

    /**
     * Map a payment intent status to the normalised set: the requires_* and
     * processing states become pending, canceled becomes failed, and unknown
     * values pass through.
     */
    private function normalizeChargeStatus(string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'succeeded'          => 'succeeded',
            'requires_payment_method',
            'requires_confirmation',
            'requires_action',
            'processing'         => 'pending',
            'canceled'           => 'failed',
            default              => $stripeStatus,
        };
    }

    /**
     * Build a PaymentMethodResult from a Stripe payment method object. Card fields
     * are empty or 0 for other types.
     */
    private function hydratePaymentMethod(array $data, string $customerId, bool $isDefault = false): PaymentMethodResult
    {
        $card = $data['card'] ?? [];

        return new PaymentMethodResult(
            id:          $data['id'],
            customerId:  $customerId,
            type:        $data['type'] ?? 'card',
            last4:       $card['last4']    ?? '',
            brand:       strtolower($card['brand'] ?? ''),
            expMonth:    (int) ($card['exp_month'] ?? 0),
            expYear:     (int) ($card['exp_year']  ?? 0),
            isDefault:   $isDefault,
            provider:    'stripe',
            raw:         $data,
        );
    }

    /**
     * Build a WebhookEvent from a decoded Stripe event. The event's data object is
     * hydrated when the type maps to a subscription, charge or payment method
     * event; for any other type the object is null.
     */
    private function hydrateWebhookEvent(array $event): WebhookEvent
    {
        $providerType = $event['type'] ?? '';
        $normalised   = $this->normalizeEventType($providerType);
        $object       = null;

        $objectData = $event['data']['object'] ?? [];

        if (!empty($objectData)) {
            $object = match (true) {
                str_starts_with($normalised, 'billing.subscription.') => $this->hydrateSubscription($objectData),
                str_starts_with($normalised, 'billing.charge.')       => $this->hydrateCharge($objectData),
                str_starts_with($normalised, 'billing.payment_method.')=> $this->hydratePaymentMethod(
                    $objectData,
                    $objectData['customer'] ?? ''
                ),
                default => null,
            };
        }

        return new WebhookEvent(
            id:           $event['id'] ?? '',
            type:         $normalised,
            providerType: $providerType,
            object:       $object,
            raw:          $event,
            provider:     'stripe',
            createdAt:    (int) ($event['created'] ?? time()),
        );
    }

    /**
     * Map a Stripe event type to its billing.* name; unmapped types become
     * billing.unknown.
     */
    private function normalizeEventType(string $stripeType): string
    {
        return match ($stripeType) {
            'customer.subscription.created'        => 'billing.subscription.created',
            'customer.subscription.updated'        => 'billing.subscription.updated',
            'customer.subscription.deleted'        => 'billing.subscription.canceled',
            'customer.subscription.trial_will_end' => 'billing.subscription.trial_ending',
            'payment_intent.succeeded'             => 'billing.charge.succeeded',
            'payment_intent.payment_failed'        => 'billing.charge.failed',
            'charge.refunded'                      => 'billing.charge.refunded',
            'payment_method.attached'              => 'billing.payment_method.attached',
            'payment_method.detached'              => 'billing.payment_method.detached',
            'invoice.payment_succeeded'            => 'billing.invoice.payment_succeeded',
            'invoice.payment_failed'               => 'billing.invoice.payment_failed',
            default                                => 'billing.unknown',
        };
    }

    // ── Stripe API helpers ────────────────────────────────────────────────────

    private function stripeGet(string $path, array $query = []): array
    {
        $url = self::API_BASE . $path;
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }
        return $this->httpGet($url, $this->stripeHeaders());
    }

    /** POST form-encoded parameters to a Stripe API path (e.g. "/customers"). */
    private function stripePost(string $path, array $body): array
    {
        return $this->httpPostForm(self::API_BASE . $path, $body, $this->stripeHeaders());
    }

    /** Send a DELETE to a Stripe API path. */
    private function stripeDelete(string $path): array
    {
        return $this->httpDelete(self::API_BASE . $path, $this->stripeHeaders());
    }

    /** Authentication, API version and content type headers for every Stripe request. */
    private function stripeHeaders(): array
    {
        $key     = $this->cfg('secret_key', '');
        $version = $this->cfg('api_version', self::API_VERSION);

        return [
            'Authorization: Bearer ' . $key,
            'Stripe-Version: '        . $version,
            'Content-Type: application/x-www-form-urlencoded',
        ];
    }

    /**
     * Verify Stripe's v1 webhook signature (HMAC-SHA256).
     * @see https://stripe.com/docs/webhooks/signatures
     */
    private function verifyStripeSignature(string $payload, string $sigHeader, string $secret): bool
    {
        // Stripe-Signature: t=1234567890,v1=abc123[,v1=def456][,v0=...]
        $timestamp  = '';
        $signatures = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't') {
                $timestamp = $v;
            } elseif ($k === 'v1' && $v !== '') {
                $signatures[] = $v;
            }
        }

        if ($timestamp === '' || !ctype_digit($timestamp) || $signatures === []) {
            return false;
        }

        // Reject timestamps outside the tolerance (replay protection)
        if (abs(time() - (int) $timestamp) > $this->webhookTolerance()) {
            return false;
        }

        $expected = hash_hmac('sha256', "$timestamp.$payload", $secret);
        $matched  = false;
        foreach ($signatures as $candidate) {
            // Compare every candidate so the time taken does not depend on which one matched.
            $matched = hash_equals($expected, $candidate) || $matched;
        }
        return $matched;
    }

    /** Seconds a webhook timestamp may differ from the server clock. */
    private function webhookTolerance(): int
    {
        $tolerance = (int) $this->cfg('webhook_tolerance', 300);
        return $tolerance > 0 ? $tolerance : 300;
    }

    /**
     * Turn a Stripe error response into a BillingException. Card errors use
     * BillingException::cardDeclined() with the decline code; others carry
     * Stripe's error code (or type) and the HTTP status as the exception code.
     *
     * @throws BillingException
     */
    protected function handleErrorResponse(int $status, array $data): never
    {
        $error   = $data['error'] ?? [];
        $message = $error['message'] ?? "Stripe HTTP $status error";
        $code    = $error['code']    ?? $error['type'] ?? null;

        // Surface card decline codes as a specific exception type
        if (($error['type'] ?? '') === 'card_error') {
            throw BillingException::cardDeclined($error['decline_code'] ?? $code ?? '', $data);
        }

        throw new BillingException($message, $code, $data, $status);
    }
}
