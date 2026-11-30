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
     * The optional framework packages, keyed by the flag bootstrap.php and
     * `php taphra optimize` use, with one class each package always has.
     */
    public const PACKAGE_CLASSES = [
        'validator' => 'Taphra\\Validator',
        'ai'        => 'Taphra\\Ai\\AiConfig',
        'l10n'      => 'Taphra\\L10n',
    ];

    /**
     * Which optional packages are installed, as [flag => bool].
     *
     * @return array<string, bool>
     */
    public static function detectPackages(): array
    {
        $found = [];
        foreach (self::PACKAGE_CLASSES as $flag => $class) {
            $found[$flag] = self::classAvailable($class);
        }
        return $found;
    }

    /**
     * True when $class can be autoloaded, without loading it when Composer's
     * autoloader is in use (it is asked for the file only). Works the same for
     * a checkout, a Composer install with any vendor folder, and path or
     * symlinked installs.
     */
    public static function classAvailable(string $class): bool
    {
        if (class_exists($class, false) || interface_exists($class, false)) {
            return true;
        }
        if (class_exists(\Composer\Autoload\ClassLoader::class, false)) {
            foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
                if ($loader->findFile($class) !== false) {
                    return true;
                }
            }
        }
        // Not known to Composer: ask any other registered autoloader.
        return class_exists($class);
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
