<?php
namespace Taphra;

use Taphra\Container\Container;

/**
 * Discovers, instantiates, and boots all registered service providers.
 *
 * Called once from Taphra::getContainer() on the first container access.
 * Providers are run in two phases:
 *
 *   Phase 1 — register(): all providers register their container bindings.
 *   Phase 2 — boot():     all providers run post-registration initialisation.
 *
 * ## Discovery order
 *
 * 1. Explicit list from `app.providers` in `app/Config/app.yml`.
 * 2. Auto-discovered `*.php` files from `app/Providers/` (alphabetical).
 *
 * A class that appears in both sources is only loaded once.
 *
 * ## Resetting between requests (FrankenPHP / long-running processes)
 *
 * Providers run once per container lifetime. Since the container persists
 * across requests in FrankenPHP worker mode, providers also persist — which
 * is correct. Call ProviderLoader::reset() only if you rebuild the container.
 */
class ProviderLoader
{
    private static bool $booted = false;

    /** @var list<ServiceProvider> the providers the last boot() ran */
    private static array $providers = [];

    /**
     * Run all discovered providers against $container.
     * Idempotent: subsequent calls are no-ops unless reset() was called first.
     */
    public static function boot(Container $container): void
    {
        if (self::$booted) {
            return;
        }

        $classes = self::discover();

        // Phase 1 — register
        $instances = [];
        foreach ($classes as $class) {
            $provider = new $class($container);
            $provider->register();
            $instances[] = $provider;
        }

        // Phase 2 — boot (all register() calls have completed)
        foreach ($instances as $provider) {
            $provider->boot();
        }

        self::$providers = $instances;
        self::$booted    = true;
    }

    /**
     * Reset the booted flag so providers will run again on the next boot()
     * call. Only needed when the container is rebuilt (e.g. in tests).
     */
    public static function reset(): void
    {
        self::$booted    = false;
        self::$providers = [];
    }

    /**
     * The providers the container booted, in boot order.
     *
     * @return list<ServiceProvider>
     */
    public static function providers(): array
    {
        return self::$providers;
    }

    /**
     * Return the ordered, de-duplicated list of provider class names to load.
     *
     * @return list<class-string<ServiceProvider>>
     */
    public static function discover(): array
    {
        $seen    = [];
        $classes = [];

        // 1. Explicit config list
        try {
            $configured = Config::get('app.providers', []);
        } catch (\Throwable $e) {
            $configured = [];
        }

        foreach ((array) $configured as $class) {
            if (is_string($class) && $class !== '' && !isset($seen[$class]) && self::isValidProvider($class)) {
                $seen[$class]  = true;
                $classes[]     = $class;
            }
        }

        // 2. Auto-discover from app/Providers/
        if (defined('APP_PATH')) {
            $dir   = APP_PATH . DIRECTORY_SEPARATOR . 'Providers';
            $files = glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: [];
            sort($files);   // alphabetical — deterministic order

            $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';

            foreach ($files as $file) {
                $basename = basename($file, '.php');

                // Try namespaced form first (PSR-4), then bare class name (legacy)
                $candidates = $ns
                    ? [$ns . '\\Providers\\' . $basename, $basename]
                    : [$basename];

                foreach ($candidates as $class) {
                    if (isset($seen[$class])) {
                        break;                    // already queued
                    }
                    if (self::isValidProvider($class)) {
                        $seen[$class]  = true;
                        $classes[]     = $class;
                        break;
                    }
                }
            }
        }

        return $classes;
    }

    /**
     * Return true when $class exists and extends ServiceProvider.
     */
    private static function isValidProvider(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, ServiceProvider::class);
    }
}
