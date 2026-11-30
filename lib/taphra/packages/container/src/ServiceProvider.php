<?php
namespace Taphra;

use Taphra\Container\Container;

/**
 * Base class for Taphra service providers.
 *
 * A service provider is the canonical place to wire packages and app services
 * into the PSR-11 container. Each provider runs in two phases so that a
 * provider's boot() can safely resolve services registered by other providers.
 *
 * ## Defining a provider
 *
 *   namespace App\Providers;
 *
 *   class MailerServiceProvider extends \Taphra\ServiceProvider
 *   {
 *       public function register(): void
 *       {
 *           // bind only — do NOT call $this->app->get() here
 *           $this->app->bind(Mailer::class, fn() => new Mailer(config('mail.dsn')));
 *       }
 *
 *       public function boot(): void
 *       {
 *           // safe to resolve here — all register() calls have completed
 *           $this->app->get(Mailer::class)->setDefaultFrom(config('mail.from'));
 *       }
 *   }
 *
 * ## Registration
 *
 * Drop the file in `app/Providers/` (auto-discovered) or declare explicitly in
 * `app/Config/app.yml` under `app.providers`.
 *
 * @see \Taphra\ProviderLoader
 */
abstract class ServiceProvider
{
    /** @var Container The application container. */
    protected Container $app;

    /** ProviderLoader passes the application container, available as $this->app. */
    public function __construct(Container $container)
    {
        $this->app = $container;
    }

    /**
     * Register bindings into the container.
     * Only bind here — never resolve (call get()) in this phase.
     */
    abstract public function register(): void;

    /**
     * Called after all providers have completed register().
     * Safe to resolve cross-provider dependencies here.
     */
    public function boot(): void {}

    /**
     * Console commands this provider adds to `php taphra` (Symfony Console
     * Command objects). The console asks every booted provider for them, so
     * a package's commands need no other registration.
     *
     * @return list<object>
     */
    public function commands(): array
    {
        return [];
    }
}
