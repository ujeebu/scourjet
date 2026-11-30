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
 * No-op billing provider for testing and development.
 *
 * Returns plausible in-memory stub responses without contacting any external
 * service. Useful in unit tests and local dev environments where you want the
 * billing code paths exercised without a real Stripe account.
 *
 * All IDs use the prefix "null_" so it is obvious they are fake.
 *
 * Webhooks: this provider cannot verify a signature, so parseWebhook() only
 * accepts a payload while tests run (PHPUnit or Pest loaded, or APP_ENV set
 * to "test" or "testing"). Anywhere else it throws, so a webhook URL that
 * names the null provider cannot be used to inject events. Set
 * `allow_unsigned_webhooks: true` in the provider config to accept unsigned
 * payloads elsewhere (local development only), or `false` to refuse them
 * even in tests.
 */
class NullProvider extends AbstractBillingProvider
{
    /** The provider name: "null". */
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

    /** A fixed test customer with the given id. */
    public function getCustomer(string $customerId): CustomerResult
    {
        return new CustomerResult(
            id:       $customerId,
            email:    'test@example.com',
            name:     'Test Customer',
            provider: 'null',
        );
    }

    /** Echo the given email and name back as a customer; nothing is stored. */
    public function updateCustomer(string $customerId, array $data): CustomerResult
    {
        return new CustomerResult(
            id:       $customerId,
            email:    $data['email'] ?? 'test@example.com',
            name:     $data['name']  ?? 'Test Customer',
            provider: 'null',
        );
    }

    /** Always succeeds; nothing is stored. */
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

    /** A fixed active subscription with the given id and a 30-day period from now. */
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

    /** Ignores $data and returns the same stub as getSubscription(). */
    public function updateSubscription(string $subscriptionId, array $data): SubscriptionResult
    {
        return $this->getSubscription($subscriptionId);
    }

    /**
     * A canceled stub. Unlike Stripe, the status is "canceled" even when
     * $atPeriodEnd is true; canceledAt is only set for an immediate cancel.
     */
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

    /** An active stub with the given id. */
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

    /**
     * A refunded stub charge. A full refund ($amount null) reports an amount of 0,
     * since the original charge is not known.
     */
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

    /** Always succeeds; nothing is stored. */
    public function detachPaymentMethod(string $paymentMethodId): bool
    {
        return true;
    }

    /**
     * One default test card (Visa ending 4242) for any customer.
     *
     * @return PaymentMethodResult[]
     */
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

    /** Nothing is stored: returns the getCustomer() stub. */
    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): CustomerResult
    {
        return $this->getCustomer($customerId);
    }

    // ── Webhooks ──────────────────────────────────────────────────────────────

    /**
     * @throws BillingException  Outside tests, unless allow_unsigned_webhooks is true.
     */
    public function parseWebhook(string $payload, string $signature): WebhookEvent
    {
        if (!$this->unsignedWebhooksAllowed()) {
            throw new BillingException(
                'The null billing provider cannot verify webhook signatures; it accepts webhooks only in tests'
                . ' (set allow_unsigned_webhooks: true in its config to accept them elsewhere)',
                'webhook_signature_invalid'
            );
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            $data = [];
        }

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

    /**
     * True when unsigned webhook payloads may be accepted: the explicit
     * `allow_unsigned_webhooks` config value when set, otherwise only while a
     * test runner is loaded or APP_ENV is "test" / "testing".
     */
    protected function unsignedWebhooksAllowed(): bool
    {
        if (array_key_exists('allow_unsigned_webhooks', $this->config)) {
            return filter_var($this->config['allow_unsigned_webhooks'], FILTER_VALIDATE_BOOL);
        }

        $env = getenv('APP_ENV');
        if ($env === false || $env === '') {
            $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? '';
        }
        if (in_array(strtolower((string) $env), ['test', 'testing'], true)) {
            return true;
        }

        return $this->testRunnerActive();
    }

    /**
     * True when PHPUnit (or Pest, which runs on PHPUnit) is loaded.
     */
    protected function testRunnerActive(): bool
    {
        return defined('PHPUNIT_COMPOSER_INSTALL')
            || defined('__PHPUNIT_PHAR__')
            || class_exists('PHPUnit\\Framework\\TestCase', false);
    }
}
