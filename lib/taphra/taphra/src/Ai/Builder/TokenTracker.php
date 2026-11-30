<?php
namespace Taphra\Ai\Builder;

/**
 * Accumulates token usage and wall-clock duration across multiple LLM calls.
 *
 * The onAdd callback fires after each call with:
 *   fn(int $in, int $out, int $totalIn, int $totalOut, float $callSec, float $elapsedSec)
 */
class TokenTracker
{
    private int   $totalIn   = 0;
    private int   $totalOut  = 0;
    private int   $calls     = 0;
    private float $totalSec  = 0.0;
    private float $startedAt;

    /** @var callable|null */
    private $onAdd = null;

    /**
     * Start the clock that elapsed() reads.
     */
    public function __construct()
    {
        $this->startedAt = microtime(true);
    }

    /**
     * Set the callback run after each add() (see the class comment for its arguments). It
     * replaces any earlier one.
     */
    public function onAdd(callable $cb): void
    {
        $this->onAdd = $cb;
    }

    /**
     * Count one call: its input and output tokens and its duration in seconds.
     */
    public function add(int $in, int $out, float $callSec = 0.0): void
    {
        $this->totalIn  += $in;
        $this->totalOut += $out;
        $this->totalSec += $callSec;
        $this->calls++;

        if ($this->onAdd !== null) {
            ($this->onAdd)($in, $out, $this->totalIn, $this->totalOut, $callSec, $this->elapsed());
        }
    }

    /** Input tokens over all calls. */
    public function totalIn(): int   { return $this->totalIn;  }
    /** Output tokens over all calls. */
    public function totalOut(): int  { return $this->totalOut; }
    /** Input plus output tokens over all calls. */
    public function total(): int     { return $this->totalIn + $this->totalOut; }
    /** Number of calls counted. */
    public function calls(): int     { return $this->calls; }
    /** Seconds since the tracker was created (wall clock, not the sum of call times). */
    public function elapsed(): float { return microtime(true) - $this->startedAt; }

    /**
     * One line for the terminal: tokens in, out and total, and the time since the start, for
     * example "1,234 in / 567 out  (1,801 total)  1m 5s".
     */
    public function summary(): string
    {
        return sprintf(
            '%s in / %s out  (%s total)  %s',
            number_format($this->totalIn),
            number_format($this->totalOut),
            number_format($this->total()),
            $this->formatDuration($this->elapsed())
        );
    }

    /**
     * A duration in seconds for people: "42.3s" under a minute, else "2m 5s".
     */
    public static function formatDuration(float $sec): string
    {
        if ($sec < 60) {
            return number_format($sec, 1) . 's';
        }
        $m = (int) ($sec / 60);
        $s = (int) $sec % 60;
        return "{$m}m {$s}s";
    }
}
