<?php
namespace Taphra;

/**
 * Per-request SQL query log with N+1 detection.
 *
 * Automatically active when APP_MODE is TPHR_DEVELOPMENT.
 * SqlDatabaseConnection calls QueryLog::record() on every query() and execute().
 *
 * Usage:
 *   // At end of request (e.g. in a shutdown hook or debug toolbar):
 *   $log   = QueryLog::all();
 *   $slow  = QueryLog::slowQueries(50);          // queries > 50 ms
 *   $n1    = QueryLog::detectNPlusOne(3);         // patterns run > 3 times
 *   $stats = QueryLog::stats();
 *   QueryLog::reset();
 */
class QueryLog
{
    /** @var array[] ['sql'=>string, 'duration_ms'=>float, 'trace'=>string|null] */
    private static $log = [];

    /** @var bool Whether logging is active */
    private static $enabled = false;

    // ── Configuration ──────────────────────────────────────────────────────

    /**
     * Enable query logging. Called automatically by SqlDatabaseConnection
     * when APP_MODE === TPHR_DEVELOPMENT.
     */
    public static function enable(): void
    {
        self::$enabled = true;
    }

    /** Stop recording queries. Queries already recorded stay until reset(). */
    public static function disable(): void
    {
        self::$enabled = false;
    }

    /** True while queries are being recorded. */
    public static function isEnabled(): bool
    {
        return self::$enabled;
    }

    // ── Recording ──────────────────────────────────────────────────────────

    /**
     * Record a SQL query. Called by SqlDatabaseConnection.
     *
     * @param string $sql         The SQL statement that was executed
     * @param float  $durationMs  How long the query took, in milliseconds
     * @param bool   $withTrace   Capture a stack trace (expensive; only in dev)
     */
    public static function record(string $sql, float $durationMs, bool $withTrace = false): void
    {
        if (!self::$enabled) {
            return;
        }

        self::$log[] = [
            'sql'         => $sql,
            'duration_ms' => round($durationMs, 3),
            'trace'       => $withTrace ? self::shortTrace() : null,
        ];
    }

    // ── Retrieval ──────────────────────────────────────────────────────────

    /**
     * Return all recorded queries for this request.
     *
     * @return array[]
     */
    public static function all(): array
    {
        return self::$log;
    }

    /**
     * Count of queries executed so far in this request.
     */
    public static function count(): int
    {
        return count(self::$log);
    }

    /**
     * Return queries whose duration exceeded $thresholdMs milliseconds.
     *
     * @param  float   $thresholdMs  Default 100 ms
     * @return array[]
     */
    public static function slowQueries(float $thresholdMs = 100.0): array
    {
        return array_values(array_filter(
            self::$log,
            static function (array $entry) use ($thresholdMs): bool {
                return $entry['duration_ms'] >= $thresholdMs;
            }
        ));
    }

    /**
     * Detect N+1 query patterns.
     *
     * Two queries are considered "the same pattern" when their normalized
     * forms match — literals (strings, numbers) are replaced with '?'.
     *
     * Returns an array of groups where the same pattern was executed
     * more than $threshold times:
     *
     *   [
     *     ['pattern' => 'SELECT * FROM users WHERE id = ?', 'count' => 12, 'total_ms' => 34.5],
     *     ...
     *   ]
     *
     * @param  int     $threshold  Minimum repetitions to be flagged (default 3)
     * @return array[]
     */
    public static function detectNPlusOne(int $threshold = 3): array
    {
        $groups = [];

        foreach (self::$log as $entry) {
            $pattern = self::normalize($entry['sql']);

            if (!isset($groups[$pattern])) {
                $groups[$pattern] = ['pattern' => $pattern, 'count' => 0, 'total_ms' => 0.0];
            }

            $groups[$pattern]['count']++;
            $groups[$pattern]['total_ms'] += $entry['duration_ms'];
        }

        $suspect = array_values(array_filter(
            $groups,
            static function (array $g) use ($threshold): bool {
                return $g['count'] > $threshold;
            }
        ));

        usort($suspect, static function (array $a, array $b): int {
            return $b['count'] <=> $a['count'];
        });

        foreach ($suspect as &$g) {
            $g['total_ms'] = round($g['total_ms'], 3);
        }

        return $suspect;
    }

    /**
     * Summary statistics for the current request.
     *
     * @return array{count:int, total_ms:float, max_ms:float, slow_count:int}
     */
    public static function stats(): array
    {
        if (empty(self::$log)) {
            return ['count' => 0, 'total_ms' => 0.0, 'max_ms' => 0.0, 'slow_count' => 0];
        }

        $durations = array_column(self::$log, 'duration_ms');

        return [
            'count'      => count(self::$log),
            'total_ms'   => round(array_sum($durations), 3),
            'max_ms'     => round(max($durations), 3),
            'slow_count' => count(self::slowQueries()),
        ];
    }

    /**
     * Reset the log (call at the start of each test or request).
     */
    public static function reset(): void
    {
        self::$log = [];
    }

    // ── Internals ──────────────────────────────────────────────────────────

    /**
     * Normalize a SQL string for pattern comparison.
     * Replaces quoted strings and numeric literals with '?'.
     */
    private static function normalize(string $sql): string
    {
        // Remove leading/trailing whitespace and collapse internal whitespace
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        // Replace quoted string literals
        $sql = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", '?', $sql);
        $sql = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '?', $sql);
        // Replace numeric literals (standalone integers/decimals)
        $sql = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $sql);
        return $sql;
    }

    /**
     * Capture a short stack trace (skipping QueryLog and SqlDatabaseConnection frames).
     */
    private static function shortTrace(): string
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);
        $lines  = [];

        foreach ($frames as $frame) {
            $class = $frame['class'] ?? '';
            if ($class === self::class || $class === SqlDatabaseConnection::class) {
                continue;
            }
            $file = isset($frame['file']) ? basename($frame['file']) : '?';
            $line = $frame['line'] ?? '?';
            $fn   = ($class ? $class . '::' : '') . ($frame['function'] ?? '?');
            $lines[] = "$fn ($file:$line)";
        }

        return implode(' → ', array_slice($lines, 0, 4));
    }
}
