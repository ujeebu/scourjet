<?php
namespace Taphra;

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Front controller — the single entry point that maps URLs to controller actions.
 *
 * On every request the constructor:
 *   1. Works out the route path from the request URI (RoutePath) and rebuilds
 *      `$_GET` without the internal `__Uu__` parameter.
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

    /** @var array<string, true>|null lower-cased names of the public methods the base controller classes declare */
    private static ?array $nonActionNames = null;

    /**
     * Whether a URL may run $method on $controller as an action.
     *
     * Only public, non-static methods that the application's own controller classes declare are actions. The public
     * helpers and hooks of the base classes (Controller, RestController, TaphraObject), and any override of them, are
     * not; neither are names starting with an underscore, magic methods, or methods that carry an MCP attribute (those
     * are reached through the MCP server, never through a URL).
     */
    public static function isDispatchableAction(object $controller, string $method): bool
    {
        if ($method === '' || str_starts_with($method, '_') || !method_exists($controller, $method)) {
            return false;
        }
        if (self::$nonActionNames === null) {
            self::$nonActionNames = [];
            foreach ([Controller::class, RestController::class, TaphraObject::class] as $base) {
                // Protected helpers count too: a subclass that makes one public
                // (overriding redirect() as public, say) does not turn it into an action.
                foreach ((new \ReflectionClass($base))->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_PROTECTED) as $m) {
                    self::$nonActionNames[strtolower($m->getName())] = true;
                }
            }
        }
        if (isset(self::$nonActionNames[strtolower($method)])) {
            return false;
        }
        $ref = new \ReflectionMethod($controller, $method);
        if (!$ref->isPublic() || $ref->isStatic() || $ref->isAbstract()) {
            return false;
        }
        foreach (self::MCP_ATTRIBUTES as $mcpAttribute) {
            // IS_INSTANCEOF also catches attribute classes that extend the MCP ones.
            if (class_exists($mcpAttribute) && $ref->getAttributes($mcpAttribute, \ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return false;
            }
        }
        foreach ($ref->getAttributes() as $attribute) {
            // Same short names from any namespace, even when the class cannot be loaded.
            $name = $attribute->getName();
            if (str_ends_with($name, '\\McpTool') || str_ends_with($name, '\\McpResource') || str_ends_with($name, '\\McpPrompt')) {
                return false;
            }
        }
        return true;
    }

    /**
     * MCP attribute classes. The framework's Taphra\Ai\Mcp copies are thin
     * aliases of the taphra/ai package classes, so one name covers both.
     */
    private const MCP_ATTRIBUTES = [
        'Taphra\\Ai\\Mcp\\McpTool',
        'Taphra\\Ai\\Mcp\\McpResource',
        'Taphra\\Ai\\Mcp\\McpPrompt',
    ];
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

        // Boot the service providers (app.providers and app/Providers/) once
        // per process, before the router and the controllers need them.
        \Taphra\Framework::getInstance()->getContainer();

        // Enable per-request query logging in development mode.
        if (isset($GLOBALS['APP_MODE']) && $GLOBALS['APP_MODE'] === TPHR_DEVELOPMENT) {
            QueryLog::enable();
        }

        \Taphra\Http\SecurityHeadersMiddleware::sendDefaultHeaders();

        // _jwt is set only by JwtMiddleware after it verifies a token; a
        // client-sent ?_jwt= is dropped before anything reads it.
        \Taphra\Auth\JwtMiddleware::reset();

        // The route comes from the request URI (RoutePath), never from a
        // client-supplied __Uu__ that differs from it. $_GET is rebuilt without
        // __Uu__ so controllers see only real query params.
        $url = \Taphra\Http\RoutePath::fromGlobals();
        $GET = $_GET;
        unset($GET['__Uu__']);

        $this->router       = Router::getInstance();
        $this->actionPrefix = Config::get('app.action_prefix');
        $httpMethod         = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        [$controller, $action, $actionArgs] = self::resolveRequest($this->router, $url, $GET, $httpMethod);
        $_GET = $GET;

        if ($controller === '' && $action === '') {
            throw new TaphraException('Page Cannot be Found');
        }

        try {
            self::guardRoute($this->router, $controller, $action, $httpMethod);
        } catch (\Taphra\Exceptions\MethodNotAllowedException $e) {
            if (!headers_sent()) {
                header('Allow: ' . $e->allowHeader());
            }
            throw $e;
        }

        $middleware = $this->router->getLastMatchedMiddleware();
        if ($middleware !== [] && !$this->passesRouteMiddleware($middleware)) {
            return;
        }

        $this->execute($controller, $action, $actionArgs);
    }

    /**
     * Resolve a route path to [controller, action, args], the same way for both
     * entries. The home page uses a declared "/" route when there is one, else
     * app.default_controller and app.default_action.
     *
     * @param  array $GET  Query params; a route target's query string is merged in.
     * @return array{0: string, 1: string, 2: array<int, mixed>}
     */
    public static function resolveRequest(Router $router, string $url, array &$GET, string $httpMethod): array
    {
        $controller = '';
        $action     = '';
        $args       = [];
        $router->resolveRoute($url === '' ? '/' : $url, $GET, $controller, $action, $args, $httpMethod);
        if ($url !== '' || $router->getLastResolution()['matched']) {
            return [(string) $controller, (string) $action, $args ?: []];
        }

        $prefix = (string) Config::get('app.action_prefix');
        return [
            (string) Config::get('app.default_controller'),
            $prefix !== '' ? $prefix . ucfirst((string) Config::get('app.default_action')) : (string) Config::get('app.default_action'),
            [],
        ];
    }

    /**
     * Refuse a request the declared routes do not allow, on both entries.
     *
     * When no declared route matched (the /controller/action convention):
     *   - a URL that declared routes accept for other methods only gets a 405;
     *   - an action that a route binds with middleware is never reached this
     *     way (404), so the convention URL cannot skip that middleware;
     *   - an action that routes bind to some methods only gets a 405 for the
     *     others (a POST-only destroy cannot be run by a GET link);
     *   - GET, HEAD and OPTIONS (the methods CSRF checks skip) never reach an
     *     action that a route binds to POST, PUT, PATCH or DELETE, unless a
     *     route also binds it to that method (an <img> cannot trigger it);
     *   - a themed variant named in the URL (destroy_dark) that no route
     *     binds follows the rules of its base action (destroy).
     *
     * Strict mode (app.routing.strict: true, on in the skeleton) adds:
     *   - POST, PUT, PATCH, DELETE (any unsafe method) reach an action only
     *     through a route of that method section (POST: ...); the convention
     *     URL and all: routes answer them with 405. So every action that
     *     changes state is declared with its verb, and the rule above keeps
     *     GET away from it;
     *   - all: routes follow the GET rule above too.
     *
     * @throws \Taphra\Exceptions\MethodNotAllowedException
     * @throws \Taphra\Exceptions\NotFoundException
     */
    public static function guardRoute(Router $router, string $controller, string $action, string $httpMethod): void
    {
        $method     = strtoupper($httpMethod);
        $resolution = $router->getLastResolution();
        $strict     = self::strictRouting();

        if ($resolution['matched']) {
            // A method section (GET:, POST: ...) names its verb.
            if ($resolution['section'] !== 'ALL' || !$strict) {
                return;
            }
            $binding = $router->routeBinding($controller, $action);
            self::refuseSafeMethodIntoUnsafeAction($binding['methods'], $method);
            self::refuseUnsafeMethodWithoutItsRoute($binding['methods'], $method);
            return;
        }
        if ($resolution['allowed'] !== []) {
            throw new \Taphra\Exceptions\MethodNotAllowedException($resolution['allowed']);
        }
        self::guardBinding($router, $controller, $action, $method);
    }

    /**
     * The binding rules of guardRoute() for a convention URL into
     * controller/action.
     *
     * @throws \Taphra\Exceptions\MethodNotAllowedException
     * @throws \Taphra\Exceptions\NotFoundException
     */
    public static function guardBinding(Router $router, string $controller, string $action, string $httpMethod): void
    {
        $method  = strtoupper($httpMethod);
        $binding = $router->routeBinding($controller, $action);
        // A URL naming a themed variant (destroy_dark) that no route binds
        // gets the rules of its base action (destroy).
        $cut = strrpos($action, '_');
        if ($binding['methods'] === [] && $binding['middleware'] === [] && $cut !== false && $cut > 0) {
            $binding = $router->routeBinding($controller, substr($action, 0, $cut));
        }
        if ($binding['middleware'] !== []) {
            throw new \Taphra\Exceptions\NotFoundException('Page Cannot be Found');
        }
        $methods = $binding['methods'];
        self::refuseSafeMethodIntoUnsafeAction($methods, $method);
        if (self::strictRouting()) {
            self::refuseUnsafeMethodWithoutItsRoute($methods, $method);
        }
        if ($methods === [] || in_array('ALL', $methods, true)) {
            return;
        }
        if (in_array($method, $methods, true) || ($method === 'HEAD' && in_array('GET', $methods, true))) {
            return;
        }
        throw new \Taphra\Exceptions\MethodNotAllowedException(self::declaredMethods($methods));
    }

    /** app.routing.strict: see guardRoute(). */
    public static function strictRouting(): bool
    {
        $routing = Config::get('app.routing', []);
        return is_array($routing) && filter_var($routing['strict'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** @param list<string> $bound */
    private static function refuseSafeMethodIntoUnsafeAction(array $bound, string $method): void
    {
        if (!in_array($method, self::SAFE_METHODS, true)) {
            return;
        }
        $unsafe = array_diff($bound, ['ALL', 'GET', 'HEAD', 'OPTIONS']);
        if ($unsafe === []) {
            return;
        }
        if (in_array($method, $bound, true) || ($method === 'HEAD' && in_array('GET', $bound, true))) {
            return;
        }
        throw new \Taphra\Exceptions\MethodNotAllowedException(self::declaredMethods($bound));
    }

    /** @param list<string> $bound */
    private static function refuseUnsafeMethodWithoutItsRoute(array $bound, string $method): void
    {
        if (in_array($method, self::SAFE_METHODS, true)) {
            return;
        }
        // Reached here through the convention URL or an all: route, not a
        // route of this method's section.
        $allowed = self::declaredMethods($bound);
        throw new \Taphra\Exceptions\MethodNotAllowedException($allowed !== [] ? $allowed : ['GET', 'HEAD']);
    }

    /**
     * @param  list<string> $bound
     * @return list<string>
     */
    private static function declaredMethods(array $bound): array
    {
        $methods = array_values(array_diff($bound, ['ALL']));
        return $methods !== [] ? $methods : ['GET', 'HEAD'];
    }

    /**
     * Run a route's middleware (from a route group or addRoute()) as a gate on
     * this entry: when the request reaches the end of the middleware chain the
     * action runs as usual; when a middleware answers itself (a 401, a 429 ...)
     * that response is sent and the action does not run.
     *
     * Middleware here can block a request or let it through, and the headers
     * it adds to the response are sent with the action's output; to change
     * the action's body or status, use the PSR-15 entry
     * (ActionDispatcherMiddleware).
     *
     * @param list<string|\Psr\Http\Server\MiddlewareInterface> $middleware
     */
    private function passesRouteMiddleware(array $middleware): bool
    {
        $factory  = new \Nyholm\Psr7\Factory\Psr17Factory();
        $pipeline = new \Taphra\Http\MiddlewarePipeline();
        foreach ($middleware as $m) {
            $pipeline->pipe(is_string($m) ? new $m() : $m);
        }
        $gate = new class ($factory) implements \Psr\Http\Server\MiddlewareInterface {
            public bool $passed = false;
            /** Keep the factory used to build the placeholder response. */
            public function __construct(private \Nyholm\Psr7\Factory\Psr17Factory $factory) {}
            /** Reached only when every route middleware passed the request on: record that and return a placeholder 200. */
            public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface
            {
                $this->passed = true;
                return $this->factory->createResponse(200);
            }
        };
        $pipeline->pipe($gate);

        $response = $pipeline->handle(\Taphra\Http\ServerRequestFactory::fromGlobals());
        if ($gate->passed) {
            // Headers the middleware added on the way out (a locale cookie,
            // rate-limit headers ...) go out with the action's response; the
            // action can still replace them.
            if (!headers_sent()) {
                foreach ($response->getHeaders() as $name => $values) {
                    $isCookie = strcasecmp((string) $name, 'Set-Cookie') === 0;
                    foreach ($values as $i => $value) {
                        header($name . ': ' . $value, !$isCookie && $i === 0);
                    }
                }
            }
            return true;
        }

        if (!headers_sent()) {
            http_response_code($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                header($name . ': ' . implode(', ', $values));
            }
        }
        echo (string) $response->getBody();
        return false;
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
                // a namespace (e.g. the test fixture app).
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
        // Cached output is shared by every visitor, so it is used only for an
        // anonymous GET (see actionCacheApplies()), keyed on the route args,
        // the whole query string, the host, the theme and the request headers
        // the output may depend on (see actionCacheKey()).
        $cache            = null;
        $actionCacheRules = null;
        $cacheKeyParams   = null;
        if (Cache::hasCacheConfig() && self::actionCacheApplies()) {
            $cache = \Taphra\Framework::getInstance()->getCache();
            $rules = $cache->getActionCacheRules($controllerName, $action);
            if ($rules->isActive()) {
                $actionCacheRules = $rules;
                $cacheKeyParams   = self::actionCacheKey($params, $theme);
            }
        }

        if ($actionCacheRules !== null) {
            $cached = $cache->getCachedAction($controllerName, $controller->action, $cacheKeyParams);

            // An entry holds the body with the status and the headers that
            // say how to read it (Content-Type, CSP...): JSON that echoes a
            // query value must never come back as text/html. A miss (false)
            // or an entry with the body only (written by an earlier version)
            // is not used; the action runs and replaces it.
            if (self::isCachedResponse($cached)) {
                self::replayCachedResponse($cached);
                ob_start();
                echo $cached['body'];
                ob_end_flush();
                $this->log("action $module:$action [cached] - finish.");
                return true;
            }
        }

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

        if ($themedAction && self::isDispatchableAction($controller, $themedActionName)) {
            $method = $themedActionName;
        } elseif (self::isDispatchableAction($controller, $actionName)) {
            $method = $actionName;
        } else {
            throw new TaphraException(
                "Action '{$actionName}' not found in controller '{$controllerName}'."
            );
        }

        /////START processing action
        ob_start();
        $level = ob_get_level();
        try {
            $args        = $this->buildActionArgs($controller, $method, $params);
            $returnValue = call_user_func_array([$controller, $method], $args);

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
        } catch (\Throwable $e) {
            // Drop this action's partial output (and any buffer it opened), so
            // the error page or response starts clean.
            while (ob_get_level() >= $level) {
                ob_end_clean();
            }
            throw $e;
        }

        $content = ob_get_contents();
        ob_end_clean();

        $controller->afterRender($content);

        // Store the output when the action has cache rules, unless the
        // response is personal (it started a session or sets a cookie) or
        // not a plain 200.
        if ($actionCacheRules !== null && $cache !== null && self::responseIsShareable()) {
            $cache->cacheAction(self::cachedResponse((string) $content), $actionCacheRules, $controllerName, $controller->action, $cacheKeyParams);
        }
        /////END processing action

        $controller->afterAction($content);

        echo $content;

        $this->log("action $module:$action - finish.");
        return true;
    }

    /**
     * Whether this request may read or fill the shared action cache: GET only,
     * and only for a visitor with no session, remember-me cookie or
     * Authorization header (their pages can hold personal data and a CSRF
     * token).
     */
    public static function actionCacheApplies(): bool
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return false;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            return false;
        }
        $sessionName = session_name();
        if (is_string($sessionName) && isset($_COOKIE[$sessionName])) {
            return false;
        }
        if (isset($_COOKIE['_tphr_remember']) || !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            return false;
        }
        return true;
    }

    /**
     * Request headers an action may answer differently to (content
     * negotiation, htmx partials, ajax layouts, the language): each value is
     * part of the cache key, like a Vary header.
     */
    private const CACHE_KEY_HEADERS = [
        'HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_HX_REQUEST', 'HTTP_HX_TARGET', 'HTTP_X_REQUESTED_WITH',
    ];

    /**
     * The cache key parts of an action's output: route args, the full query
     * string (sorted), the host, the theme and the request headers in
     * CACHE_KEY_HEADERS.
     *
     * @param  array<int, mixed> $params
     * @return array<string, mixed>
     */
    public static function actionCacheKey(array $params, string $theme = ''): array
    {
        $query = $_GET;
        unset($query['__Uu__']);
        self::sortRecursive($query);
        $headers = [];
        foreach (self::CACHE_KEY_HEADERS as $header) {
            $headers[$header] = is_string($_SERVER[$header] ?? null) ? $_SERVER[$header] : '';
        }
        return [
            'args'    => array_values($params),
            'query'   => $query,
            'host'    => strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')),
            'theme'   => $theme,
            'headers' => $headers,
        ];
    }

    /**
     * Response headers stored with a cached action output and sent again on
     * a hit (lower case): how to read the body and the security policies
     * that apply to it. Per-request headers (X-Request-Id, Date) are not.
     */
    private const CACHED_RESPONSE_HEADERS = [
        'content-type', 'content-language', 'content-disposition',
        'content-security-policy', 'content-security-policy-report-only',
        'x-content-type-options', 'x-frame-options', 'referrer-policy', 'permissions-policy',
        'cross-origin-opener-policy', 'cross-origin-embedder-policy', 'cross-origin-resource-policy',
        'vary', 'link',
    ];

    /**
     * What the action cache stores for an output: the body, the status and
     * the headers in CACHED_RESPONSE_HEADERS (and htmx's HX-*) that the
     * action set, through header() or RestController.
     *
     * @return array{body: string, status: int, headers: list<array{0: string, 1: string}>}
     */
    private static function cachedResponse(string $body): array
    {
        $lines = headers_list();
        if (class_exists(RestController::class, false)) {
            foreach (RestController::pendingHeaders() as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }
        }
        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name  = trim(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1));
            $lower = strtolower($name);
            if (in_array($lower, self::CACHED_RESPONSE_HEADERS, true) || str_starts_with($lower, 'hx-')) {
                // The same header from headers_list() and RestController once.
                $headers[$lower . ':' . $value] = [$name, $value];
            }
        }
        $status = http_response_code();
        return ['body' => $body, 'status' => is_int($status) ? $status : 200, 'headers' => array_values($headers)];
    }

    /**
     * Whether a cache entry is a whole response (see cachedResponse()).
     *
     * @phpstan-assert-if-true array{body: string, status: int, headers: list<array{0: string, 1: string}>} $cached
     */
    private static function isCachedResponse(mixed $cached): bool
    {
        if (!is_array($cached) || !is_string($cached['body'] ?? null) || !is_int($cached['status'] ?? null)
            || !is_array($cached['headers'] ?? null)) {
            return false;
        }
        foreach ($cached['headers'] as $header) {
            if (!is_array($header) || !is_string($header[0] ?? null) || !is_string($header[1] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Send the status and headers of a cached output, the way the action
     * did: header() for the web server and RestController's collector for
     * the PSR-15 pipeline (which also works in the CLI).
     *
     * @param array{body: string, status: int, headers: list<array{0: string, 1: string}>} $cached
     */
    private static function replayCachedResponse(array $cached): void
    {
        http_response_code($cached['status']);
        $sent = [];
        foreach ($cached['headers'] as [$name, $value]) {
            $lower = strtolower($name);
            if (isset($sent[$lower])) {
                // A repeated header (two Link lines) is added, not replaced.
                header($name . ': ' . $value, false);
                continue;
            }
            $sent[$lower] = true;
            RestController::emitHeader($name, $value);
        }
    }

    /** A response that may be stored for everyone: 200, no session started, no cookie set. */
    private static function responseIsShareable(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return false;
        }
        $status = http_response_code();
        if ($status !== false && $status !== 200) {
            return false;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'set-cookie:') === 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * Sort an array by key in place, nested arrays included, so the same query
     * parameters in a different order give the same cache key.
     */
    private static function sortRecursive(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (is_array($item)) {
                self::sortRecursive($item);
            }
        }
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
