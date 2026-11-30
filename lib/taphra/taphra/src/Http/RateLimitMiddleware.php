<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Cache\AbstractCacher;
use Taphra\RateLimiter;

/**
 * Fixed-window rate limiting per client IP (Request::clientIP(): REMOTE_ADDR,
 * or X-Forwarded-For behind app.trusted_proxies), or per a key you give.
 *
 * Uses a Taphra AbstractCacher (file, Redis, APCu, ...) to track hit counts
 * through RateLimiter. Requests exceeding $maxRequests within a
 * $windowSeconds window receive a 429 Too Many Requests response with a
 * Retry-After header giving the seconds until the window ends; the count
 * starts again after that.
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    /** @var AbstractCacher */
    private $cache;
    /** @var int */
    private $maxRequests;
    /** @var int */
    private $windowSeconds;

    /** @var (callable(ServerRequestInterface): string)|null */
    private $keyResolver;

    /**
     * @param callable|null $key  fn(ServerRequestInterface): string, the client a
     *                            request counts for. Default: the client IP, read
     *                            from X-Forwarded-For only behind
     *                            app.trusted_proxies (Request::clientIP()).
     */
    public function __construct(AbstractCacher $cache, int $maxRequests = 60, int $windowSeconds = 60, ?callable $key = null)
    {
        $this->cache         = $cache;
        $this->maxRequests   = $maxRequests;
        $this->windowSeconds = $windowSeconds;
        $this->keyResolver   = $key;
    }

    /**
     * Count the request for its client and pass it on, or answer 429 (JSON,
     * with Retry-After in seconds) once the client is over the limit for the
     * current window. A blocked request does not reach the inner handler.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        // Behind a proxy REMOTE_ADDR is the proxy: every client would share
        // one limit. clientIP() reads the real client from trusted proxies.
        $ip = $this->keyResolver !== null
            ? (string) ($this->keyResolver)($request)
            : \Taphra\Request::clientIP($request->getServerParams());
        $limiter = RateLimiter::using($this->cache, 'http', $this->maxRequests, $this->windowSeconds);

        // Count and check in one atomic step (parallel requests cannot all
        // slip through between a check and a hit).
        if (!$limiter->attempt($ip)) {
            $factory = new Psr17Factory();
            return $factory->createResponse(429)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Retry-After', (string) max(1, $limiter->availableIn($ip)))
                ->withBody($factory->createStream(json_encode([
                    'error'   => 'Too Many Requests',
                    'message' => "Rate limit of {$this->maxRequests} requests per {$this->windowSeconds}s exceeded.",
                ])));
        }

        return $handler->handle($request);
    }
}
