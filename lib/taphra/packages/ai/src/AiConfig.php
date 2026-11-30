<?php
namespace Taphra\Ai;

/**
 * Loader for ai.yml configuration.
 *
 * Resolves ${ENV_VAR} placeholders against $_ENV / getenv().
 * Singleton per process: reset with AiConfig::reset().
 *
 * ── Standalone usage ─────────────────────────────────────────────────────────
 *
 *   AiConfig::setConfigResolver(function() {
 *       return ['default_provider' => 'anthropic', 'providers' => [...]];
 *   });
 *
 * ── Inside Taphra framework ─────────────────────────────────────────────────
 *   Wired automatically in bootstrap.php via Config::get('ai').
 */
class AiConfig
{
    /** @var array|null */
    private static $config = null;

    /**
     * Optional callable that returns the raw ai config array.
     * Signature: function(): array
     *
     * @var callable|null
     */
    private static $configResolver = null;

    /**
     * Register a callable that returns the full ai config array.
     * Clears the in-memory cache so the new resolver takes effect immediately,
     * unless a compiled framework config cache has an 'ai' section (see load()).
     */
    public static function setConfigResolver(callable $resolver): void
    {
        self::$configResolver = $resolver;
        self::$config         = null;
    }

    /**
     * Get a value by dot-notation key.
     * e.g. AiConfig::get('providers.anthropic.api_key')
     */
    public static function get(string $key, $default = null)
    {
        $config = self::load();
        $parts  = explode('.', $key);
        $node   = $config;

        foreach ($parts as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }

        return is_string($node) ? self::resolveEnv($node) : $node;
    }

    /**
     * Get the full config array for a named provider.
     */
    public static function provider(string $name): array
    {
        $cfg = self::get("providers.$name", []);
        if (!is_array($cfg)) {
            return [];
        }
        array_walk_recursive($cfg, function (&$v) {
            if (is_string($v)) {
                $v = self::resolveEnv($v);
            }
        });
        return $cfg;
    }

    /**
     * The default provider's name: default_provider in the config, 'anthropic' when unset.
     */
    public static function defaultProvider(): string
    {
        return (string) self::get('default_provider', 'anthropic');
    }

    /**
     * Reset the cached config (useful in tests or after changing the resolver).
     */
    public static function reset(): void
    {
        self::$config = null;
    }

    /**
     * The current config state, to put back later with restore(): the loaded config (null
     * when not loaded yet) and the resolver (null when none is registered).
     *
     *   $saved = AiConfig::snapshot();
     *   AiConfig::restore(['config' => ['default_provider' => 'ollama'], 'resolver' => null]);
     *   // ... code that reads AiConfig ...
     *   AiConfig::restore($saved);
     *
     * @return array{config: array|null, resolver: callable|null}
     */
    public static function snapshot(): array
    {
        return ['config' => self::$config, 'resolver' => self::$configResolver];
    }

    /**
     * Put back a state taken with snapshot(). A non-null "config" is used as the loaded config
     * as it is (the framework config cache and the resolver are not consulted until reset()).
     *
     * @param array{config?: array|null, resolver?: callable|null} $snapshot
     */
    public static function restore(array $snapshot): void
    {
        $config   = $snapshot['config'] ?? null;
        $resolver = $snapshot['resolver'] ?? null;
        if ($config !== null && !is_array($config)) {
            throw new \InvalidArgumentException('AiConfig::restore(): "config" must be an array or null.');
        }
        if ($resolver !== null && !is_callable($resolver)) {
            throw new \InvalidArgumentException('AiConfig::restore(): "resolver" must be callable or null.');
        }
        self::$config         = $config;
        self::$configResolver = $resolver;
    }

    /**
     * The ai config, read once and kept. Sources, in order:
     *   1. the framework's compiled config cache (APP_TMP_PATH/config.cache.php) when it
     *      has an 'ai' section: it wins over any resolver, AI::configure() included;
     *   2. the registered resolver (setConfigResolver(), AI::configure());
     *   3. an empty config, when there is no resolver or it throws.
     */
    private static function load(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        // Try framework config cache first (PHP-array cache in APP_TMP_PATH)
        if (defined('APP_TMP_PATH')) {
            $cache = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'config.cache.php';
            if (file_exists($cache)) {
                $all = include $cache;
                if (isset($all['ai'])) {
                    self::$config = $all['ai'];
                    return self::$config;
                }
            }
        }

        // Use registered resolver (apply any deferred bootstrap wiring first)
        if (self::$configResolver === null && class_exists('Taphra\\PackageWiring')) {
            // Framework bootstrap wiring; absent when the package is used alone.
            \Taphra\PackageWiring::applyTo(self::class);
        }
        if (self::$configResolver !== null) {
            try {
                self::$config = (self::$configResolver)() ?? [];
            } catch (\Throwable $e) {
                self::$config = [];
            }
        } else {
            self::$config = [];
        }

        return self::$config;
    }

    /**
     * Replace ${VAR_NAME} with the corresponding environment variable.
     */
    private static function resolveEnv(string $value): string
    {
        return preg_replace_callback('/\$\{([^}]+)\}/', function (array $m) {
            $env = getenv($m[1]);
            if ($env === false) {
                $env = $_ENV[$m[1]] ?? '';
            }
            return $env;
        }, $value);
    }
}
