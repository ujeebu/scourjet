<?php
/**
 * Taphra global helpers.
 *
 * Loaded once from taphra/bootstrap.php after the Composer autoloader.
 * Defines global-namespace functions and the legacy Taphra application
 * singleton (still used as a service locator for Inflector and ConfigManager —
 * will be replaced by the PSR-11 Container in a future major version).
 */

// ── Legacy application singleton ─────────────────────────────────────────────
// New code: use Taphra\Container\Container directly.
class Taphra
{
    private array $configs   = [];
    private $router          = null;
    private $inflector       = null;
    private $cache           = null;
    private $container       = null;
    private static $instance = null;

    private function __construct() {}

    public static function &getInstance(): static
    {
        if (!self::$instance) {
            self::$instance = new static();
        }
        return self::$instance;
    }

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
        return $className::getInstance($nocache);
    }

    public function &getRouter(): mixed
    {
        if (!$this->router) {
            $this->router = \Taphra\Router::getInstance();
        }
        return $this->router;
    }

    public function &getInflector(): mixed
    {
        if (!$this->inflector) {
            $this->inflector = \Taphra\Inflector::getInstance();
        }
        return $this->inflector;
    }

    public function &getCache(): mixed
    {
        if (!$this->cache) {
            $this->cache = \Taphra\Cache\Cache::getInstance();
        }
        return $this->cache;
    }

    public function &getContainer(): mixed
    {
        if (!$this->container) {
            $this->container = \Taphra\Container\TaphraContainerFactory::create();
            \Taphra\ProviderLoader::boot($this->container);
        }
        return $this->container;
    }
}

function getInstance(): Taphra { return Taphra::getInstance(); }
function getContainer(): mixed  { return getInstance()->getContainer(); }

// ── Mode helper ───────────────────────────────────────────────────────────────
function getMode(): string
{
    return isset($GLOBALS['APP_MODE']) ? $GLOBALS['APP_MODE'] : DEFAULT_MODE;
}

// ── Logging shims ─────────────────────────────────────────────────────────────
// Thin wrappers for code that calls the procedural wa_* API.
// New code should use $this->log() from a TaphraObject subclass or inject
// a PSR-3 logger directly.
function wa_log(string $message, string $type = \Taphra\Logger::TYPE_NOTICE, string $category = ''): void
{
    \Taphra\TaphraObject::getInstance()->log($message, $type, $category);
}
function wa_dbg(string $message): void     { \Taphra\TaphraObject::getInstance()->dbg($message); }
function wa_warning(string $message): void { \Taphra\TaphraObject::getInstance()->warning($message); }
function wa_notice(string $message): void  { \Taphra\TaphraObject::getInstance()->notice($message); }
function wa_err(string $errdesc, ?int $errtype = null): mixed
{
    return \Taphra\TaphraObject::getInstance()->err($errdesc, $errtype ?? E_USER_ERROR);
}
