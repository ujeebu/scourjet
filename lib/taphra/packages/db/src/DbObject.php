<?php
namespace Taphra;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Minimal base class for taphra/db layer classes.
 *
 * Provides just the singleton getInstance() helper and a log() shim
 * (delegates to a PSR-3 logger; falls back to NullLogger so the package
 * works without any logger configured).
 * Within the full framework, TaphraObject's log() is available on subclasses
 * that are aliased; this class is used only for standalone package use.
 */
class DbObject
{
    /** @var array<string,static> */
    private static $instances = [];

    /** @var LoggerInterface|null */
    static private $logger = null;

    /**
     * Return a shared instance of the called class.
     * @return static
     */
    public static function getInstance()
    {
        $class = static::class;
        if (!isset(self::$instances[$class])) {
            self::$instances[$class] = new static();
        }
        return self::$instances[$class];
    }

    /**
     * Set the PSR-3 logger used by all DbObject instances.
     *
     * @param LoggerInterface $logger
     */
    static public function setLogger(LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    /**
     * Return the configured logger, or a NullLogger if none has been set.
     *
     * @return LoggerInterface
     */
    static public function getLogger(): LoggerInterface
    {
        return self::$logger ?? new NullLogger();
    }

    /**
     * Log a message. Delegates to the PSR-3 logger (NullLogger by default).
     *
     * @param string $message
     * @param string $type    e.g. 'error', 'info'
     * @param string $category
     */
    protected function log($message, $type = 'error', $category = 'db')
    {
        static::getLogger()->log($type, "[$category] $message");
    }
}
