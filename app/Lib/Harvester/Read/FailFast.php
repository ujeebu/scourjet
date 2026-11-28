<?php

declare(strict_types=1);

namespace App\Lib\Harvester\Read;

use App\Lib\Engine\Access\ReadError;
use App\Lib\Engine\Thresholds;

/**
 * Failed page reads cost the pass no wait the recordings say only repeats them (the parked fail_fast_reads; docs/regression.md
 * "Failed reads, fail fast"). Battery runs 1 to 3 and the scout run (98 passes, 41,250 s): failed reads took 6,111 s (15%);
 * a request the site had refused for good was sent again in the same pass 52 times and refused again every time (454 s);
 * 15 reads our transport timed out on twice (90 s each), which read_retries (on in production) reads again after a pause:
 * 93 s more each.
 *
 * - The same request, in the same pass: a page read the provider answered with a failure a second identical request only
 *   repeats (final(): the site blocked it, has no such page, needs a login, serves what cannot be read, answered another 4xx
 *   of its own) is not sent again; the same failure at once (Provider\UjeebuProvider). Another request of the page (the
 *   proxy step-up, js, another tool) is sent as always.
 * - In router mode (ujeebu.router_mode) the switch stands down as a whole (on()): a second identical request is routed
 *   afresh, so the mode's plain retry of a read is sent, and the reader's rules below do not apply either.
 * - With read_retries on (UjeebuPageReader): a read our transport timed out on is not read again after a pause, since the
 *   transport sent it twice already (transportTimeout(): RetryingTransport retries a timeout once); and a host whose read
 *   again failed reads.fail_fast_retry_failures times in the pass gets no more of them.
 *
 * Not built, measured on the same recordings: a shorter client timeout (no first-attempt timeout from 15 to 40 s saves
 * time: as many reads that worked would be cut as reads that timed out), a shorter budget or a skip for a host after a
 * timeout or two failures in the pass (each loses reads that worked), the filtered markdown before the full one (one
 * /markdown answer holds both: no read time to save).
 */
final class FailFast
{
    public const SWITCH = 'fail_fast_reads';

    /** The failures whose repeat a second identical request only pays for again (ReadError reasons, the host's own answer). */
    private const FINAL_REASONS = [ReadError::BLOCKED, ReadError::LOGIN_WALL, ReadError::NOT_FOUND, ReadError::UNSUPPORTED, ReadError::UNFETCHABLE];

    /** What a refusal served again from the pass's memory adds to its message (the rest is the provider's own answer). */
    public const NOT_SENT_AGAIN = ' (not sent again: the same request failed so earlier in this pass)';

    /**
     * True when the switch is on, never in router mode ($routerMode: ujeebu.router_mode, as the provider or the reader was told
     * it): the render router routes a second identical request afresh, so its plain retry of a read is deliberate and none of
     * the rules here applies (the same request is sent again, a host's reads again go on, a timeout is read again).
     */
    public static function on(bool $routerMode = false): bool
    {
        return !$routerMode && \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * True when the provider's answer to a page read is final for the pass: the host's own refusal or absence (blocked, a
     * login, not found, unsupported, a site's own 4xx: ReadError), never a passing one (TransientFailure: the site did not
     * answer, a bare "could not be fetched", 408, 504), a rate limit, a server error, a replay's page not held, our own cap.
     */
    public static function final(string $message): bool
    {
        $e = ReadError::of($message);
        return $e !== null && in_array($e->reason, self::FINAL_REASONS, true) && !TransientFailure::is($message);
    }

    /** True when the failure is our transport's own timeout (curl's), which RetryingTransport has already sent twice. */
    public static function transportTimeout(string $message): bool
    {
        // The addresses it names (a request may carry a timeout parameter) are no part of what happened.
        return preg_match('/^HTTP (?:GET|POST) failed for .*timed out/is', (string) preg_replace('#https?://\S+#i', ' ', $message)) === 1;
    }

    /** A host's reads again (read_retries) that may fail in the pass before its later passing failures are final at once. */
    public static function retryFailuresPerHost(): int
    {
        return max(1, (int) Thresholds::get('reads.fail_fast_retry_failures'));
    }
}
