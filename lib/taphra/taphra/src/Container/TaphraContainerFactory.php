<?php
namespace Taphra\Container;

/**
 * Builds a pre-wired Container with all core Taphra services registered.
 *
 * Separated from the Container class so that taphra/container remains
 * framework-agnostic (no dependency on loggers, caches, routers, etc.).
 * This factory lives in taphra/taphra core where those classes are available.
 */
class TaphraContainerFactory
{
    /**
     * Build a container with the core services bound: logger (also as
     * LoggerInterface), cache, router, config (the Config class name, for static
     * calls), request and pipeline. Each service is built on its first get() and
     * then reused. Also gives DataStore its own file logger.
     */
    public static function create(): Container
    {
        $c = new Container();

        // PSR-3 logger
        $c->bind('logger', function () {
            return new \Taphra\Logger\Psr3FileLogger('app');
        });
        $c->bind(\Psr\Log\LoggerInterface::class, function ($c) {
            return $c->get('logger');
        });

        // DataStore PSR-3 logger — wired once at container creation
        \Taphra\DataStore::setLogger(new \Taphra\Logger\Psr3FileLogger('app'));

        // Core Taphra singletons wrapped as services
        $c->bind('cache', function () {
            return \Taphra\Cache\Cache::getInstance();
        });
        $c->bind('router', function () {
            return \Taphra\Router::getInstance();
        });
        $c->bind('config', function () {
            return \Taphra\Config::class;
        });

        // HTTP layer
        $c->bind('request', function () {
            return \Taphra\Http\ServerRequestFactory::fromGlobals();
        });
        $c->bind('pipeline', function ($c) {
            return (new \Taphra\Http\MiddlewarePipeline())
                ->pipe(new \Taphra\Http\JsonBodyMiddleware())
                ->pipe(new \Taphra\Http\ActionDispatcherMiddleware());
        });

        return $c;
    }
}
