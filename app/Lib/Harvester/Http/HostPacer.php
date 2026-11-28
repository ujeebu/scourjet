<?php
namespace App\Lib\Harvester\Http;

/**
 * At most one request to a site every $minInterval seconds, in this process (the built-in fetcher's politeness: its pages
 * and their robots.txt alike). turn() waits until the site's turn and takes it.
 */
final class HostPacer
{
    /** @var array<string, float> each site's last request (Clock::micro) */
    private array $last = [];
    /** @var \Closure(float): void */
    private \Closure $sleep;

    /** @param ?\Closure(float): void $sleep how a turn is waited for (seconds; tests: a recorder) */
    public function __construct(private readonly float $minInterval, ?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) round($s * 1_000_000)); };
    }

    public function turn(string $host): void
    {
        $host = strtolower($host);
        $now = \App\Lib\Clock::micro();
        $wait = isset($this->last[$host]) ? $this->last[$host] + $this->minInterval - $now : 0.0;
        if ($wait > 0) { ($this->sleep)($wait); }
        $this->last[$host] = $now + max(0.0, $wait);
    }

    /** $inner, each of its requests taking its site's turn first. */
    public function pacing(HttpTransport $inner): HttpTransport
    {
        return new PacedTransport($inner, $this);
    }
}
