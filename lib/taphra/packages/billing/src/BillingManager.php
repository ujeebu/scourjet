<?php
namespace Taphra\Billing;

use Taphra\Billing\Providers\NullProvider;
use Taphra\Billing\Providers\StripeProvider;

/**
 * Factory and registry for billing providers.
 *
 * Reads from app/Config/billing.yml (or an injected config array for tests).
 * Provider instances are singletons within the manager lifetime.
 *
 * Config shape (billing.yml):
 *   default_provider: stripe
 *   providers:
 *     stripe:
 *       driver: stripe                  # optional — defaults to lower-cased key
 *       secret_key: "${STRIPE_SECRET}"
 *       webhook_secret: "${STRIPE_WEBHOOK_SECRET}"
 *     null:
 *       driver: null
 */
class BillingManager
{
    /** @var BillingProviderInterface[] Keyed by provider name. */
    private array $instances = [];

    /** @var array<string,class-string> Custom driver → class name overrides. */
    private array $customDrivers = [];

    private array $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? $this->loadConfig();
    }

    // ── Provider resolution ───────────────────────────────────────────────────

    /**
     * Return the default provider (as set in billing.yml → default_provider).
     */
    public function provider(?string $name = null): BillingProviderInterface
    {
        $name = $name ?? $this->defaultProviderName();

        if (isset($this->instances[$name])) {
            return $this->instances[$name];
        }

        $this->instances[$name] = $this->make($name);
        return $this->instances[$name];
    }

    public function defaultProviderName(): string
    {
        return (string) ($this->config['default_provider'] ?? 'stripe');
    }

    // ── Custom driver registration ────────────────────────────────────────────

    /**
     * Register a custom provider class for a driver name.
     *
     *   BillingManager::extend('paddle', PaddleProvider::class);
     */
    public function extend(string $driver, string $class): void
    {
        $this->customDrivers[$driver] = $class;
        // Clear cached instance so next call rebuilds with the new class
        unset($this->instances[$driver]);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function make(string $name): BillingProviderInterface
    {
        $providerConfig = (array) ($this->config['providers'][$name] ?? []);
        $driver         = $providerConfig['driver'] ?? $name;

        // Resolve ENV_VAR placeholders in config values
        $providerConfig = $this->resolveEnvVars($providerConfig);

        if (isset($this->customDrivers[$driver])) {
            $class = $this->customDrivers[$driver];
            return new $class($providerConfig);
        }

        return match ($driver) {
            'stripe' => new StripeProvider($providerConfig),
            'null'   => new NullProvider($providerConfig),
            default  => $this->resolveByConvention($driver, $providerConfig),
        };
    }

    /**
     * Try to instantiate Taphra\Billing\Providers\<StudlyCaps>Provider.
     * Allows community packages to drop a Provider class anywhere in the
     * autoloaded namespace without calling extend().
     */
    private function resolveByConvention(string $driver, array $config): BillingProviderInterface
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $driver)));
        $class  = 'Taphra\\Billing\\Providers\\' . $studly . 'Provider';

        if (!class_exists($class)) {
            throw BillingException::providerNotConfigured($driver);
        }

        return new $class($config);
    }

    private function resolveEnvVars(array $config): array
    {
        array_walk_recursive($config, function (&$value) {
            if (is_string($value) && preg_match('/^\$\{([A-Z0-9_]+)\}$/', $value, $m)) {
                $value = getenv($m[1]) ?: '';
            }
        });
        return $config;
    }

    private function loadConfig(): array
    {
        // Try the Taphra Config facade first (available in full framework)
        if (function_exists('config')) {
            $cfg = config('billing', null);
            if (is_array($cfg)) {
                return $cfg;
            }
        }

        // Fallback: read billing.yml directly
        $candidates = [
            defined('APP_PATH')  ? APP_PATH  . '/Config/billing.yml'  : null,
            defined('APP_ROOT')  ? APP_ROOT  . '/app/Config/billing.yml' : null,
            dirname(__DIR__, 4) . '/app/Config/billing.yml',
        ];

        foreach ($candidates as $path) {
            if ($path && file_exists($path)) {
                if (!function_exists('yaml_parse_file')) {
                    // Fallback to symfony/yaml if ext-yaml not available
                    if (class_exists('Symfony\\Component\\Yaml\\Yaml')) {
                        return \Symfony\Component\Yaml\Yaml::parseFile($path) ?? [];
                    }
                }
                $data = yaml_parse_file($path);
                return is_array($data) ? $data : [];
            }
        }

        return [];
    }
}
