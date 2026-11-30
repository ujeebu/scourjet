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
 *
 * Only providers listed under `providers` can be resolved. The null driver
 * is meant for tests: its webhooks are refused outside a test run unless
 * `allow_unsigned_webhooks: true` is set (see NullProvider).
 */
class BillingManager
{
    /** @var BillingProviderInterface[] Keyed by provider name. */
    private array $instances = [];

    /** @var array<string,class-string> Custom driver → class name overrides. */
    private array $customDrivers = [];

    private array $config;

    /**
     * Use $config as the billing config, or load it (Taphra Config, then
     * billing.yml) when null.
     *
     * @throws BillingException  When billing.yml exists but no YAML parser is installed.
     */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? $this->loadConfig();
    }

    // ── Provider resolution ───────────────────────────────────────────────────

    /**
     * Return a provider by name, or the default provider when $name is null.
     *
     * The name must be listed under `providers` in the billing config.
     *
     * @throws BillingException  When the provider is not configured.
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

    /** `connection` in the billing config ('' when not set). */
    public function connectionName(): string
    {
        $connection = $this->config['connection'] ?? '';
        return is_string($connection) ? $connection : '';
    }

    /** `default_provider` in the billing config, "stripe" when not set. */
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

    /**
     * Build a provider. Only names listed under `providers` in the config can
     * be resolved: a name that is not configured (for example one taken from
     * a webhook URL) throws instead of falling back to a built-in driver.
     *
     * @throws BillingException  When the provider name is not configured.
     */
    private function make(string $name): BillingProviderInterface
    {
        $providers = $this->config['providers'] ?? [];
        if ($name === '' || !is_array($providers) || !array_key_exists($name, $providers)) {
            throw BillingException::providerNotConfigured($name);
        }

        $providerConfig = (array) ($providers[$name] ?? []);
        $driver         = (string) ($providerConfig['driver'] ?? $name);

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

    /**
     * Replace values that are exactly "${NAME}" (upper case, digits, underscores)
     * with the variable NAME, at any depth: getenv('NAME'), else $_ENV['NAME']
     * (where some .env loaders put variables without calling putenv()). An
     * unset or empty variable gives ''. Placeholders inside a longer string are
     * left as they are.
     */
    private function resolveEnvVars(array $config): array
    {
        array_walk_recursive($config, function (&$value) {
            if (is_string($value) && preg_match('/^\$\{([A-Z0-9_]+)\}$/', $value, $m)) {
                $env = getenv($m[1]);
                if ($env === false || $env === '') {
                    $env = $_ENV[$m[1]] ?? '';
                }
                $value = is_scalar($env) ? (string) $env : '';
            }
        });
        return $config;
    }

    /**
     * Load the billing config: the Taphra Config `billing` key when the framework
     * is installed, else the first billing.yml found (under APP_PATH, APP_ROOT or
     * the project root). Returns [] when there is none.
     *
     * @throws BillingException  When a billing.yml exists but neither symfony/yaml
     *                           nor ext-yaml is available to read it.
     */
    private function loadConfig(): array
    {
        // Try the Taphra Config facade first (available in full framework)
        if (class_exists(\Taphra\Config::class)) {
            $cfg = \Taphra\Config::get('billing', null);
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
                if (class_exists('Symfony\\Component\\Yaml\\Yaml')) {
                    $data = \Symfony\Component\Yaml\Yaml::parseFile($path);
                } elseif (function_exists('yaml_parse_file')) {
                    $data = yaml_parse_file($path);
                } else {
                    throw new BillingException(
                        "Cannot read $path: install symfony/yaml or ext-yaml, or call Billing::configure() with an array"
                    );
                }
                return is_array($data) ? $data : [];
            }
        }

        return [];
    }
}
