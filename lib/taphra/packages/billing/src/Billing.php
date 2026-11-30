<?php
namespace Taphra\Billing;

use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\PaymentMethodResult;
use Taphra\Billing\Results\SubscriptionResult;
use Taphra\Billing\Results\WebhookEvent;

/**
 * Static facade for billing operations.
 *
 * Usage:
 *   Billing::provider()             // default provider from billing.yml
 *   Billing::provider('stripe')     // explicit provider
 *   Billing::extend('paddle', PaddleProvider::class)
 *
 * Quick-access methods delegate to the default provider:
 *   Billing::createCustomer(['email' => 'alice@example.com'])
 *   Billing::charge('cus_xxx', 999, 'usd')
 *
 * For full method set see BillingProviderInterface.
 */
class Billing
{
    private static ?BillingManager $manager = null;

    // ── Bootstrap ─────────────────────────────────────────────────────────────

    /**
     * Configure billing from a plain PHP array — standalone alternative to billing.yml.
     *
     * Mirrors the DataStore::configure() pattern so every package has one consistent
     * bootstrap call when used outside the full Taphra framework.
     *
     *   Billing::configure([
     *       'default_provider' => 'stripe',
     *       'providers' => [
     *           'stripe' => [
     *               'secret_key'     => 'sk_live_...',
     *               'webhook_secret' => 'whsec_...',
     *           ],
     *       ],
     *   ]);
     *
     * ${ENV_VAR} placeholders in values are still resolved against getenv() / $_ENV.
     * Calling configure() replaces any previously injected manager.
     *
     * @param array $config  Full billing config array (same shape as billing.yml).
     */
    public static function configure(array $config): void
    {
        self::$manager = new BillingManager($config);
    }

    /**
     * Inject a pre-configured manager (e.g. in tests or service providers).
     */
    public static function setManager(BillingManager $manager): void
    {
        self::$manager = $manager;
    }

    /** The shared BillingManager, created from the billing config on first use. */
    public static function getManager(): BillingManager
    {
        if (self::$manager === null) {
            self::$manager = new BillingManager();
        }
        return self::$manager;
    }

    /**
     * Reset the manager singleton — useful in tests.
     */
    public static function reset(): void
    {
        self::$manager = null;
    }

    // ── Provider access ───────────────────────────────────────────────────────

    public static function provider(?string $name = null): BillingProviderInterface
    {
        return self::getManager()->provider($name);
    }

    /**
     * Database connection (a databases.yml key) for the billing tables:
     * `connection` in the billing config; else the connection the app's base
     * DataStore declares (APP_NAMESPACE\DataStores\AppDataStore, app_master in
     * the skeleton); else 'main', the name DataStore::configure() examples use.
     */
    public static function connection(): string
    {
        $configured = self::getManager()->connectionName();
        if ($configured !== '') {
            return $configured;
        }
        $ns   = defined('APP_NAMESPACE') ? (string) APP_NAMESPACE : '';
        $base = $ns !== '' ? $ns . '\\DataStores\\AppDataStore' : 'AppDataStore';
        if (class_exists($base)) {
            $connection = (new \ReflectionClass($base))->getDefaultProperties()['connection'] ?? '';
            if (is_string($connection) && $connection !== '') {
                return $connection;
            }
        }
        return 'main';
    }

    /** Name of the default provider (`default_provider` in the billing config). */
    public static function defaultProvider(): string
    {
        return self::getManager()->defaultProviderName();
    }

    /**
     * Register a custom provider class for a driver name.
     *
     *   Billing::extend('paddle', PaddleProvider::class);
     */
    public static function extend(string $driver, string $class): void
    {
        self::getManager()->extend($driver, $class);
    }

    // ── Customer shortcuts ────────────────────────────────────────────────────

    public static function createCustomer(array $data, ?string $provider = null): CustomerResult
    {
        return self::provider($provider)->createCustomer($data);
    }

    /**
     * Fetch a customer from the default provider, or from $provider when given.
     *
     * @throws BillingException
     */
    public static function getCustomer(string $customerId, ?string $provider = null): CustomerResult
    {
        return self::provider($provider)->getCustomer($customerId);
    }

    // ── Subscription shortcuts ────────────────────────────────────────────────

    public static function createSubscription(
        string $customerId,
        string $planId,
        array $options = [],
        ?string $provider = null
    ): SubscriptionResult {
        return self::provider($provider)->createSubscription($customerId, $planId, $options);
    }

    /**
     * Cancel a subscription at period end, or right away when $atPeriodEnd is
     * false, on the default provider or $provider.
     *
     * @throws BillingException
     */
    public static function cancelSubscription(
        string $subscriptionId,
        bool $atPeriodEnd = true,
        ?string $provider = null
    ): SubscriptionResult {
        return self::provider($provider)->cancelSubscription($subscriptionId, $atPeriodEnd);
    }

    // ── Charge shortcuts ──────────────────────────────────────────────────────

    public static function charge(
        string $customerId,
        int $amount,
        string $currency = 'usd',
        array $options = [],
        ?string $provider = null
    ): ChargeResult {
        return self::provider($provider)->charge($customerId, $amount, $currency, $options);
    }

    /**
     * Refund a charge in full, or $amount in the smallest currency unit, on the
     * default provider or $provider.
     *
     * @throws BillingException
     */
    public static function refund(string $chargeId, ?int $amount = null, ?string $provider = null): ChargeResult
    {
        return self::provider($provider)->refund($chargeId, $amount);
    }

    // ── Payment method shortcuts ──────────────────────────────────────────────

    public static function attachPaymentMethod(
        string $customerId,
        string $paymentMethodId,
        ?string $provider = null
    ): PaymentMethodResult {
        return self::provider($provider)->attachPaymentMethod($customerId, $paymentMethodId);
    }

    /**
     * Payment methods attached to a customer, on the default provider or $provider.
     *
     * @return PaymentMethodResult[]
     * @throws BillingException
     */
    public static function listPaymentMethods(string $customerId, ?string $provider = null): array
    {
        return self::provider($provider)->listPaymentMethods($customerId);
    }

    // ── Webhook shortcuts ─────────────────────────────────────────────────────

    public static function parseWebhook(
        string $payload,
        string $signature,
        ?string $provider = null
    ): WebhookEvent {
        return self::provider($provider)->parseWebhook($payload, $signature);
    }
}
