<?php
namespace Taphra\Lock;

use Taphra\TaphraObject;
use Taphra\Config;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Static facade for acquiring and releasing named distributed locks.
 *
 * The backing driver is resolved from `app.lock.method` in app.yml, or can be
 * specified explicitly per call using the `LockType` enum:
 *
 *   Lock::getLock('report-generation', LockType::File);
 *   Lock::getLock('cron-import',       LockType::Database);
 *
 * Use LockType enum values to specify the driver explicitly.
 *
 * Lock instances are keyed by `"$lockName.$driver"` and cached in a static
 * array, so repeated calls with the same name and driver reuse the same object.
 */
class Lock extends TaphraObject
{
    /** @var array<string, AbstractLock>|null  Per-key lock instance registry. */
    static protected $instances = null;

    /**
     * Resolve (or create) the lock driver instance for a given name + driver pair.
     *
     * @param  string                $lockName  Unique lock identifier.
     * @param  LockType|string|false $use       Driver; false reads from app.yml.
     * @return AbstractLock
     */
    protected static function makeInstance(string $lockName, LockType|string|false $use): AbstractLock
    {
        $driver = match(true) {
            $use instanceof LockType => $use->value,
            (bool) $use             => $use,
            default                 => Config::get('app.lock.method') ?: LockType::File->value,
        };

        $key = "$lockName.$driver";
        if (!isset(self::$instances[$key])) {
            $className           = 'Taphra\\Lock\\' . \Taphra\Framework::getInstance()->getInflector()->classify($driver) . 'Lock';
            self::$instances[$key] = new $className($lockName);
        }
        return self::$instances[$key];
    }

    /**
     * Try to acquire a named lock. The file driver does not wait; the database
     * driver waits up to app.lock.timeout milliseconds (default 0).
     *
     * @param  string                $lockName  Unique lock identifier.
     * @param  LockType|string|false $use       Driver, or false to use the app.yml default.
     * @return bool
     */
    public static function getLock(string $lockName, LockType|string|false $use = false): bool
    {
        return self::makeInstance($lockName, $use)->getLock();
    }

    /**
     * Release a previously acquired lock.
     *
     * @param  string                $lockName  Unique lock identifier.
     * @param  LockType|string|false $use       Driver, or false to use the app.yml default.
     * @return bool
     */
    public static function releaseLock(string $lockName, LockType|string|false $use = false): bool
    {
        return self::makeInstance($lockName, $use)->releaseLock();
    }
}
