<?php
namespace App\Lib\Harvester\Repository;

/**
 * A search's row lock: an flock on {search}/.rev.lock, held by one process at a time. Every row write takes it, in either
 * store, and so do the router and the conversion around a store's write (a conversion, then the write, as one step). Two
 * flocks taken by one process on one file block each other, so a process that already holds it enters again at once: the
 * outermost call takes it (and asks LockOrder first) and releases it when it returns or throws; a call made inside it
 * takes nothing.
 */
final class RowLock
{
    /** @var array<string, true> the lock files this process holds, by their folder's real path */
    private static array $held = [];

    /** $fn's result, run under the row lock of the search folder $dir (made when missing). */
    public static function under(string $dir, callable $fn): mixed
    {
        $real = realpath($dir);
        if ($real !== false && isset(self::$held[$real])) { return $fn(); }   // held by an outer call: it releases it
        LockOrder::beforeTaking('row');
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Could not make the row folder {$dir}");
        }
        $real = realpath($dir) ?: $dir;
        // 'e' = close-on-exec, so a worker spawned meanwhile never inherits the lock.
        $h = fopen($real . '/.rev.lock', 'ce');
        if ($h === false || !flock($h, LOCK_EX)) {
            if ($h !== false) { fclose($h); }
            throw new \RuntimeException("Could not take the row lock of {$dir}");
        }
        self::$held[$real] = true;
        try {
            return $fn();
        } finally {
            unset(self::$held[$real]);
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
