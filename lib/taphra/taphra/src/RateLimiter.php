<?php
namespace Taphra;

use Taphra\Cache\AbstractCacher;
use Taphra\Cache\FileCacher;
use Taphra\Cache\RedisCacher;

/**
 * Rate limiter service.
 *
 * Auto-selects the best caching backend: Redis when configured, FileCacher
 * otherwise. Wraps the cacher in a simple hit-counting algorithm with a
 * sliding-window TTL.
 *
 * This service is a thin convenience layer on top of AbstractCacher. The
 * Http\RateLimitMiddleware accepts any AbstractCacher directly; use
 * RateLimiter::cacher() to obtain the right backend for it:
 *
 *   $cacher   = RateLimiter::cacher();
 *   $pipeline = (new MiddlewarePipeline())
 *       ->pipe(new RateLimitMiddleware($cacher, 60, 60))
 *       ->pipe(new ActionDispatcherMiddleware());
 *
 * Or use the standalone check() / hit() API:
 *   $limiter = RateLimiter::make('api', 100, 3600); // 100 req/hour per key
 *   if ($limiter->tooManyAttempts($ip)) {
 *       // respond with 429 …
 *   }
 *   $limiter->hit($ip);
 */
class RateLimiter
{
    /** @var AbstractCacher */
    private $cacher;

    /** @var string Namespace prefix */
    private $prefix;

    /** @var int Maximum allowed hits in window */
    private $maxAttempts;

    /** @var int Window length in seconds */
    private $decaySeconds;

    private function __construct(AbstractCacher $cacher, string $prefix, int $maxAttempts, int $decaySeconds)
    {
        $this->cacher       = $cacher;
        $this->prefix       = $prefix;
        $this->maxAttempts  = $maxAttempts;
        $this->decaySeconds = $decaySeconds;
    }

    /**
     * Create a RateLimiter with the best available backend.
     *
     * @param string $prefix       Logical name for this limit (e.g. 'api', 'login')
     * @param int    $maxAttempts  Maximum hits before throttling
     * @param int    $decaySeconds Window length in seconds
     */
    public static function make(string $prefix = 'default', int $maxAttempts = 60, int $decaySeconds = 60): self
    {
        return new self(self::cacher(), $prefix, $maxAttempts, $decaySeconds);
    }

    /**
     * Return a cacher instance, preferring Redis when configured.
     *
     * @return AbstractCacher
     */
    public static function cacher(): AbstractCacher
    {
        $backend = Config::get('app.cache.type', 'file');

        if ($backend === 'redis') {
            try {
                return RedisCacher::getInstance();
            } catch (\Exception $e) {
                // Fall through to FileCacher
            }
        }

        return FileCacher::getInstance();
    }

    /**
     * Check if the given key has exceeded the rate limit.
     *
     * @param string $key  Usually an IP address, user ID, or API key
     */
    public function tooManyAttempts(string $key): bool
    {
        $found = false;
        $count = (int) $this->cacher->read($this->cacheKey($key), $found);
        return $found && $count >= $this->maxAttempts;
    }

    /**
     * Record a hit for the given key. On the first hit the TTL window starts.
     *
     * @param string $key
     * @return int  New hit count
     */
    public function hit(string $key): int
    {
        $cacheKey = $this->cacheKey($key);
        $found    = false;
        $count    = (int) $this->cacher->read($cacheKey, $found);
        $newCount = $count + 1;
        // Pass TTL only on first hit to start the window; 0 = keep existing TTL
        $this->cacher->write($cacheKey, $newCount, $found ? 0 : $this->decaySeconds);
        return $newCount;
    }

    /**
     * Reset the hit counter for the given key.
     */
    public function clear(string $key): void
    {
        $this->cacher->delete($this->cacheKey($key));
    }

    /**
     * Remaining attempts before throttling (may be negative if already over).
     */
    public function remaining(string $key): int
    {
        $found = false;
        $count = (int) $this->cacher->read($this->cacheKey($key), $found);
        return max(0, $this->maxAttempts - $count);
    }

    private function cacheKey(string $key): string
    {
        return 'ratelimiter_' . $this->prefix . '_' . md5($key);
    }
}
