<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Relay\Relay;

/**
 * PSR-15 middleware pipeline built on top of relay/relay.
 *
 * Usage:
 *   $pipeline = (new MiddlewarePipeline())
 *       ->pipe(new CorsMiddleware())
 *       ->pipe(new JsonBodyMiddleware())
 *       ->pipe(new ActionDispatcherMiddleware());
 *
 *   $response = $pipeline->handle(ServerRequestFactory::fromGlobals());
 */
class MiddlewarePipeline implements RequestHandlerInterface
{
    /** @var MiddlewareInterface[] */
    private $queue = [];

    /**
     * Add a middleware to the end of the pipeline.
     *
     * @param MiddlewareInterface $middleware
     * @return $this
     */
    public function pipe(MiddlewareInterface $middleware): self
    {
        $this->queue[] = $middleware;
        return $this;
    }

    /**
     * Dispatch the request through all registered middleware.
     *
     * {@inheritdoc}
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $relay = new Relay($this->queue);
        return $relay->handle($request);
    }
}
