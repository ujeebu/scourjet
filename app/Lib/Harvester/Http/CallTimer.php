<?php
namespace App\Lib\Harvester\Http;

/**
 * What a provider call waited for and how often it was sent, observation only (no switch, nothing decided on it): the
 * run's recording keeps it with the call (Llm\LlmRecorder: a line's `t`), and bin/pass-timings.php reads it back.
 *
 * A call is opened where it is asked (the recording, around the provider or the model) and closed when it is answered;
 * meanwhile the transport says each wait and why (waited()):
 * - pace: the account's spacing of requests to a provider host, across workers (SharedPacer::wait);
 * - target: the spacing of requests aimed at one site (RetryingTransport);
 * - slot: a free in-flight slot of the host (SharedPacer::enter);
 * - retry: a back-off after a 429, a timeout retried;
 * - cooldown: an account rate limit waited out;
 * - queue: a request sent side by side waiting behind the others of its batch (getEach);
 * and each send (sent()). A wait counts in every call open (an outer call waited what its inner call waited).
 *
 * A request sent side by side (RetryingTransport::getEach) is answered after it was sent and timed: its timing is
 * measured there and handed to the recording of its answer, which follows at once (measured(), takeMeasured()).
 *
 * Durations are read from a monotonic clock (hrtime), never the wall clock (Clock): a test sets its own (useClock).
 */
final class CallTimer
{
    /** @var list<array{waits: array<string, float>, sends: int}> the calls open, outermost first */
    private static array $open = [];
    /** @var ?array<string, mixed> the timing of a request sent side by side, for the recording of its answer */
    private static ?array $measured = null;
    /** @var ?\Closure(): float */
    private static ?\Closure $clock = null;

    /** Opens a call; its frame number closes it (close()). */
    public static function open(): int
    {
        self::$open[] = ['waits' => [], 'sends' => 0];
        return count(self::$open) - 1;
    }

    /** Seconds a request waited for its turn, and why (see the class): counted in every call open. */
    public static function waited(string $why, float $seconds): void
    {
        if ($seconds <= 0.0 || self::$open === []) { return; }
        foreach (array_keys(self::$open) as $i) {
            self::$open[$i]['waits'][$why] = (self::$open[$i]['waits'][$why] ?? 0.0) + $seconds;
        }
    }

    /** A request went out (a retry is a send of its own). */
    public static function sent(): void
    {
        foreach (array_keys(self::$open) as $i) { self::$open[$i]['sends']++; }
    }

    /**
     * Closes the call $frame opened, and any opened inside it and left open (one that threw).
     *
     * @return array{waits: array<string, float>, sends: int}
     */
    public static function close(int $frame): array
    {
        $f = self::$open[$frame] ?? ['waits' => [], 'sends' => 0];
        self::$open = array_slice(self::$open, 0, max(0, $frame));
        return $f;
    }

    /** The calls open. */
    public static function depth(): int
    {
        return count(self::$open);
    }

    /** The timing of a request sent side by side, measured where it was sent, for the recording of its answer. @param ?array<string, mixed> $timing */
    public static function measured(?array $timing): void
    {
        self::$measured = $timing;
    }

    /** The timing measured() was given, once (null when none). @return ?array<string, mixed> */
    public static function takeMeasured(): ?array
    {
        $t = self::$measured;
        self::$measured = null;
        return $t;
    }

    /** Seconds on a monotonic clock (hrtime), or the test's clock (useClock). */
    public static function mono(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }

    /** A test's monotonic clock; null: hrtime again. @param ?callable(): float $clock */
    public static function useClock(?callable $clock): void
    {
        self::$clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    /** Nothing open, nothing measured (a test's start). */
    public static function reset(): void
    {
        self::$open = [];
        self::$measured = null;
    }

    /**
     * A call's timing as a recording keeps it: when it was asked (wall clock, unix seconds), how long it took to be
     * answered in milliseconds (its waits included), how long it waited for its turn (wait_ms, and by why), its sends, the
     * size of its answer and its outcome (an HTTP status, ok, or the error's class).
     *
     * @param array{waits: array<string, float>, sends: int} $frame
     * @return array<string, mixed>
     */
    public static function record(float $startWall, float $seconds, array $frame, int $bytes, string $outcome, bool $withSends = true): array
    {
        $waits = array_map(static fn(float $s): float => round($s * 1000, 1), array_filter($frame['waits'], static fn(float $s): bool => $s > 0.0));
        $t = ['start' => round($startWall, 3), 'ms' => round(max(0.0, $seconds) * 1000, 1), 'wait_ms' => round(array_sum($frame['waits']) * 1000, 1)];
        if ($waits !== []) { $t['waits'] = $waits; }
        if ($withSends) { $t['sends'] = $frame['sends']; }
        return $t + ['bytes' => $bytes, 'outcome' => $outcome];
    }

    /** A provider answer's outcome: its HTTP status, or the class of the error it failed with. */
    public static function outcome(HttpResponse|\Throwable $r): string
    {
        return $r instanceof HttpResponse ? (string) $r->status : 'error:' . (new \ReflectionClass($r))->getShortName();
    }
}
