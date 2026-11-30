<?php
namespace Taphra;

use Taphra\Cache\AbstractCacher;
use Taphra\Cache\FileCacher;
use Taphra\Cache\RedisCacher;

/**
 * Rate limiter service.
 *
 * Auto-selects the best caching backend: Redis when configured, FileCacher
 * otherwise. Counts hits per key in a fixed window: the first hit opens a
 * window of $decaySeconds, and the count starts again once it has passed.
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
 * Or use it directly; attempt() counts and checks in one atomic step:
 *   $limiter = RateLimiter::make('api', 100, 3600); // 100 req/hour per key
 *   if (!$limiter->attempt($ip)) {
 *       // respond with 429 …
 *   }
 *
 * tooManyAttempts() then hit() also works, but parallel requests can all
 * pass the check before any of them counts.
 */
class RateLimiter implements AttemptLimiterInterface
{
    /** @var AbstractCacher */
    private $cacher;

    /** @var string Namespace prefix */
    private $prefix;

    /** @var int Maximum allowed hits in window */
    private $maxAttempts;

    /** @var int Window length in seconds */
    private $decaySeconds;

    /**
     * Private: build instances with make() (picks the cache backend) or using().
     */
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
     * Build a limiter on a given cacher (for example the one passed to
     * RateLimitMiddleware), instead of the auto-selected backend.
     *
     * @param AbstractCacher $cacher       Backend that stores the counters
     * @param string         $prefix       Logical name for this limit
     * @param int            $maxAttempts  Maximum hits per window
     * @param int            $decaySeconds Window length in seconds
     */
    public static function using(AbstractCacher $cacher, string $prefix = 'default', int $maxAttempts = 60, int $decaySeconds = 60): self
    {
        return new self($cacher, $prefix, $maxAttempts, $decaySeconds);
    }

    /**
     * Check if the given key has exceeded the rate limit in the current window.
     *
     * @param string $key  Usually an IP address, user ID, or API key
     */
    public function tooManyAttempts(string $key): bool
    {
        return $this->window($key)['count'] >= $this->maxAttempts;
    }

    /**
     * Record a hit for the given key. The first hit of a window starts it;
     * once the window has passed, the count starts again from 1.
     *
     * One atomic increment on FileCacher (file lock) and RedisCacher (INCR),
     * so parallel requests never count the same hit twice; see
     * AbstractCacher::increment() for other backends.
     *
     * @param string $key
     * @return int  New hit count
     */
    public function hit(string $key): int
    {
        return $this->cacher->increment($this->cacheKey($key), max(1, $this->decaySeconds))['count'];
    }

    /**
     * Count one attempt and say whether it is within the limit, in one step.
     * Prefer it to tooManyAttempts() followed by hit(): between those two
     * calls parallel requests all see the old count and all get through.
     *
     *   if (!$limiter->attempt($ip)) {
     *       // respond with 429
     *   }
     */
    public function attempt(string $key): bool
    {
        return $this->hit($key) <= $this->maxAttempts;
    }

    /**
     * Reset the hit counter for the given key.
     */
    public function clear(string $key): void
    {
        $this->cacher->forgetCounter($this->cacheKey($key));
    }

    /**
     * Remaining attempts in the current window (never negative).
     */
    public function remaining(string $key): int
    {
        return max(0, $this->maxAttempts - $this->window($key)['count']);
    }

    /**
     * Seconds until the current window ends and the count resets (0 when no
     * window is open).
     */
    public function availableIn(string $key): int
    {
        $window = $this->window($key);
        return $window['count'] > 0 ? max(0, $window['reset'] - time()) : 0;
    }

    /**
     * The open window for $key as ['count' => int, 'reset' => unix time]. An
     * expired window, a missing entry or an entry in the old format (a bare
     * count, written without expiry by earlier versions) gives a fresh one.
     *
     * @return array{count: int, reset: int}
     */
    private function window(string $key): array
    {
        return $this->cacher->counter($this->cacheKey($key))
            ?? ['count' => 0, 'reset' => time() + max(1, $this->decaySeconds)];
    }

    /**
     * Cache key for one limited key under this limiter's prefix. The key is
     * md5-hashed so IPs, emails and other raw input are safe as cache keys.
     */
    private function cacheKey(string $key): string
    {
        return 'ratelimiter_' . $this->prefix . '_' . md5($key);
    }
}
