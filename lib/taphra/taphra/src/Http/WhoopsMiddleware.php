<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Whoops\Run;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Handler\JsonResponseHandler;

/**
 * PSR-15 middleware that installs Whoops as the error handler.
 *
 * In dev mode:   pretty HTML error page with debug panels.
 * In production: delegates to the next handler (Whoops not activated).
 *
 * Usage — add to the middleware pipeline in app/Static/indexcommon.php:
 *
 *   $pipeline->pipe(new \Taphra\Http\WhoopsMiddleware($appMode));
 *
 * The middleware must be the FIRST entry in the pipeline.
 *
 * ── Registering custom panels ────────────────────────────────────────────────
 *
 * Call WhoopsMiddleware::addPanel() from a ServiceProvider's boot() to inject
 * extra data tables into the Whoops error page.
 *
 * The callback is evaluated lazily — only when an exception is actually thrown
 * — so it is safe to capture service references without worrying about cost on
 * successful requests.
 *
 *   WhoopsMiddleware::addPanel('Redis Commands', function () use ($redis) {
 *       return array_map(
 *           fn($c) => $c['duration_ms'] . ' ms',
 *           $redis->getCommandLog()
 *       );
 *   });
 */
class WhoopsMiddleware implements MiddlewareInterface
{
    /** @var bool */
    private $devMode;

    /**
     * App-registered Whoops data table callbacks.
     * Added via WhoopsMiddleware::addPanel() — typically from a ServiceProvider.
     *
     * @var array<array{string, callable}>
     */
    private static array $panels = [];

    /** With $devMode false the middleware only passes requests on. */
    public function __construct(bool $devMode = true)
    {
        $this->devMode = $devMode;
    }

    /**
     * In dev mode, run the rest of the pipeline under Whoops and turn an
     * uncaught exception into a Whoops page (JSON when Accept asks for it)
     * with the exception's HTTP status. Secrets are masked in the page.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->devMode) {
            return $handler->handle($request);
        }

        $whoops = new Run();
        $whoops->allowQuit(false);
        $whoops->writeToOutput(false);

        $acceptHeader = $request->getHeaderLine('Accept');
        $wantsJson    = strpos($acceptHeader, 'application/json') !== false;

        if ($wantsJson) {
            $whoops->pushHandler(new JsonResponseHandler());
        } else {
            $pageHandler = new PrettyPageHandler();
            $pageHandler->setApplicationPaths([
                defined('APP_PATH')  ? APP_PATH  : '',
                defined('TPHR_PATH')   ? TPHR_PATH   : '',
            ]);

            $this->addDataPanels($pageHandler, $request);
            \Taphra\PrettyErrorsHandler::hideSecrets($pageHandler);
            $whoops->pushHandler($pageHandler);
        }

        $whoops->register();

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $e) {
            $whoops->unregister();
            $html   = $whoops->handleException($e);
            // HttpException codes, and 404 for Taphra\Db\RecordNotFoundException.
            $status = \Taphra\ErrorHandling::httpStatusFor($e);

            /** @var \Psr\Http\Message\ResponseFactoryInterface|\Nyholm\Psr7\Response $response */
            $response = new \Nyholm\Psr7\Response(
                $status,
                ['Content-Type' => $wantsJson ? 'application/json' : 'text/html; charset=UTF-8'],
                $html
            );

            return $response;
        }

        $whoops->unregister();

        return $response;
    }

    /**
     * Replace the values of secret-looking keys (password, secret, key, token,
     * salt, authorization, cookie ...) with "***", at any depth.
     *
     * @param  array<mixed> $values
     * @return array<mixed>
     */
    public static function maskSecrets(array $values): array
    {
        foreach ($values as $key => $value) {
            if (preg_match('/pass|pwd|secret|key|token|auth|cookie|session|credential|dsn|private|salt|signature/i', (string) $key) === 1) {
                $values[$key] = '***';
            } elseif (is_array($value)) {
                $values[$key] = self::maskSecrets($value);
            }
        }
        return $values;
    }

    /**
     * Register a custom panel for the Whoops error page.
     *
     * Call from a ServiceProvider's boot() method. The callback is invoked
     * lazily — only when an exception is rendered — and must return a
     * flat associative array of ['label' => 'value'] pairs.
     *
     * @param string   $name     Panel title shown in the Whoops sidebar.
     * @param callable $callback Returns ['label' => 'value'] when called.
     */
    public static function addPanel(string $name, callable $callback): void
    {
        self::$panels[] = [$name, $callback];
    }

    /**
     * Clear all registered panels.
     * Intended for use in test setUp() to prevent cross-test pollution.
     */
    public static function reset(): void
    {
        self::$panels = [];
    }

    /**
     * Add the debug tables to the error page: request (headers masked), app
     * config (masked), routes.yml, SQL queries, PHP environment and the app's
     * panels. The request, config, routes and PHP tables are filled now,
     * before the request is handled; the SQL tables and the app's panels are
     * filled when an error page renders, so they include the request's queries.
     */
    private function addDataPanels(PrettyPageHandler $handler, ServerRequestInterface $request): void
    {
        // Request panel
        $handler->addDataTable('Request', [
            'Method'  => $request->getMethod(),
            'URI'     => (string) $request->getUri(),
            'Headers' => array_map(fn($v) => is_array($v) ? implode(', ', $v) : $v, self::maskSecrets(array_change_key_case($request->getHeaders()))),
            'Body'    => (string) $request->getBody(),
        ]);

        // Config panel
        if (class_exists(\Taphra\Config::class)) {
            try {
                $config = \Taphra\Config::get('app');
                if (is_array($config)) {
                    $handler->addDataTable('App Config', self::maskSecrets($config));
                }
            } catch (\Throwable $e) {
                // silently skip
            }
        }

        // Routes panel
        if (defined('APP_CONFIG_PATH')) {
            $routesFile = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'routes.yml';
            if (file_exists($routesFile)) {
                try {
                    $routes = \Symfony\Component\Yaml\Yaml::parseFile($routesFile);
                    if (is_array($routes)) {
                        $flat = [];
                        foreach ($routes as $pattern => $target) {
                            $flat[$pattern] = is_string($target) ? $target : json_encode($target);
                        }
                        $handler->addDataTable('Registered Routes', $flat);
                    }
                } catch (\Throwable $e) {
                    // silently skip
                }
            }
        }

        // SQL queries panels (QueryLog is active in dev mode only). Read when
        // the error page is built, so they show the failing request's queries.
        if (class_exists(\Taphra\QueryLog::class)) {
            $handler->addDataTableCallback('SQL Queries', static function (): array {
                $queryRows = [];
                foreach (\Taphra\QueryLog::all() as $i => $q) {
                    $label             = '#' . ($i + 1) . ' (' . $q['duration_ms'] . ' ms)';
                    $queryRows[$label] = $q['sql'];
                }
                return $queryRows;
            });
            $handler->addDataTableCallback('Query Stats', static function (): array {
                if (\Taphra\QueryLog::count() === 0) {
                    return [];
                }
                $stats = \Taphra\QueryLog::stats();
                $n1    = \Taphra\QueryLog::detectNPlusOne();
                return [
                    'Total queries'  => $stats['count'],
                    'Total time'     => $stats['total_ms'] . ' ms',
                    'Slowest query'  => $stats['max_ms'] . ' ms',
                    'Slow (>100 ms)' => $stats['slow_count'],
                    'N+1 patterns'   => $n1 ? count($n1) . ' detected' : 'none',
                ];
            });
        }

        // PHP info
        $handler->addDataTable('PHP Environment', [
            'PHP Version'   => PHP_VERSION,
            'SAPI'          => PHP_SAPI,
            'Memory limit'  => ini_get('memory_limit'),
            'Max exec time' => ini_get('max_execution_time') . 's',
            'APP_MODE'      => defined('DEFAULT_MODE') ? DEFAULT_MODE : 'unknown',
            'APP_HANDLE'    => defined('APP_HANDLE') ? APP_HANDLE : 'unknown',
        ]);

        // App-registered panels (Redis, cache, queue, etc.)
        foreach (self::$panels as [$name, $callback]) {
            $handler->addDataTableCallback($name, $callback);
        }
    }
}
