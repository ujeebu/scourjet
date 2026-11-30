<?php
namespace Taphra\Cache;

/**
 * A cache that can store a value only when its key is free, in one atomic
 * step: of two requests that add() the same key at the same time, at most one
 * gets true. Use it to claim something once (a one-time code, a webhook event
 * id), where a get() then set() lets two parallel requests both pass.
 *
 * The framework's cachers (FileCacher, RedisCacher, MemcacheCacher,
 * APCCacher) and the PSR-16 adapter Auth uses (Auth\TaphraCacheAdapter)
 * implement it. A plain PSR-16 cache does not: code that claims through one
 * falls back to get() then set(), which is not atomic.
 */
interface AddIfAbsentInterface
{
    /**
     * Store $value under $key unless the key already holds a live value.
     *
     * @param int $ttl Seconds until the value expires; 0 means no expiry.
     * @return bool    true when this call stored the value, false when the key was taken.
     * @throws \Throwable When the cache cannot be reached: the claim was not made.
     */
    public function add(string $key, mixed $value, int $ttl = 0): bool;
}
