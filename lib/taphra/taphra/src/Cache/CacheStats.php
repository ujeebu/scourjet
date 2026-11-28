<?php
namespace Taphra\Cache;

/**
 * Cache hit/miss/write ratio tracking.
 *
 * AbstractCacher subclasses call CacheStats::recordRead() and
 * CacheStats::recordWrite() to instrument their operations.
 * Stats are accumulated per backend class name.
 *
 * Usage (end of request or in debug toolbar):
 *   $stats = CacheStats::summary();
 *   // ['hits'=>42, 'misses'=>8, 'writes'=>15, 'ratio'=>0.84, 'by_backend'=>[...]]
 *
 *   CacheStats::reset();   // clear for next request / test
 */
class CacheStats
{
    /**
     * Per-backend counters: ['ClassName' => ['hits'=>N, 'misses'=>N, 'writes'=>N]]
     *
     * @var array<string, array{hits:int, misses:int, writes:int}>
     */
    private static $counters = [];

    // ── Recording helpers (called by AbstractCacher subclasses) ────────────

    /**
     * Record a cache read operation.
     *
     * @param string $backend  Class name of the cacher (e.g. 'RedisCacher')
     * @param bool   $hit      True if the key was found and not expired
     */
    public static function recordRead(string $backend, bool $hit): void
    {
        self::init($backend);

        if ($hit) {
            self::$counters[$backend]['hits']++;
        } else {
            self::$counters[$backend]['misses']++;
        }
    }

    /**
     * Record a cache write operation.
     *
     * @param string $backend  Class name of the cacher
     */
    public static function recordWrite(string $backend): void
    {
        self::init($backend);
        self::$counters[$backend]['writes']++;
    }

    // ── Retrieval ──────────────────────────────────────────────────────────

    /**
     * Aggregate stats across all backends.
     *
     * @return array{hits:int, misses:int, writes:int, ratio:float, by_backend:array}
     */
    public static function summary(): array
    {
        $totalHits   = 0;
        $totalMisses = 0;
        $totalWrites = 0;
        $byBackend   = [];

        foreach (self::$counters as $backend => $c) {
            $reads = $c['hits'] + $c['misses'];
            $ratio = $reads > 0 ? round($c['hits'] / $reads, 4) : null;

            $byBackend[$backend] = [
                'hits'   => $c['hits'],
                'misses' => $c['misses'],
                'writes' => $c['writes'],
                'ratio'  => $ratio,
            ];

            $totalHits   += $c['hits'];
            $totalMisses += $c['misses'];
            $totalWrites += $c['writes'];
        }

        $totalReads = $totalHits + $totalMisses;

        return [
            'hits'       => $totalHits,
            'misses'     => $totalMisses,
            'writes'     => $totalWrites,
            'ratio'      => $totalReads > 0 ? round($totalHits / $totalReads, 4) : null,
            'by_backend' => $byBackend,
        ];
    }

    /**
     * Return raw counters indexed by backend class name.
     *
     * @return array<string, array{hits:int, misses:int, writes:int}>
     */
    public static function all(): array
    {
        return self::$counters;
    }

    /**
     * Reset all counters (call at the start of each request or test).
     */
    public static function reset(): void
    {
        self::$counters = [];
    }

    // ── Internals ──────────────────────────────────────────────────────────

    private static function init(string $backend): void
    {
        if (!isset(self::$counters[$backend])) {
            self::$counters[$backend] = ['hits' => 0, 'misses' => 0, 'writes' => 0];
        }
    }
}
