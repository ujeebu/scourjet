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
 * The billing tables use Billing::connection(): `connection` in billing.yml,
 * else the connection of the app's AppDataStore (app_master in the skeleton).
 */
class BillingServiceProvider extends ServiceProvider
{
    /**
     * billing:migrate, billing:sync and billing:webhooks (they are Symfony
     * Console commands; none when symfony/console is not installed).
     *
     * @return list<object>
     */
    public function commands(): array
    {
        if (!class_exists('Symfony\\Component\\Console\\Command\\Command')) {
            return [];
        }
        return [
            new Console\BillingMigrateCommand(),
            new Console\BillingSyncCommand(),
            new Console\BillingWebhooksCommand(),
        ];
    }

    /** Bind the BillingManager and the default billing provider in the container. */
    public function register(): void
    {
        $this->app->bind(BillingManager::class, fn() => new BillingManager());
        $this->app->bind(BillingProviderInterface::class, fn() => Billing::provider());
    }

    /**
     * Share the container's manager with the Billing facade and add the billing
     * commands to an app-bound console, when there is one.
     */
    public function boot(): void
    {
        // Wire the container-managed manager into the static facade so that
        // Billing::provider() and the container both return the same instance.
        $manager = $this->app->get(BillingManager::class);
        Billing::setManager($manager);

        // An app that binds its own console gets the commands here; the
        // Taphra console adds commands() by itself.
        if ($this->app->has('console')) {
            $console = $this->app->get('console');
            foreach ($this->commands() as $command) {
                $console->add($command);
            }
        }
    }
}
