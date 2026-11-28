<?php
namespace Taphra\Auth;

/**
 * PSR-16 adapter over Taphra\Cache\Cache.
 *
 * Used automatically by Services::cache() when no explicit PSR-16 driver has
 * been configured. This is the zero-config path for apps running inside the
 * Taphra framework. Standalone usage requires calling Auth::setCacheDriver()
 * with any PSR-16 implementation.
 */
class TaphraCacheAdapter implements \Psr\SimpleCache\CacheInterface
{
    private function store(): \Taphra\Cache\Cache
    {
        return \Taphra\Cache\Cache::getInstance();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->store()->read($key);
        return $value === false ? $default : $value;
    }

    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        $seconds = $ttl instanceof \DateInterval
            ? (int) \DateTime::createFromFormat('U', '0')->add($ttl)->format('U')
            : (int) ($ttl ?? 0);
        $this->store()->write($key, $value, $seconds);
        return true;
    }

    public function delete(string $key): bool
    {
        $this->store()->delete($key);
        return true;
    }

    public function clear(): bool
    {
        $this->store()->clear();
        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
        return true;
    }

    public function has(string $key): bool
    {
        return $this->store()->read($key) !== false;
    }
}
