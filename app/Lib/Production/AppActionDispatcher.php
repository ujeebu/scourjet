<?php
namespace App\Lib\Production;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\FrontController;
use Taphra\Http\ActionDispatcherMiddleware;
use Taphra\Http\ControllerDispatchMiddleware;
use Taphra\Http\RoutePath;
use Taphra\Http\MiddlewarePipeline;
use Taphra\Router;

/**
 * Taphra's ActionDispatcherMiddleware, line for line (Taphra 1.0's: the path from the request URI,
 * 405 for the wrong method and no convention URL into an action a route guards), except that a
 * path the gates read otherwise is not found (gatedAs) and the action runs in a
 * LoggingFrontController, so an action's exception reaches the error log in production. (The
 * framework builds its FrontController inline, so the method is repeated here rather than changed
 * in the framework.) The real server and the HTTP tests both dispatch through it.
 */
final class AppActionDispatcher extends ActionDispatcherMiddleware
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        // Routed on the request URI, the same path AuthMiddleware checked.
        $url         = RoutePath::fromRequest($request);
        // ScourJet's gates (EditionGate, LocalGate, HostedGate, RouteGuard) read the router's __Uu__: a request whose two
        // paths differ (a __Uu__ the client added, a dot segment the URI resolves) was checked as another path, and is not
        // found.
        if (!self::gatedAs($queryParams, $url)) {
            $f = new Psr17Factory();
            return $f->createResponse(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withBody($f->createStream('Not found'));
        }
        $GET         = $queryParams;
        unset($GET['__Uu__']);

        $router = Router::getInstance();
        [$controller, $action, $actionArgs] = FrontController::resolveRequest($router, $url, $GET, $request->getMethod());
        if ($url !== '') {
            $_GET = $GET;
        }

        // Same checks as the FrontController entry: 405 for the wrong method,
        // no convention URL into an action a route guards with middleware.
        try {
            FrontController::guardRoute($router, $controller, $action, $request->getMethod());
        } catch (\Taphra\Exceptions\HttpException $e) {
            $factory  = new Psr17Factory();
            $response = $factory->createResponse($e->getCode())
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withBody($factory->createStream((string) json_encode([
                    'error'   => true,
                    'message' => $e->getMessage(),
                    'code'    => $e->getCode(),
                ])));
            if ($e instanceof \Taphra\Exceptions\MethodNotAllowedException) {
                $response = $response->withHeader('Allow', $e->allowHeader());
            }
            return $response;
        }

        $contentType = $request->getHeaderLine('Content-Type');
        if ($contentType !== '') {
            $_SERVER['CONTENT_TYPE'] = $contentType;
        }

        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && !empty($parsedBody)) {
            $_POST = $parsedBody;
        } elseif (\Taphra\Request::isJsonContentType($contentType)) {
            $raw = (string) $request->getBody();
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $_POST = $decoded;
                }
            }
        }

        $factory = new Psr17Factory();

        FrontController::$skipAutoDispatch = true;
        try {
            $dispatch = new ControllerDispatchMiddleware(new LoggingFrontController(), $controller, $action, $actionArgs ?: [], $factory);
            $groupMiddleware = $router->getLastMatchedMiddleware();
            if (empty($groupMiddleware)) {
                return $dispatch->process($request, $handler);
            }
            $pipeline = new MiddlewarePipeline();
            foreach ($groupMiddleware as $middlewareClass) {
                $pipeline->pipe(new $middlewareClass());
            }
            $pipeline->pipe($dispatch);
            return $pipeline->handle($request);
        } finally {
            FrontController::$skipAutoDispatch = false;
        }
    }

    /**
     * True when the path the gates read (__Uu__, its slashes trimmed and doubled ones merged, as sent or decoded once) is
     * $url, the path dispatched; true too when no __Uu__ is set (the gates then read the URI's path).
     * @param array<string, mixed> $query
     */
    private static function gatedAs(array $query, string $url): bool
    {
        if (!array_key_exists('__Uu__', $query)) { return true; }
        if (!is_string($query['__Uu__'])) { return false; }
        $norm = static fn(string $p): string => trim((string) preg_replace('#/+#', '/', $p), '/');
        return $norm($query['__Uu__']) === $url || $norm(rawurldecode($query['__Uu__'])) === $url;
    }
}
