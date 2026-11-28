<?php
namespace Taphra\Billing;

use Taphra\Billing\DataStore\BillingCustomerDataStore;
use Taphra\Billing\DataStore\BillingSubscriptionDataStore;
use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\PaymentMethodResult;
use Taphra\Billing\Results\SubscriptionResult;

/**
 * Billable trait — adds billing capabilities to any model.
 *
 * Works with any class that exposes the current row via getRow() (DataStore,
 * plain object, etc.). Override billableId(), billableEmail(), and
 * billableName() if your model uses different field names.
 *
 * Usage:
 *   class UserDataStore extends DataStore {
 *       use \Taphra\Billing\Billable;
 *   }
 *
 *   $user->subscribe('price_monthly');
 *   $user->subscribed();
 *   $user->charge(999, 'usd');
 */
trait Billable
{
    // ── Overridable model introspection ───────────────────────────────────────

    protected function billableId(): int
    {
        return (int) ($this->getRow()['id'] ?? 0);
    }

    protected function billableEmail(): string
    {
        return (string) ($this->getRow()['email'] ?? '');
    }

    protected function billableName(): string
    {
        return (string) ($this->getRow()['name'] ?? $this->billableEmail());
    }

    // ── DataStore factory methods (override in tests to inject stubs) ─────────

    protected function billingCustomerDataStore(): BillingCustomerDataStore
    {
        $conn = $this->billingConnectionName();
        return $conn !== 'main' ? new BillingCustomerDataStore($conn) : new BillingCustomerDataStore();
    }

    protected function billingSubscriptionDataStore(): BillingSubscriptionDataStore
    {
        $conn = $this->billingConnectionName();
        return $conn !== 'main' ? new BillingSubscriptionDataStore($conn) : new BillingSubscriptionDataStore();
    }

    /**
     * Database connection name to use for billing tables.
     * Override to use a dedicated billing database connection.
     */
    protected function billingConnectionName(): string
    {
        return 'main';
    }

    // ── Customer ──────────────────────────────────────────────────────────────

    /**
     * Create (or return existing) billing customer for this model.
     */
    public function createOrGetBillingCustomer(?string $provider = null): CustomerResult
    {
        $provider = $provider ?? Billing::defaultProvider();
        $ds       = $this->billingCustomerDataStore();
        $existing = $ds->findForBillable(static::class, $this->billableId(), $provider);

        if ($existing) {
            return Billing::provider($provider)->getCustomer($existing['provider_id']);
        }

        $customer = Billing::provider($provider)->createCustomer([
            'email' => $this->billableEmail(),
            'name'  => $this->billableName(),
        ]);

        $ds->upsertForBillable(
            static::class,
            $this->billableId(),
            $provider,
            $customer->id,
            $customer->email,
            $customer->name
        );

        return $customer;
    }

    /**
     * Return the provider customer ID for this model, or null if none exists.
     */
    public function billingProviderId(?string $provider = null): ?string
    {
        $provider = $provider ?? Billing::defaultProvider();
        $row = $this->billingCustomerDataStore()
            ->findForBillable(static::class, $this->billableId(), $provider);

        return $row ? ($row['provider_id'] ?? null) : null;
    }

    // ── Subscriptions ─────────────────────────────────────────────────────────

    /**
     * Subscribe this model to a plan.
     *
     * @param  array  $options  trial_days, payment_method, quantity, metadata
     */
    public function subscribe(string $planId, array $options = [], ?string $provider = null): SubscriptionResult
    {
        $customer     = $this->createOrGetBillingCustomer($provider);
        $providerName = $provider ?? Billing::defaultProvider();
        $result       = Billing::provider($providerName)->createSubscription($customer->id, $planId, $options);

        $this->syncSubscription($result, $providerName);
        return $result;
    }

    /**
     * Return true when the model has an active or trialing subscription.
     */
    public function subscribed(?string $provider = null): bool
    {
        return $this->activeSubscription($provider) !== null;
    }

    /**
     * Return true when the model is currently on a trial.
     */
    public function onTrial(?string $provider = null): bool
    {
        $sub = $this->activeSubscription($provider);
        return $sub !== null && $sub['status'] === 'trialing';
    }

    /**
     * Return the active/trialing subscription row, or null.
     *
     * @return \Taphra\DataStoreRow|null
     */
    public function activeSubscription(?string $provider = null): ?\Taphra\DataStoreRow
    {
        $cusRow = $this->billingCustomerDataStore()
            ->findForBillable(static::class, $this->billableId(), $provider ?? Billing::defaultProvider());

        if (!$cusRow) {
            return null;
        }

        return $this->billingSubscriptionDataStore()->findActiveForCustomer((int) $cusRow['id']);
    }

    /**
     * Cancel the active subscription (at period end by default).
     */
    public function cancelSubscription(bool $atPeriodEnd = true, ?string $provider = null): ?SubscriptionResult
    {
        $subRow = $this->activeSubscription($provider);
        if (!$subRow) {
            return null;
        }

        $providerName = $provider ?? Billing::defaultProvider();
        $result       = Billing::provider($providerName)->cancelSubscription($subRow['provider_id'], $atPeriodEnd);

        $this->syncSubscription($result, $providerName);
        return $result;
    }

    // ── Charges ───────────────────────────────────────────────────────────────

    /**
     * Charge this model a one-time amount (smallest currency unit, e.g. cents).
     */
    public function charge(int $amount, string $currency = 'usd', array $options = [], ?string $provider = null): ChargeResult
    {
        $customer = $this->createOrGetBillingCustomer($provider);
        return Billing::provider($provider ?? Billing::defaultProvider())
            ->charge($customer->id, $amount, $currency, $options);
    }

    // ── Payment Methods ───────────────────────────────────────────────────────

    /**
     * List payment methods attached to this model's billing customer.
     *
     * @return PaymentMethodResult[]
     */
    public function paymentMethods(?string $provider = null): array
    {
        $customerId = $this->billingProviderId($provider);
        if (!$customerId) {
            return [];
        }
        return Billing::provider($provider ?? Billing::defaultProvider())->listPaymentMethods($customerId);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function syncSubscription(SubscriptionResult $result, string $providerName): void
    {
        $cusRow = $this->billingCustomerDataStore()
            ->findForBillable(static::class, $this->billableId(), $providerName);

        if (!$cusRow) {
            return;
        }

        $this->billingSubscriptionDataStore()->syncFromProvider(
            billingCustomerId: (int) $cusRow['id'],
            provider:          $providerName,
            providerId:        $result->id,
            planId:            $result->planId,
            status:            $result->status,
            trialEnd:          $result->trialEnd,
            periodStart:       $result->currentPeriodStart,
            periodEnd:         $result->currentPeriodEnd,
            canceledAt:        $result->canceledAt,
        );
    }
}
