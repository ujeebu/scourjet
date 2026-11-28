<?php
namespace Taphra;

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;

/*

Taphra (http://www.taphra.com)

*/

/**
 * Front controller — the single entry point that maps URLs to controller actions.
 *
 * On every request the constructor:
 *   1. Extracts the `__Uu__` URL parameter and rebuilds `$_GET` without it.
 *   2. Resolves the route via `Router` → `$controller`, `$action`, `$actionArgs`.
 *   3. Delegates to `execute()`, which instantiates the controller, handles
 *      action caching, injects `FormRequest` dependencies, and manages the
 *      before/after hook lifecycle.
 *
 * ## PSR-15 / middleware usage
 *
 * When the app is run through a PSR-15 `MiddlewarePipeline`, set
 * `FrontController::$skipAutoDispatch = true` before constructing so the
 * constructor is a no-op; `ActionDispatcherMiddleware` calls `execute()`
 * directly with the resolved route.
 *
 * ## Request flow (non-PSR-15 path)
 *
 *   index.php → new FrontController()
 *             → Router::resolveRoute()
 *             → execute($controller, $action, $args)
 *                 ├── $controller->beforeAction()
 *                 ├── Cache check (early return on hit)
 *                 ├── buildActionArgs() — FormRequest injection
 *                 ├── call_user_func_array($controller, $actionName, $args)
 *                 ├── $controller->beforeRender() / directRender() / afterRender()
 *                 ├── Cache store (on miss)
 *                 └── $controller->afterAction()
 */
class FrontController extends TaphraObject
{
    /** @var object|null  Cached action info object (populated when action is cached). */
    public $cacheInfoObj = null;

    /** @var string  View file path (used by legacy render path). */
    public $viewFile = '';

    /** @var string  Action prefix prepended to every action name (from app.yml). */
    private $actionPrefix = '';

    /** @var Router  Router singleton. */
    private $router = '';

    /**
     * When true, __construct() returns immediately without dispatching.
     *
     * Set to true by ActionDispatcherMiddleware before constructing to prevent
     * double-dispatch when the PSR-15 pipeline is active. Defaults to false so
     * all existing app code that uses `new FrontController()` directly is
     * unaffected.
     *
     * @var bool
     */
    public static $skipAutoDispatch = false;

    /**
     * Parse the URL, resolve the route, and dispatch the action.
     *
     * Exits immediately (no-op) when `$skipAutoDispatch` is true.
     */
    public function __construct()
    {
        if (self::$skipAutoDispatch) {
            return;
        }

        // Enable per-request query logging in development mode.
        if (isset($GLOBALS['APP_MODE']) && $GLOBALS['APP_MODE'] === TPHR_DEVELOPMENT) {
            QueryLog::enable();
        }

        $url = '';

        // Extract the internal routing parameter from $_GET.
        // $_GET is rebuilt without __Uu__ so controllers see only real query params.
        // Note: the original unmodified $_GET (including __Uu__) is not preserved
        // elsewhere; if you need it, save a copy before this point in index.php.
        $GET = [];
        foreach ($_GET as $key => $val) {
            if ($key === '__Uu__') {
                $url = $val;
            } else {
                $GET[$key] = $val;
            }
        }

        $this->router       = Router::getInstance();
        $this->actionPrefix = Config::get('app.action_prefix');

        if ($url === '') {
            $this->execute(
                Config::get('app.default_controller'),
                $this->actionPrefix
                    ? ($this->actionPrefix . ucfirst(Config::get('app.default_action')))
                    : Config::get('app.default_action')
            );
        } else {
            $url = rtrim($url, '/');

            $controller = '';
            $action     = '';
            $actionArgs = [];
            $this->router->resolveRoute($url, $GET, $controller, $action, $actionArgs);

            // Override $_GET with the cleaned array (query params only, no __Uu__).
            $_GET = $GET;

            if ($controller === '' && $action === '') {
                throw new TaphraException('Page Cannot be Found');
            } else {
                $this->execute($controller, $action, $actionArgs ?: []);
            }
        }
    }

    /**
     * Instantiate the named controller and invoke the given action.
     *
     * Handles the full lifecycle:
     *   - Controller instantiation and existence check
     *   - `beforeAction()` hook
     *   - Action cache lookup (early return on hit)
     *   - `FormRequest` dependency injection via `buildActionArgs()`
     *   - Output buffering around the action + `beforeRender()` / `directRender()`
     *   - `afterRender()` hook + optional cache store
     *   - `afterAction()` hook + final output flush
     *
     * @param  string $module  Controller base name (e.g. 'users' → UserController).
     * @param  string $action  Action method name.
     * @param  array  $params  Positional route parameters captured from the URL.
     * @return bool            Always true on success.
     * @throws TaphraException  On missing controller, missing action, or FORBIDDEN.
     */
    public function execute(string $module, string $action, array $params = []): bool
    {
        $controllerName = ucfirst($module);
        $ns             = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $className      = $ns
            ? $ns . '\\Controllers\\' . $controllerName . 'Controller'
            : $controllerName . 'Controller';

        if (strpos($controllerName, '.') === false) {
            if (!class_exists($className)) {
                // Fallback: try the bare global-namespace class name for backward
                // compatibility with apps that use classmap-loaded controllers without
                // a namespace (e.g. the built-in sandbox).
                $bare = $controllerName . 'Controller';
                if ($ns !== '' && class_exists($bare)) {
                    $className = $bare;
                } else {
                    throw new TaphraException(
                        "Missing controller class '{$className}' for route '{$controllerName}'."
                    );
                }
            }
        } else {
            // Controller name contains a dot — file not found; bail silently.
            $this->log("file $module not found.");
            return true;
        }

        $this->log("action $module:$action - start");

        /** @var Controller $controller */
        $controller         = new $className();
        $controller->name   = $controllerName;
        $controller->action = $action;

        if ($controllerName === 'App') {
            throw new TaphraException('Direct access to AppController is not allowed.');
        }

        $controller->beforeAction();

        // Resolve themed action name (e.g. 'index_dark' for theme 'dark').
        $theme       = $controller->getNormalizedThemeName();
        $themedAction = $theme ? "{$action}_{$theme}" : '';

        // Only initialise the cache driver when the app actually has cache rules
        // configured. Skipping it avoids FileCacher disk I/O on every request
        // for apps that never use action caching.
        $cache            = null;
        $actionCacheRules = null;
        if (Cache::hasCacheConfig()) {
            $cache = getInstance()->getCache();
            $actionCacheRules = $cache->getActionCacheRules($controllerName, $action);
        }

        if ($actionCacheRules && $actionCacheRules->isActive()) {
            $found         = false;
            $cachedContent = $cache->getCachedAction($controllerName, $controller->action, $params, $found);

            if ($found) {
                ob_start();
                echo $cachedContent;
                ob_end_flush();
                $this->log("action $module:$action [cached] - finish.");
                return true;
            }
        }

        /////START processing action
        ob_start();

        // Resolve the effective action name: themed variant takes priority.
        $actionName       = $this->actionPrefix
            ? ($this->actionPrefix . ucfirst($controller->action))
            : $controller->action;
        $themedActionName = '';
        if ($themedAction) {
            $themedActionName = $this->actionPrefix
                ? ($this->actionPrefix . ucfirst($themedAction))
                : $themedAction;
        }

        if ($themedAction && method_exists($controller, $themedActionName)) {
            $args        = $this->buildActionArgs($controller, $themedActionName, $params);
            $returnValue = call_user_func_array([$controller, $themedActionName], $args);
        } elseif (method_exists($controller, $actionName)) {
            $args        = $this->buildActionArgs($controller, $actionName, $params);
            $returnValue = call_user_func_array([$controller, $actionName], $args);
        } else {
            throw new TaphraException(
                "Action '{$actionName}' not found in controller '{$controllerName}'."
            );
        }

        // A non-null return value is echoed directly; null triggers auto-render.
        if ($returnValue !== null) {
            $controller->beforeRender();
            echo $returnValue;
        } else {
            if ($controller->autoRender) {
                $controller->name = $module;
                $controller->beforeRender();
                $controller->directRender();
            }
        }

        $content = ob_get_contents();
        ob_end_clean();

        $controller->afterRender($content);

        // Store action output in cache when rules are configured.
        if ($actionCacheRules && $cache !== null) {
            $cache->cacheAction($content, $actionCacheRules, $controllerName, $controller->action, $params);
        }
        /////END processing action

        $controller->afterAction($content);

        echo $content;

        $this->log("action $module:$action - finish.");
        return true;
    }

    /**
     * Build the argument list for a controller action, injecting FormRequest
     * instances for any parameter that is type-hinted as a FormRequest subclass.
     *
     * Parameters typed as `FormRequest` subclasses are instantiated via
     * `fromGlobals()` (reading `$_GET`, `$_POST`, and JSON body). All other
     * parameters are filled from the `$routeParams` array in positional order.
     *
     * If a `FormRequest::authorize()` returns false a `FORBIDDEN` exception is
     * thrown before the action runs.
     *
     * @param  object $controller   Controller instance.
     * @param  string $method       Action method name.
     * @param  array  $routeParams  Positional parameters captured from the URL.
     * @return array                Argument list ready for `call_user_func_array()`.
     */
    private function buildActionArgs(object $controller, string $method, array $routeParams): array
    {
        try {
            $rm = new \ReflectionMethod($controller, $method);
        } catch (\ReflectionException $e) {
            return $routeParams;
        }

        $reflParams = $rm->getParameters();
        if (empty($reflParams)) {
            return $routeParams;
        }

        $args     = [];
        $routeIdx = 0;

        foreach ($reflParams as $rp) {
            $type = $rp->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();
                if (is_subclass_of($typeName, FormRequest::class)) {
                    /** @var FormRequest $request */
                    $request = $typeName::fromGlobals();
                    if (!$request->authorize()) {
                        throw new \Taphra\Exceptions\ForbiddenException(
                            'FormRequest::authorize() returned false for ' . $typeName
                        );
                    }
                    $args[] = $request;
                    continue;
                }
            }
            // Regular route param — fill in positional order.
            if (array_key_exists($routeIdx, $routeParams)) {
                $args[] = $routeParams[$routeIdx];
            } elseif ($rp->isOptional()) {
                $args[] = $rp->getDefaultValue();
            } else {
                $args[] = null;
            }
            $routeIdx++;
        }

        return $args;
    }
}
