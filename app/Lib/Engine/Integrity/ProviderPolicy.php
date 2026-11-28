<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

use App\Lib\Clock;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Provider\UjeebuProvider;

/**
 * R7: a site's own 4xx is final, a throttle is tried once more later, a block is stepped up once, a site: web search
 * uses the web tab, and a URL is fetched once per search. One instance per search.
 *
 * Order within a search: call remember() when a URL's first fetch starts; seen() then refuses another first fetch of
 * it. A step-up re-fetch (takeStepUp) and a later retry (takeLater) fetch a URL that is already remembered: each is
 * allowed after remember(), once per URL per search, and neither is governed by seen().
 */
final class ProviderPolicy
{
    /** @var array<string, true> */
    private array $fetched = [];

    /** @var array<string, true> */
    private array $steppedUp = [];

    /** @var array<string, true> */
    private array $retriedLater = [];

    /**
     * What to do after a failed fetch, from the SITE's status as the provider reports it (what the site answered the
     * provider, not the provider's own HTTP status) and the provider's error body:
     * - 'later': the site throttled (429), timed out (408), or never answered (0): try once more after laterDelay();
     * - 'retry': a server error (5xx);
     * - 'step_up': a refusal a stronger fetch may pass (401, 403, 407, 451, a bot verification page, an error_code 403);
     * - 'final': any other 4xx (no fetch brings back a missing page);
     * - 'none': a status below 400 is not an error, so nothing here applies (the body is not read).
     *
     * @return 'later'|'retry'|'step_up'|'final'|'none'
     * @throws \InvalidArgumentException for a status outside 0-599
     */
    public static function afterError(int $status, string $body): string
    {
        if ($status < 0 || $status > 599) {
            throw new \InvalidArgumentException("not an HTTP status: $status");
        }
        if ($status === 0 || $status === 408 || $status === 429) {
            return 'later';
        }
        if ($status < 400) {
            return 'none';
        }
        if ($status >= 500) {
            return 'retry';
        }
        if (in_array($status, [401, 403, 407, 451], true)
            || preg_match('/bot verification page/i', $body) === 1
            || preg_match('/"error_code"\s*:\s*"?403(?![0-9])"?/i', $body) === 1) {
            return 'step_up';
        }
        return 'final';
    }

    /**
     * Seconds to wait before the one later retry: the site's Retry-After (seconds, or an HTTP date read against the
     * Clock), else the default; null when it asks for longer than the cap, so the URL is given up for this search
     * rather than fetched sooner than the site asked. Both values are thresholds.json's.
     */
    public static function laterDelay(?string $retryAfter): ?int
    {
        $cap = (int) Thresholds::get('provider.retry_after_cap_seconds');
        $wait = self::retryAfterSeconds($retryAfter) ?? (int) Thresholds::get('provider.retry_after_default_seconds');
        return $wait > $cap ? null : $wait;
    }

    /** True once per URL per search: whether a step-up re-fetch of $url may run now (the call counts it). */
    public function takeStepUp(string $url): bool
    {
        return self::takeOnce($this->steppedUp, $url);
    }

    /** True once per URL per search: whether a later retry of $url may run now (the call counts it). */
    public function takeLater(string $url): bool
    {
        return self::takeOnce($this->retriedLater, $url);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    public static function serpParams(string $query, array $opts): array
    {
        return UjeebuProvider::withWebTab($query, $opts);
    }

    public function seen(string $url): bool
    {
        return isset($this->fetched[Normalize::value($url, 'url')]);
    }

    public function remember(string $url): void
    {
        $this->fetched[Normalize::value($url, 'url')] = true;
    }

    /** @param array<string, true> $taken */
    private static function takeOnce(array &$taken, string $url): bool
    {
        $key = Normalize::value($url, 'url');
        if (isset($taken[$key])) {
            return false;
        }
        $taken[$key] = true;
        return true;
    }

    /** Retry-After as seconds from now (never negative), or null when absent or unreadable. */
    private static function retryAfterSeconds(?string $v): ?int
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,9}$/', $v) === 1) {
            return (int) $v;
        }
        // IMF-fixdate, then the two obsolete forms HTTP still accepts (RFC 9110 5.6.7).
        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, (string) preg_replace('/\s+/', ' ', $v), new \DateTimeZone('UTC'));
            if ($d !== false) {
                return max(0, $d->getTimestamp() - Clock::now());
            }
        }
        return null;
    }
}
