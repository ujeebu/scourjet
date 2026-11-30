<?php
namespace Taphra\Billing\Migrations;

/**
 * Migration: create billing_customers and billing_subscriptions tables.
 *
 * Run via:  php taphra billing:migrate
 *
 * Supports MySQL, PostgreSQL, SQLite, and MSSQL via Taphra SchemaBuilder.
 */
class CreateBillingTables
{
    /**
     * Create billing_customers and billing_subscriptions. A table that already
     * exists is skipped, so running it again is safe.
     */
    public function up(\Taphra\SchemaBuilder $schema): void
    {
        // ── billing_customers ─────────────────────────────────────────────────
        if (!$schema->hasTable('billing_customers')) {
            $schema->create('billing_customers', function ($t) {
                $t->id();
                $t->string('billable_type', 150);   // owning class (e.g. App\DataStores\UserDataStore)
                $t->integer('billable_id');          // PK of the owning record
                $t->string('provider', 50);          // e.g. "stripe"
                $t->string('provider_id', 100);      // e.g. "cus_xxx"
                $t->string('email', 255);
                $t->string('name', 255)->nullable();
                $t->timestamps();
            });
        }

        // ── billing_subscriptions ─────────────────────────────────────────────
        if (!$schema->hasTable('billing_subscriptions')) {
            $schema->create('billing_subscriptions', function ($t) {
                $t->id();
                $t->integer('billing_customer_id');  // FK → billing_customers.id
                $t->string('provider', 50);          // e.g. "stripe"
                $t->string('provider_id', 100);      // e.g. "sub_xxx"
                $t->string('plan_id', 100);          // price/plan ID at the provider
                $t->string('status', 30);            // active|trialing|past_due|canceled|incomplete|paused
                $t->dateTime('trial_ends_at')->nullable();
                $t->dateTime('current_period_start')->nullable();
                $t->dateTime('current_period_end')->nullable();
                $t->dateTime('canceled_at')->nullable();
                $t->timestamps();
            });
        }
    }

    /** Drop both billing tables (subscriptions first), when they exist. */
    public function down(\Taphra\SchemaBuilder $schema): void
    {
        $schema->dropIfExists('billing_subscriptions');
        $schema->dropIfExists('billing_customers');
    }
}
