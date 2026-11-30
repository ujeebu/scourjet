<?php
namespace Taphra\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The path a request is routed on, worked out on the server side.
 *
 * Both entries (FrontController and the PSR-15 ActionDispatcherMiddleware) and
 * the path checks in AuthMiddleware and JwtMiddleware use this one function, so
 * the path an access check looks at is always the path that gets dispatched.
 *
 * The path comes from the request URI (REQUEST_URI), not from the __Uu__ query
 * parameter a client can add itself. The app's base folder (the folder of
 * SCRIPT_NAME) and the front script name (/index.php) are taken off. Only when
 * what is left is empty (the home page, the front script itself, or a CLI run)
 * is __Uu__ used, which keeps index.php?__Uu__=users/5 working; the path checks
 * see that same value, so they still agree with the dispatch. Empty, "." and ".."
 * segments are resolved, and the result has no leading or trailing slash:
 * "users/5", or "" for the home page.
 */
final class RoutePath
{
    /** From the PHP superglobals (the FrontController entry). */
    public static function fromGlobals(): string
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : null;
        $qs  = isset($_GET['__Uu__']) && is_string($_GET['__Uu__']) ? $_GET['__Uu__'] : null;
        return self::resolve($uri, (string) ($_SERVER['SCRIPT_NAME'] ?? ''), $qs);
    }

    /** From a PSR-7 request (the PSR-15 entry and the auth middleware). */
    public static function fromRequest(ServerRequestInterface $request): string
    {
        $server = $request->getServerParams();
        $query  = $request->getQueryParams();
        $qs     = isset($query['__Uu__']) && is_string($query['__Uu__']) ? $query['__Uu__'] : null;
        $path   = $request->getUri()->getPath();
        return self::resolve($path !== '' ? $path : null, (string) ($server['SCRIPT_NAME'] ?? ''), $qs);
    }

    /**
     * @param string|null $requestUri  The request URI or its path; null when there is none (CLI).
     * @param string      $scriptName  SCRIPT_NAME, used to find the app's base folder and front script.
     * @param string|null $routeParam  The __Uu__ query parameter, used only when the URI names no route.
     */
    public static function resolve(?string $requestUri, string $scriptName, ?string $routeParam): string
    {
        $path = $requestUri === null ? '' : rawurldecode((string) parse_url($requestUri, PHP_URL_PATH));

        if (str_ends_with($scriptName, '.php')) {
            $base = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
            if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
                $path = substr($path, strlen($base));
            }
            $script = '/' . basename($scriptName);
            if ($path === $script || str_starts_with($path, $script . '/')) {
                $path = substr($path, strlen($script));
            }
        }

        $path = self::normalise($path);
        if ($path === '' && $routeParam !== null) {
            $path = self::normalise($routeParam);
        }
        return $path;
    }

    /**
     * True when $path is $prefix or below it, comparing whole segments:
     * "/login" covers "/login" and "/login/reset", never "/loginanything".
     * A prefix of "/" covers every path.
     */
    public static function isUnder(string $path, string $prefix): bool
    {
        $path   = '/' . self::normalise($path);
        $prefix = '/' . self::normalise($prefix);
        if ($prefix === '/') {
            return true;
        }
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /** Resolve empty, "." and ".." segments; no leading or trailing slash. */
    public static function normalise(string $path): string
    {
        $out = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }
        return implode('/', $out);
    }
}
