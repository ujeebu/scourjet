<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Config;
use Taphra\FrontController;
use Taphra\Router;

/**
 * PSR-15 middleware that dispatches a request through the Taphra MVC stack.
 *
 * Resolves the URL to a controller/action via Router, then runs any per-route
 * middleware registered via addRouteGroup() before dispatching to FrontController.
 * The action output is captured and returned as a PSR-7 response body.
 */
class ActionDispatcherMiddleware implements MiddlewareInterface
{
    /**
     * Resolve the route, answer a wrong method (405) or a guarded action with
     * a JSON error, copy the parsed body into $_POST for superglobal readers,
     * then run the route's middleware and the action. Terminal: $handler is
     * never called, the response always comes from the action or a middleware.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $queryParams = $request->getQueryParams();
        // Routed on the request URI, the same path AuthMiddleware checked.
        $url         = RoutePath::fromRequest($request);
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

        // Bridge PSR-7 request state to PHP superglobals so that legacy
        // FormRequest::fromGlobals() and superglobal-reading controllers can
        // see the parsed body and Content-Type header.
        $contentType = $request->getHeaderLine('Content-Type');
        if ($contentType !== '') {
            $_SERVER['CONTENT_TYPE'] = $contentType;
        }

        // Populate $_POST from the PSR-7 parsed body (set by JsonBodyMiddleware or
        // similar) so that FormRequest::fromGlobals() and other superglobal readers
        // can see the decoded JSON fields.
        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && !empty($parsedBody)) {
            $_POST = $parsedBody;
        } elseif (\Taphra\Request::isJsonContentType($contentType)) {
            // No parsed body yet — try to decode the raw body stream.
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
            $fc = new FrontController();

            $dispatchMiddleware = new ControllerDispatchMiddleware(
                $fc,
                $controller,
                $action,
                $actionArgs ?: [],
                $factory
            );

            $groupMiddleware = $router->getLastMatchedMiddleware();

            if (empty($groupMiddleware)) {
                // Fast path: no per-route middleware — dispatch directly
                return $dispatchMiddleware->process($request, $handler);
            }

            // Per-route middleware: build an inner pipeline terminating at dispatch
            $pipeline = new MiddlewarePipeline();
            foreach ($groupMiddleware as $middlewareClass) {
                $pipeline->pipe(new $middlewareClass());
            }
            $pipeline->pipe($dispatchMiddleware);

            return $pipeline->handle($request);
        } finally {
            FrontController::$skipAutoDispatch = false;
        }
    }
}
