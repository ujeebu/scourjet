<?php
namespace App\Lib\Harvester\Policy;

use Taphra\Ai\AiConfig;

/**
 * The content check's AI call bounded to a few seconds (spec 4.4, step 5: it fails closed after 5
 * seconds). The AI clients read their timeout and their retries on a rate limit from the AI layer's
 * configuration at each request (agent.timeout_seconds, rate_limiting.retry_attempts), so for the
 * time of the call the loaded configuration says $seconds and one attempt, and is put back after,
 * whatever happens. The configuration has no setter: it is reached in its own class's scope. Should
 * that ever fail (the layer changed), the call runs with the layer's own bounds and the log says so.
 */
final class PolicyDeadline
{
    /** @template T @param \Closure(): T $fn @return T */
    public static function within(int $seconds, \Closure $fn): mixed
    {
        try {
            $get = \Closure::bind(static fn(): array => self::load(), null, AiConfig::class);
            $set = \Closure::bind(static function (?array $c): void { self::$config = $c; }, null, AiConfig::class);
            $original = $get();
        } catch (\Throwable $e) {
            error_log('SJ policy: the AI call could not be bounded (' . $e::class . '); it runs with the AI layer\'s own timeout');
            return $fn();
        }
        $bounded = $original;
        $bounded['agent'] = array_replace(is_array($bounded['agent'] ?? null) ? $bounded['agent'] : [], ['timeout_seconds' => max(1, $seconds)]);
        $bounded['rate_limiting'] = array_replace(is_array($bounded['rate_limiting'] ?? null) ? $bounded['rate_limiting'] : [], ['retry_attempts' => 1]);
        $set($bounded);
        try {
            return $fn();
        } finally {
            $set($original);
        }
    }
}
