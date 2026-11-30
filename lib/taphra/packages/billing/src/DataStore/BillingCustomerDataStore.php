<?php
namespace Taphra\Billing\DataStore;

/**
 * DataStore for billing_customers table.
 *
 * Table: billing_customers
 *   id, billable_type, billable_id, provider, provider_id, email, name,
 *   created_at, updated_at
 */
class BillingCustomerDataStore extends \Taphra\DataStore
{
    public $objectName = 'billing_customers';
    public $connection = 'main';

    /** Without a connection name, Billing::connection() (billing.yml, else the app's default). */
    public function __construct(string $connection = '', string $objectName = '')
    {
        parent::__construct($connection !== '' ? $connection : \Taphra\Billing\Billing::connection(), $objectName);
    }

    /**
     * Find the row for a given owner model + provider, or null.
     */
    public function findForBillable(string $billableType, int|string $billableId, string $provider): ?\Taphra\DataStoreRow
    {
        return $this->findOne([
            'billable_type' => $billableType,
            'billable_id'   => $billableId,
            'provider'      => $provider,
        ]);
    }

    /**
     * Find by provider customer ID (e.g. "cus_xxx").
     */
    public function findByProviderId(string $providerId, string $provider): ?\Taphra\DataStoreRow
    {
        return $this->findOne(['provider_id' => $providerId, 'provider' => $provider]);
    }

    /**
     * Return all rows for a given provider (used by billing:sync command).
     *
     * @return \Taphra\DataStoreCollection
     */
    public function findAllForProvider(string $provider): \Taphra\DataStoreCollection
    {
        return $this->find(['provider' => $provider]);
    }

    /**
     * Insert or update a customer row for an owner model.
     */
    public function upsertForBillable(
        string     $type,
        int|string $billableId,
        string     $provider,
        string     $providerId,
        string     $email = '',
        string     $name  = ''
    ): void {
        $existing = $this->findForBillable($type, $billableId, $provider);
        $now      = date('Y-m-d H:i:s');

        if ($existing) {
            $this->update(
                ['id' => $existing['id']],
                ['provider_id' => $providerId, 'email' => $email, 'name' => $name, 'updated_at' => $now]
            );
        } else {
            $this->resetRecord();
            $this->forceFill([
                'billable_type' => $type,
                'billable_id'   => $billableId,
                'provider'      => $provider,
                'provider_id'   => $providerId,
                'email'         => $email,
                'name'          => $name,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            $this->save();
        }
    }
}
