<?php
namespace Taphra;

/**
 * The framework's application singleton and the app mode.
 *
 * A service locator for the config managers, router, inflector, cache and
 * the service container, kept for the code that predates the PSR-11
 * container. The global class Taphra is an alias of this class and the
 * global getInstance(), getContainer(), getMode() and modeFromEnvironment()
 * helpers call it, so framework code that uses this class directly keeps
 * working when an app defines functions of the same names.
 *
 *   Framework::getInstance()->getConfigManager('app');
 *   Framework::mode() === Framework::PRODUCTION;
 */
class Framework
{
    /** Mode values; the TPHR_PRODUCTION, TPHR_STAGING and TPHR_DEVELOPMENT constants of an app hold the same strings. */
    public const PRODUCTION  = 'prod';
    public const STAGING     = 'stg';
    public const DEVELOPMENT = 'dev';

    private $router          = null;
    private $inflector       = null;
    private $cache           = null;
    private $container       = null;
    private static $instance = null;

    /** Private: use getInstance(). */
    private function __construct() {}

    /** The process-wide instance, created on first use. */
    public static function &getInstance(): self
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * The app mode: $GLOBALS['APP_MODE'] when set, else the app's
     * DEFAULT_MODE constant, else $default (when no app defined either).
     */
    public static function mode(string $default = self::PRODUCTION): string
    {
        if (isset($GLOBALS['APP_MODE'])) {
            return (string) $GLOBALS['APP_MODE'];
        }
        return defined('DEFAULT_MODE') ? (string) DEFAULT_MODE : $default;
    }

    /**
     * The app mode for an APP_ENV value: dev, development or local give
     * development; stg, stage or staging give staging; anything else, an
     * unset APP_ENV included, gives production, so a server that forgot to
     * set it never shows debug pages. IS_PRODUCTION (truthy) forces production.
     */
    public static function modeFromEnvironment(string|false|null $appEnv, mixed $isProduction = null): string
    {
        $isProduction ??= $_SERVER['IS_PRODUCTION'] ?? getenv('IS_PRODUCTION');
        if ($isProduction !== false && $isProduction !== '' && $isProduction !== '0') {
            return self::PRODUCTION;
        }
        return match (strtolower(trim((string) $appEnv))) {
            'dev', 'development', 'local' => self::DEVELOPMENT,
            'stg', 'stage', 'staging'     => self::STAGING,
            default                       => self::PRODUCTION,
        };
    }

    /**
     * The config manager of app/Config/<file>.yml.
     *
     * Uses the app's own <File>ConfigManager class when it has one (namespaced
     * under APP_NAMESPACE\Config first, then global), so its onConfigLoad()
     * hook runs. Any other file gets a plain Taphra\ConfigManager, so a
     * fresh app needs no class per config file.
     */
    public function getConfigManager(string $file, bool $nocache = false): mixed
    {
        $className = ucfirst($file) . 'ConfigManager';
        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        if ($ns) {
            $nsClass = $ns . '\\Config\\' . $className;
            if (class_exists($nsClass)) {
                return $nsClass::getInstance($nocache);
            }
        }
        if ($file !== '' && class_exists($className)) {
            return $className::getInstance($nocache);
        }
        return ConfigManager::forFile($file, $nocache);
    }

    /** The Router singleton, fetched on first use. */
    public function &getRouter(): mixed
    {
        if (!$this->router) {
            $this->router = Router::getInstance();
        }
        return $this->router;
    }

    /** The Inflector singleton, fetched on first use. */
    public function &getInflector(): mixed
    {
        if (!$this->inflector) {
            $this->inflector = Inflector::getInstance();
        }
        return $this->inflector;
    }

    /** The app cache (Cache::getInstance()); null when the configured driver is unavailable. */
    public function &getCache(): mixed
    {
        if (!$this->cache) {
            $this->cache = Cache\Cache::getInstance();
        }
        return $this->cache;
    }

    /**
     * The service container. The first call builds it with the framework's
     * services and boots the app's service providers into it.
     */
    public function &getContainer(): mixed
    {
        if (!$this->container) {
            $this->container = Container\TaphraContainerFactory::create();
            ProviderLoader::boot($this->container);
        }
        return $this->container;
    }
}
