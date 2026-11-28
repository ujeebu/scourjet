<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Cache\AbstractCacher;

/**
 * Token-bucket rate limiting based on the client's IP address.
 *
 * Uses a Taphra AbstractCacher (file, Redis, APCu, …) to track hit counts.
 * Requests exceeding $maxRequests within a $windowSeconds window receive
 * a 429 Too Many Requests response with a Retry-After header.
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    /** @var AbstractCacher */
    private $cache;
    /** @var int */
    private $maxRequests;
    /** @var int */
    private $windowSeconds;

    public function __construct(AbstractCacher $cache, int $maxRequests = 60, int $windowSeconds = 60)
    {
        $this->cache         = $cache;
        $this->maxRequests   = $maxRequests;
        $this->windowSeconds = $windowSeconds;
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $serverParams = $request->getServerParams();
        $ip           = $serverParams['REMOTE_ADDR'] ?? '0.0.0.0';
        $key          = 'ratelimit_' . md5($ip);

        $found = false;
        $count = (int) $this->cache->read($key, $found);

        if ($found && $count >= $this->maxRequests) {
            $factory = new Psr17Factory();
            return $factory->createResponse(429)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Retry-After', (string) $this->windowSeconds)
                ->withBody($factory->createStream(json_encode([
                    'error'   => 'Too Many Requests',
                    'message' => "Rate limit of {$this->maxRequests} requests per {$this->windowSeconds}s exceeded.",
                ])));
        }

        // Increment counter; start TTL only on first hit
        $this->cache->write($key, $count + 1, $found ? 0 : $this->windowSeconds);

        return $handler->handle($request);
    }
}
