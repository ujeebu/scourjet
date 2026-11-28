<?php
namespace Taphra;

/**
 * Deferred package wiring registry.
 *
 * Allows bootstrap.php to register per-package configuration callbacks
 * WITHOUT loading the target class. Each class calls applyTo() once at
 * its first-use entry point, which replays the pending static method
 * calls and then discards them.
 *
 * Usage in bootstrap.php:
 *   PackageWiring::register(Validator::class, 'setDatabaseResolver', $fn);
 *
 * Usage inside the target class (called once, at first actual use):
 *   PackageWiring::applyTo(self::class);
 */
class PackageWiring
{
    /** @var array<string, list<array{string, array}>> */
    private static $pending = [];

    /**
     * Register a deferred static method call for $class.
     * Multiple calls with the same class are queued and replayed in order.
     *
     * @param string $class  Fully-qualified class name
     * @param string $method Static method name on $class
     * @param mixed  ...$args Arguments to pass to the method
     */
    public static function register(string $class, string $method, ...$args): void
    {
        self::$pending[$class][] = [$method, $args];
    }

    /**
     * Apply all pending registrations for $class, then discard them.
     * Safe to call multiple times — subsequent calls are no-ops.
     *
     * @param string $class Fully-qualified class name (pass self::class from inside the class)
     */
    public static function applyTo(string $class): void
    {
        if (!isset(self::$pending[$class])) {
            return;
        }
        $entries = self::$pending[$class];
        unset(self::$pending[$class]); // discard before applying so re-entrant calls are safe
        foreach ($entries as [$method, $args]) {
            $class::$method(...$args);
        }
    }
}
