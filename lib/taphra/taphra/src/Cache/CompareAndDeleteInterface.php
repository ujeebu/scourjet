<?php
namespace Taphra\Cache;

/**
 * A cache that can delete a key only while it still holds a given value, in
 * one atomic step. Use it to release a claim made with
 * AddIfAbsentInterface::add() without ever deleting a newer claim: when the
 * old claim has expired and someone else added the key meanwhile, the value
 * differs and nothing is deleted. A get() then delete() leaves a gap in which
 * exactly that can happen.
 *
 * FileCacher and RedisCacher do it natively (a file lock, a Lua script);
 * APCCacher and MemcacheCacher run add() and deleteIfEquals() of one key
 * under a short lock key. The PSR-16 adapter Auth uses
 * (Auth\TaphraCacheAdapter) passes it through to them.
 */
interface CompareAndDeleteInterface
{
    /**
     * Delete $key if it holds a live value equal to $value (compared in
     * serialized form, so 1 and '1' differ).
     *
     * @return bool true when this call deleted the key; false when the key was
     *              missing, expired or held another value (or, for a backend
     *              that cannot do this atomically, always: see its comment).
     * @throws \Throwable When the cache cannot be reached.
     */
    public function deleteIfEquals(string $key, mixed $value): bool;
}
