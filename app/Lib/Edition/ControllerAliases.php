<?php
namespace App\Lib\Edition;

use App\Lib\Account\Edition;

/**
 * Taphra finds a route's controller by name, as App\Controllers\<Name>Controller. While the edition is hosted, a name
 * its pages give (Pages::controllers: 'account' => its class) is that class under this name, made on first use by this
 * autoloader (class_alias). Self-hosted it makes none: such a name is a missing controller, so its path is not found.
 * Registered once by app/bootstrap.php.
 */
final class ControllerAliases
{
    private const PREFIX = 'App\\Controllers\\';
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) { return; }
        spl_autoload_register([self::class, 'load']);
        self::$registered = true;
    }

    public static function load(string $class): void
    {
        if (!str_starts_with($class, self::PREFIX) || !str_ends_with($class, 'Controller') || !Edition::isHosted()) { return; }
        $name = lcfirst(substr($class, strlen(self::PREFIX), -strlen('Controller')));
        $target = Extensions::pages()->controllers()[$name] ?? null;
        if ($target !== null && $target !== $class && class_exists($target)) { class_alias($target, $class); }
    }
}
