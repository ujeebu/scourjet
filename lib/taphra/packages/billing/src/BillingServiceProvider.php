<?php
namespace Taphra\Billing;

use Taphra\ServiceProvider;

/**
 * BillingServiceProvider — wires the billing package into the Taphra container.
 *
 * Registration (choose one):
 *
 *   1. Add to app/Config/app.yml:
 *        all:
 *          providers:
 *            - Taphra\Billing\BillingServiceProvider
 *
 *   2. Drop app/Providers/BillingServiceProvider.php (auto-discovered):
 *        namespace App\Providers;
 *        class BillingServiceProvider extends \Taphra\Billing\BillingServiceProvider {}
 *
 *   3. Use the scaffold command (not yet implemented — add to make:* suite):
 *        php taphra billing:install
 */
class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BillingManager::class, fn() => new BillingManager());
        $this->app->bind(BillingProviderInterface::class, fn() => Billing::provider());
    }

    public function boot(): void
    {
        // Wire the container-managed manager into the static facade so that
        // Billing::provider() and the container both return the same instance.
        $manager = $this->app->get(BillingManager::class);
        Billing::setManager($manager);

        // Register CLI commands with the console application
        if ($this->app->has('console')) {
            $console = $this->app->get('console');
            $console->add(new Console\BillingMigrateCommand());
            $console->add(new Console\BillingSyncCommand());
            $console->add(new Console\BillingWebhooksCommand());
        }
    }
}
