<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware that integrates Clockwork (itsgoingd/clockwork).
 *
 * Records timeline, log messages, cache events, and request data.
 * Accessible via the Clockwork browser extension or GET /__clockwork/<id>.
 *
 * Install: composer require --dev itsgoingd/clockwork
 *
 * Usage — add after WhoopsMiddleware in the pipeline:
 *   $pipeline->pipe(new \Taphra\Http\ClockworkMiddleware());
 *
 * Degrades gracefully if Clockwork is not installed.
 *
 * ── Registering custom data sources ──────────────────────────────────────────
 *
 * Call ClockworkMiddleware::addDataSource() from a ServiceProvider's boot()
 * to add extra tabs/data to the Clockwork panel. The source must implement
 * \Clockwork\DataSource\DataSourceInterface (extend DataSource for convenience).
 *
 *   ClockworkMiddleware::addDataSource(new RedisClockworkSource($redisClient));
 *
 * Use ClockworkMiddleware::log() for one-off events from anywhere in app code:
 *
 *   ClockworkMiddleware::log('Cache hit: user-42');
 *   ClockworkMiddleware::log('Permission denied', 'warning');
 */
class ClockworkMiddleware implements MiddlewareInterface
{
    /** @var \Clockwork\Clockwork|null */
    private $clockwork = null;

    /**
     * App-registered Clockwork data sources.
     * Added via ClockworkMiddleware::addDataSource() — typically from a ServiceProvider.
     *
     * @var object[]
     */
    private static array $extraSources = [];

    public function __construct()
    {
        if (class_exists(\Clockwork\Clockwork::class)) {
            $this->clockwork = \Clockwork\Clockwork::init();
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->clockwork === null) {
            return $handler->handle($request);
        }

        $cw = $this->clockwork;
        $cw->requestStarted();

        // Built-in data source: PHP memory, version, etc.
        $cw->addDataSource(new \Clockwork\DataSource\PhpDataSource());

        // App-registered data sources (Redis, cache, queue, etc.)
        foreach (self::$extraSources as $source) {
            $cw->addDataSource($source);
        }

        // Serve the Clockwork API endpoint: GET /__clockwork/<id>
        $path = $request->getUri()->getPath();
        if (strpos($path, '/__clockwork/') === 0) {
            $id       = basename($path);
            $response = new \Nyholm\Psr7\Response(200, ['Content-Type' => 'application/json']);
            $response->getBody()->write($cw->getStorage()->find($id)->toJson());
            return $response;
        }

        $response = $handler->handle($request);

        $cw->requestEnded();

        // Wire Taphra query log into Clockwork's database queries tab
        if (class_exists(\Taphra\QueryLog::class)) {
            $cwRequest = $cw->getRequest();
            foreach (\Taphra\QueryLog::all() as $q) {
                $cwRequest->databaseQueries[] = [
                    'query'    => $q['sql'],
                    'bindings' => [],
                    'duration' => $q['duration_ms'],
                    'model'    => 'taphra',
                    'file'     => $q['trace'] ?? null,
                    'line'     => null,
                    'tags'     => [],
                ];
            }
            if (($stats = \Taphra\QueryLog::stats())['count'] > 0) {
                $cwRequest->databaseQueriesCount = $stats['count'];
                $cwRequest->databaseTime         = $stats['total_ms'];
            }
        }

        // Inject Clockwork header so the browser extension can pick up the ID
        $clockworkId = $cw->getRequest()->id;
        return $response->withHeader('X-Clockwork-Id', $clockworkId)
                        ->withHeader('X-Clockwork-Version', \Clockwork\Clockwork::VERSION)
                        ->withHeader('X-Clockwork-Path', '/__clockwork/');
    }

    /**
     * Register a custom Clockwork data source.
     *
     * Call from a ServiceProvider's boot() method. The source is added to every
     * request profile for the lifetime of the worker process.
     *
     * The source must implement \Clockwork\DataSource\DataSourceInterface.
     * Extending \Clockwork\DataSource\DataSource is the easiest way to do this —
     * implement resolve(\Clockwork\Request\Request $request): Request and push
     * data onto the request object (userData, timeline, log entries, etc.).
     *
     * This is a no-op when Clockwork is not installed, so it is safe to call
     * unconditionally in a ServiceProvider.
     *
     * @param object $source Instance implementing DataSourceInterface.
     */
    public static function addDataSource(object $source): void
    {
        self::$extraSources[] = $source;
    }

    /**
     * Log a one-off event to Clockwork from anywhere in app code.
     *
     *   ClockworkMiddleware::log('Cache hit: user-42');
     *   ClockworkMiddleware::log('Slow import finished', 'warning');
     *
     * No-op when Clockwork is not installed.
     */
    public static function log(string $message, string $type = 'debug'): void
    {
        if (!class_exists(\Clockwork\Clockwork::class)) {
            return;
        }
        clock()->log($type, $message);
    }

    /**
     * Clear all registered data sources.
     * Intended for use in test setUp() to prevent cross-test pollution.
     */
    public static function reset(): void
    {
        self::$extraSources = [];
    }
}
