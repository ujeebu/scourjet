<?php
namespace App\Lib\Production;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Router;

/**
 * Only the routes app/Config/routes.yml declares answer, in production and in the hosted edition. Taphra sends any path no
 * route matches to /<controller>/<action>/<args> (so /dataset/destroy/<id> reaches
 * DatasetController::destroy without the /datasets/{id} route), and matches routes regardless of
 * case: both are refused here with 404. In production the dev stand-in's /dev/* pages are refused too.
 *
 * A path is declared when a route of its method (HEAD reads as GET), or of the `all:` section,
 * matches it exactly as written (same case, no doubled slash), so the path every later check reads
 * (HostedGate::path, OwnershipGate) is the one the dispatcher routes. Self-hosted dev: does nothing.
 *
 * Before that, a request is refused 404 when the path routed is not the one asked for (asRequested), or when it reached
 * the wrong pool (onItsPool): the API's pool answers the API's paths only, and the API's paths answer on no other.
 */
final class RouteGuard implements MiddlewareInterface
{
    /** @var array<string,list<string>>|null method => anchored, case-sensitive patterns */
    private static ?array $table = null;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!self::active()) {
            return $handler->handle($request);
        }
        $method = strtoupper($request->getMethod());
        $path = self::dispatchedPath($request);
        if (!self::asRequested($request) || !self::onItsPool($request, $path)) {
            // Asked for an API path (its location, its pool): the catalog's not_found with a request id, as the API answers.
            $asked = '/' . trim(explode('?', (string) ($request->getServerParams()['REQUEST_URI'] ?? ''), 2)[0], '/');
            if (\App\Lib\Account\Edition::isHosted() && (\App\Lib\Edition\Extensions::api()->handles($asked) || \App\Lib\Edition\Extensions::api()->handles($path))) {
                $r = \App\Lib\Edition\Extensions::api()->problem('not_found', 'The API has no such path.');
                \App\Lib\Edition\Extensions::api()->requestEnd();
                return $r;
            }
            $f = new Psr17Factory();
            return $f->createResponse(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withBody($f->createStream('Not found'));
        }
        $devPage = str_starts_with($path, '/dev/') && AppMode::isProduction();   // the stand-in's pages: dev only
        if ($method === 'OPTIONS' || $path === '/' || (!$devPage && self::declared($method, $path))) {
            return $handler->handle($request);
        }
        // Hosted, a path of the API's (ApiGate answers it with a problem of the catalog and its request id, never this
        // plain 404): the methods its path takes, none when there is no such path. It never reaches a route.
        if (\App\Lib\Account\Edition::isHosted() && \App\Lib\Edition\Extensions::api()->handles(\App\Lib\Edition\EditionGate::path($request))) {
            return $handler->handle($request->withAttribute(self::UNDECLARED, $path !== '' ? self::methodsFor($path) : []));
        }
        $f = new Psr17Factory();
        return $f->createResponse(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withBody($f->createStream('Not found'));
    }

    /**
     * True when the guard applies to this process: in production, and in the hosted edition in
     * every mode (there the fallback would reach an action with another workspace's id without
     * OwnershipGate seeing it: /dataset/show/<id> is not /datasets/<id>).
     */
    public static function active(): bool
    {
        return AppMode::isProduction() || \App\Lib\Account\Edition::isHosted();
    }

    /**
     * The path as the dispatcher routes it (Taphra's __Uu__ less its trailing slash, with a
     * leading one), or '' when it differs from the one HostedGate and OwnershipGate read.
     */
    public static function dispatchedPath(ServerRequestInterface $r): string
    {
        $q = $r->getQueryParams();
        $u = isset($q['__Uu__']) ? (string) $q['__Uu__'] : ltrim($r->getUri()->getPath(), '/');
        $u = rtrim($u, '/');
        if ($u === '') { return '/'; }
        $raw = $u[0] !== '/' ? '/' . $u : $u;
        return $raw === '/' . trim($u, '/') && !str_contains($raw, '//') ? $raw : '';
    }

    /**
     * False when the path the app routes (__Uu__, which the web server's rewrite sets) is not the path the client asked for
     * (REQUEST_URI): a second __Uu__ in the query string, or /index.php?__Uu__=..., would reach a route through another
     * path's location, and so another pool (review M4). Both are compared with doubled slashes merged, the asked one as sent
     * and decoded once. True when the server sends no REQUEST_URI (tests) or no __Uu__ is set.
     */
    public static function asRequested(ServerRequestInterface $r): bool
    {
        $q = $r->getQueryParams();
        $uri = $r->getServerParams()['REQUEST_URI'] ?? null;
        if (!array_key_exists('__Uu__', $q) || !is_string($uri) || $uri === '') { return true; }
        if (!is_string($q['__Uu__'])) { return false; }
        $norm = static fn(string $p): string => '/' . trim((string) preg_replace('#/+#', '/', $p), '/');
        $asked = explode('?', $uri, 2)[0];
        $routed = $norm($q['__Uu__']);
        return $routed === $norm($asked) || $routed === $norm(rawurldecode($asked));
    }

    /**
     * The pools (review M4): the web server's API locations pass SJ_POOL=api to the API's pool, the others SJ_POOL=ui. On the
     * API's pool only the API's paths (ApiGate::handles) answer; on any other pool, the API's paths never do. Without SJ_POOL
     * (dev, tests, a server with one pool) any path answers, except the API's in hosted production, which always has both.
     */
    public static function onItsPool(ServerRequestInterface $r, string $path): bool
    {
        $pool = (string) ($r->getServerParams()['SJ_POOL'] ?? '');
        $api = \App\Lib\Edition\Extensions::api()->handles($path);
        if ($pool === 'api') { return $api; }
        if ($api && ($pool !== '' || (\App\Lib\Account\Edition::isHosted() && AppMode::isProduction()))) { return false; }
        return true;
    }

    /** The request attribute that tells ApiGate a path or method is not declared: the methods the path takes (a list). */
    public const UNDECLARED = 'sj.undeclared';

    /** The methods routes.yml declares $path for, in a fixed order. @return list<string> */
    public static function methodsFor(string $path): array
    {
        $out = [];
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
            foreach (self::table()[$m] ?? [] as $re) {
                if (preg_match($re, $path)) { $out[] = $m; break; }
            }
        }
        return $out;
    }

    /** True when routes.yml declares $path for $method (or for any method). */
    public static function declared(string $method, string $path): bool
    {
        if ($path === '') { return false; }
        $method = $method === 'HEAD' ? 'GET' : $method;
        foreach ([...(self::table()[$method] ?? []), ...(self::table()['ALL'] ?? [])] as $re) {
            if (preg_match($re, $path)) { return true; }
        }
        return false;
    }

    /** The router's routes changed (an edition added its own: Edition\EditionRoutes): the table is read again. */
    public static function forget(): void
    {
        self::$table = null;
    }

    /** @return array<string,list<string>> */
    private static function table(): array
    {
        if (self::$table === null) {
            self::$table = [];
            foreach (Router::getInstance()->getRoutes() as $r) {
                self::$table[strtoupper((string) $r['method'])][] = '/^' . $r['pattern'] . '$/';
            }
        }
        return self::$table;
    }
}
