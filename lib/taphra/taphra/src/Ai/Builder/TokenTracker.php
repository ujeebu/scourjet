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

    public function __construct()
    {
        $this->startedAt = microtime(true);
    }

    public function onAdd(callable $cb): void
    {
        $this->onAdd = $cb;
    }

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

    public function totalIn(): int   { return $this->totalIn;  }
    public function totalOut(): int  { return $this->totalOut; }
    public function total(): int     { return $this->totalIn + $this->totalOut; }
    public function calls(): int     { return $this->calls; }
    public function elapsed(): float { return microtime(true) - $this->startedAt; }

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

    public static function formatDuration(float $sec): string
    {
        if ($sec < 60) {
            return number_format($sec, 1) . 's';
        }
        $m = (int) ($sec / 60);
        $s = (int) ($sec % 60);
        return "{$m}m {$s}s";
    }
}
