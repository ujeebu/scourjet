<?php
namespace Taphra\Billing\DataStore;

/**
 * DataStore for billing_subscriptions table.
 *
 * Table: billing_subscriptions
 *   id, billing_customer_id, provider, provider_id, plan_id, status,
 *   trial_ends_at, current_period_start, current_period_end, canceled_at,
 *   created_at, updated_at
 */
class BillingSubscriptionDataStore extends \Taphra\DataStore
{
    public $objectName = 'billing_subscriptions';
    public $connection = 'main';

    /** Without a connection name, Billing::connection() (billing.yml, else the app's default). */
    public function __construct(string $connection = '', string $objectName = '')
    {
        parent::__construct($connection !== '' ? $connection : \Taphra\Billing\Billing::connection(), $objectName);
    }

    /**
     * All subscriptions belonging to a billing_customers.id.
     *
     * @return \Taphra\DataStoreCollection
     */
    public function findForCustomer(int $billingCustomerId): \Taphra\DataStoreCollection
    {
        return $this->find(['billing_customer_id' => $billingCustomerId]);
    }

    /**
     * Active or trialing subscription for a billing_customers.id, or null.
     */
    public function findActiveForCustomer(int $billingCustomerId): ?\Taphra\DataStoreRow
    {
        return $this->query()
            ->where('billing_customer_id', $billingCustomerId)
            ->whereIn('status', ['active', 'trialing'])
            ->first();
    }

    /**
     * Find by provider subscription ID (e.g. "sub_xxx").
     */
    public function findByProviderId(string $providerId): ?\Taphra\DataStoreRow
    {
        return $this->findOne(['provider_id' => $providerId]);
    }

    /**
     * Insert or update a subscription row from a provider result.
     */
    public function syncFromProvider(
        int     $billingCustomerId,
        string  $provider,
        string  $providerId,
        string  $planId,
        string  $status,
        ?int    $trialEnd,
        ?int    $periodStart,
        ?int    $periodEnd,
        ?int    $canceledAt
    ): void {
        $toDateTime = fn(?int $ts) => $ts ? date('Y-m-d H:i:s', $ts) : null;
        $now        = date('Y-m-d H:i:s');

        $data = [
            'billing_customer_id'  => $billingCustomerId,
            'provider'             => $provider,
            'provider_id'          => $providerId,
            'plan_id'              => $planId,
            'status'               => $status,
            'trial_ends_at'        => $toDateTime($trialEnd),
            'current_period_start' => $toDateTime($periodStart),
            'current_period_end'   => $toDateTime($periodEnd),
            'canceled_at'          => $toDateTime($canceledAt),
            'updated_at'           => $now,
        ];

        $existing = $this->findByProviderId($providerId);
        if ($existing) {
            $this->update(['id' => $existing['id']], $data);
        } else {
            $data['created_at'] = $now;
            $this->resetRecord();
            $this->forceFill($data);
            $this->save();
        }
    }
}
