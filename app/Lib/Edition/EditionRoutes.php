<?php
namespace App\Lib\Edition;

use App\Lib\Account\Edition;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use Taphra\Router;

/**
 * The edition's routes (Pages::routes) added to Taphra's router while the edition is hosted, before anything reads the
 * router (the route guard, the dispatcher): first in the app's pipeline. Self-hosted, the router holds routes.yml alone.
 *
 * A process that served a hosted request keeps those routes (the router is one per process: the tests switch editions
 * in one); outOfEdition() then tells EditionGate which paths are the edition's, so they stay "not found" self-hosted.
 */
final class EditionRoutes implements MiddlewareInterface
{
    private static bool $installed = false;
    /** @var array<string, true> the controller names the edition's routes go to */
    private static array $controllers = [];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        self::ensure();
        return $handler->handle($request);
    }

    /** Adds the edition's routes once, while hosted. */
    public static function ensure(): void
    {
        if (self::$installed || !Edition::isHosted()) { return; }
        $pages = Extensions::pages();
        $router = Router::getInstance();
        foreach ($pages->routes() as [$method, $path, $target]) {
            $router->addRoute($method, $path, $target);
            self::$controllers[strtolower(explode('/', $target)[0])] = true;
        }
        self::$installed = true;
        \App\Lib\Production\RouteGuard::forget();
    }

    /** True when $path (for $method) routes to one of the edition's controllers while the edition is not hosted. */
    public static function outOfEdition(string $method, string $path): bool
    {
        if (!self::$installed || Edition::isHosted()) { return false; }
        $get = [];
        $controller = '';
        $action = '';
        $args = [];
        try {
            Router::getInstance()->resolveRoute($path === '' ? '/' : $path, $get, $controller, $action, $args, strtoupper($method) === 'HEAD' ? 'GET' : $method);
        } catch (\Throwable) {
            return false;
        }
        return isset(self::$controllers[strtolower((string) $controller)]);
    }
}
