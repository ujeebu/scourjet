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
 */
class StripeProvider extends AbstractBillingProvider
{
    private const API_BASE    = 'https://api.stripe.com/v1';
    private const API_VERSION = '2024-06-20';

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

    public function getCustomer(string $customerId): CustomerResult
    {
        $response = $this->stripeGet('/customers/' . rawurlencode($customerId));
        return $this->hydrateCustomer($response);
    }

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

    public function getSubscription(string $subscriptionId): SubscriptionResult
    {
        $response = $this->stripeGet('/subscriptions/' . rawurlencode($subscriptionId));
        return $this->hydrateSubscription($response);
    }

    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResult
    {
        $params = [];

        if (!empty($data['plan_id'])) {
            // Stripe requires updating items array — fetch existing item ID first
            $current = $this->stripeGet('/subscriptions/' . rawurlencode($subscriptionId));
            $itemId  = $current['items']['data'][0]['id'] ?? null;
            if ($itemId) {
                $params["items[0][id]"]    = $itemId;
                $params["items[0][price]"] = $data['plan_id'];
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

    public function detachPaymentMethod(string $paymentMethodId): bool
    {
        $response = $this->stripePost(
            '/payment_methods/' . rawurlencode($paymentMethodId) . '/detach',
            []
        );
        return isset($response['id']);
    }

    public function listPaymentMethods(string $customerId): array
    {
        $response = $this->stripeGet('/payment_methods', [
            'customer' => $customerId,
            'type'     => 'card',
        ]);

        // Determine the default payment method
        $customer  = $this->stripeGet('/customers/' . rawurlencode($customerId));
        $defaultId = $customer['invoice_settings']['default_payment_method'] ?? null;

        return array_map(
            fn($pm) => $this->hydratePaymentMethod($pm, $customerId, $pm['id'] === $defaultId),
            $response['data'] ?? []
        );
    }

    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): CustomerResult
    {
        $response = $this->stripePost('/customers/' . rawurlencode($customerId), [
            'invoice_settings[default_payment_method]' => $paymentMethodId,
        ]);
        return $this->hydrateCustomer($response);
    }

    // ── Webhooks ──────────────────────────────────────────────────────────────

    public function parseWebhook(string $payload, string $signature): WebhookEvent
    {
        $secret = $this->cfg('webhook_secret', '');
        if (empty($secret)) {
            throw new BillingException('Stripe webhook_secret is not configured', 'provider_not_configured');
        }

        if (!$this->verifyStripeSignature($payload, $signature, $secret)) {
            throw BillingException::webhookSignatureInvalid();
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new BillingException('Webhook payload is not valid JSON');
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

    private function stripePost(string $path, array $body): array
    {
        return $this->httpPostForm(self::API_BASE . $path, $body, $this->stripeHeaders());
    }

    private function stripeDelete(string $path): array
    {
        return $this->httpDelete(self::API_BASE . $path, $this->stripeHeaders());
    }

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
        // Stripe-Signature: t=1234567890,v1=abc123,...
        $parts = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            $parts[$k] = $v;
        }

        $timestamp = $parts['t']  ?? '';
        $v1Sig     = $parts['v1'] ?? '';

        if (!$timestamp || !$v1Sig) {
            return false;
        }

        // Reject timestamps older than 5 minutes (replay protection)
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', "$timestamp.$payload", $secret);
        return hash_equals($expected, $v1Sig);
    }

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
