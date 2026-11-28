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
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $queryParams = $request->getQueryParams();
        $url         = isset($queryParams['__Uu__']) ? rtrim((string) $queryParams['__Uu__'], '/') : '';
        $GET         = $queryParams;
        unset($GET['__Uu__']);

        $controller = '';
        $action     = '';
        $actionArgs = [];

        $router       = Router::getInstance();
        $actionPrefix = Config::get('app.action_prefix', '');

        if ($url === '') {
            $controller = (string) Config::get('app.default_controller');
            $action     = $actionPrefix
                ? ($actionPrefix . ucfirst((string) Config::get('app.default_action')))
                : (string) Config::get('app.default_action');
        } else {
            $router->resolveRoute(
                $url,
                $GET,
                $controller,
                $action,
                $actionArgs,
                $request->getMethod()
            );
            $_GET = $GET;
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
        } elseif (strpos($contentType, 'application/json') !== false) {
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
