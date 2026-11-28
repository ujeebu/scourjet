<?php
namespace App\Lib\Production;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Config;
use Taphra\FrontController;
use Taphra\Http\ActionDispatcherMiddleware;
use Taphra\Http\ControllerDispatchMiddleware;
use Taphra\Http\MiddlewarePipeline;
use Taphra\Router;

/**
 * Taphra's ActionDispatcherMiddleware, line for line, except that the action runs in a
 * LoggingFrontController, so an action's exception reaches the error log in production. (The
 * framework builds its FrontController inline, so the method is repeated here rather than
 * changed in the framework.) The real server and the HTTP tests both dispatch through it.
 */
final class AppActionDispatcher extends ActionDispatcherMiddleware
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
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
            $router->resolveRoute($url, $GET, $controller, $action, $actionArgs, $request->getMethod());
            $_GET = $GET;
        }

        $contentType = $request->getHeaderLine('Content-Type');
        if ($contentType !== '') {
            $_SERVER['CONTENT_TYPE'] = $contentType;
        }

        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && !empty($parsedBody)) {
            $_POST = $parsedBody;
        } elseif (strpos($contentType, 'application/json') !== false) {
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
}
