<?php
namespace Taphra\Billing\Providers;

use Taphra\Billing\AbstractBillingProvider;
use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\PaymentMethodResult;
use Taphra\Billing\Results\SubscriptionResult;
use Taphra\Billing\Results\WebhookEvent;

/**
 * No-op billing provider for testing and development.
 *
 * Returns plausible in-memory stub responses without contacting any external
 * service. Useful in unit tests and local dev environments where you want the
 * billing code paths exercised without a real Stripe account.
 *
 * All IDs use the prefix "null_" so it is obvious they are fake.
 */
class NullProvider extends AbstractBillingProvider
{
    public function getName(): string
    {
        return 'null';
    }

    // ── Customers ─────────────────────────────────────────────────────────────

    public function createCustomer(array $data): CustomerResult
    {
        return new CustomerResult(
            id:       'null_cus_' . uniqid(),
            email:    $data['email'] ?? 'test@example.com',
            name:     $data['name']  ?? '',
            provider: 'null',
        );
    }

    public function getCustomer(string $customerId): CustomerResult
    {
        return new CustomerResult(
            id:       $customerId,
            email:    'test@example.com',
            name:     'Test Customer',
            provider: 'null',
        );
    }

    public function updateCustomer(string $customerId, array $data): CustomerResult
    {
        return new CustomerResult(
            id:       $customerId,
            email:    $data['email'] ?? 'test@example.com',
            name:     $data['name']  ?? 'Test Customer',
            provider: 'null',
        );
    }

    public function deleteCustomer(string $customerId): bool
    {
        return true;
    }

    // ── Subscriptions ─────────────────────────────────────────────────────────

    public function createSubscription(string $customerId, string $planId, array $options = []): SubscriptionResult
    {
        $trialDays = (int) ($options['trial_days'] ?? 0);
        $trialEnd  = $trialDays > 0 ? time() + ($trialDays * 86400) : null;

        return new SubscriptionResult(
            id:                 'null_sub_' . uniqid(),
            customerId:         $customerId,
            planId:             $planId,
            status:             $trialDays > 0 ? 'trialing' : 'active',
            currentPeriodStart: time(),
            currentPeriodEnd:   time() + 2592000, // +30 days
            trialEnd:           $trialEnd,
            canceledAt:         null,
            provider:           'null',
        );
    }

    public function getSubscription(string $subscriptionId): SubscriptionResult
    {
        return new SubscriptionResult(
            id:                 $subscriptionId,
            customerId:         'null_cus_test',
            planId:             'price_test',
            status:             'active',
            currentPeriodStart: time(),
            currentPeriodEnd:   time() + 2592000,
            trialEnd:           null,
            canceledAt:         null,
            provider:           'null',
        );
    }

    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResult
    {
        return $this->getSubscription($subscriptionId);
    }

    public function cancelSubscription(string $subscriptionId, bool $atPeriodEnd = true): SubscriptionResult
    {
        return new SubscriptionResult(
            id:                 $subscriptionId,
            customerId:         'null_cus_test',
            planId:             'price_test',
            status:             'canceled',
            currentPeriodStart: time(),
            currentPeriodEnd:   time() + 2592000,
            trialEnd:           null,
            canceledAt:         $atPeriodEnd ? null : time(),
            provider:           'null',
        );
    }

    public function resumeSubscription(string $subscriptionId): SubscriptionResult
    {
        return new SubscriptionResult(
            id:                 $subscriptionId,
            customerId:         'null_cus_test',
            planId:             'price_test',
            status:             'active',
            currentPeriodStart: time(),
            currentPeriodEnd:   time() + 2592000,
            trialEnd:           null,
            canceledAt:         null,
            provider:           'null',
        );
    }

    // ── Charges ───────────────────────────────────────────────────────────────

    public function charge(string $customerId, int $amount, string $currency, array $options = []): ChargeResult
    {
        return new ChargeResult(
            id:          'null_pi_' . uniqid(),
            customerId:  $customerId,
            amount:      $amount,
            currency:    strtolower($currency),
            status:      'succeeded',
            description: $options['description'] ?? '',
            createdAt:   time(),
            provider:    'null',
        );
    }

    public function refund(string $chargeId, ?int $amount = null): ChargeResult
    {
        return new ChargeResult(
            id:          $chargeId,
            customerId:  '',
            amount:      $amount ?? 0,
            currency:    'usd',
            status:      'refunded',
            description: '',
            createdAt:   time(),
            provider:    'null',
        );
    }

    // ── Payment Methods ───────────────────────────────────────────────────────

    public function attachPaymentMethod(string $customerId, string $paymentMethodId): PaymentMethodResult
    {
        return new PaymentMethodResult(
            id:          $paymentMethodId,
            customerId:  $customerId,
            type:        'card',
            last4:       '4242',
            brand:       'visa',
            expMonth:    12,
            expYear:     (int) date('Y') + 3,
            isDefault:   false,
            provider:    'null',
        );
    }

    public function detachPaymentMethod(string $paymentMethodId): bool
    {
        return true;
    }

    public function listPaymentMethods(string $customerId): array
    {
        return [
            new PaymentMethodResult(
                id:         'null_pm_4242',
                customerId: $customerId,
                type:       'card',
                last4:      '4242',
                brand:      'visa',
                expMonth:   12,
                expYear:    (int) date('Y') + 3,
                isDefault:  true,
                provider:   'null',
            ),
        ];
    }

    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): CustomerResult
    {
        return $this->getCustomer($customerId);
    }

    // ── Webhooks ──────────────────────────────────────────────────────────────

    public function parseWebhook(string $payload, string $signature): WebhookEvent
    {
        $data = json_decode($payload, true) ?? [];

        return new WebhookEvent(
            id:           $data['id'] ?? 'null_evt_' . uniqid(),
            type:         $data['type'] ?? 'billing.unknown',
            providerType: $data['type'] ?? 'unknown',
            object:       null,
            raw:          $data,
            provider:     'null',
            createdAt:    time(),
        );
    }
}
