<?php
namespace Taphra;

/**
 * Counts attempts per key and says when the limit is reached.
 * RateLimiter implements it; any other store can too.
 */
interface AttemptLimiterInterface
{
    /** True when $key has used up its attempts for now. */
    public function tooManyAttempts(string $key): bool;

    /** Count one attempt for $key and return the new count. */
    public function hit(string $key): int;

    /** Forget the attempts of $key. */
    public function clear(string $key): void;
}
