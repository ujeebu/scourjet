<?php
namespace App\Test\Eval\Battery\Replay;

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Http\SharedPacer;
use App\Lib\Harvester\Timing\PassTimings;

/**
 * The battery replay's latency fake (bin/battery.php --replay ... --latency=<book>): each call the frozen web answers takes
 * the latency its live run measured or was estimated to take (a book: bin/pass-timings.php --book), on a clock of the
 * fake's own that only moves forward by those latencies and the waits for a turn, never by sleeping. The engine reads that
 * clock (App\Lib\Clock, set at each move); the pass transport paces on it (RetryingTransport and a SharedPacer given its
 * clock and its sleep): the account's spacing of requests to Ujeebu at $rps starts a second, at most $inFlight requests of a
 * kind in flight, a site's spacing. So a replayed pass's wall time is measured for free, one call at a time or side by side
 * (LatencyTransport::getEach), and the same recorded calls can be fed to another implementation (the trace).
 *
 * - AI calls (FrozenTape::play): their booked latency by the recorded call's key, in order; else the model's estimate
 *   (PassTimings::model, from the answer's output tokens).
 * - Provider calls and failed reads (FrozenTape::search, FrozenTape::page): wait their turn of the account (and a slot),
 *   then their booked latency; a failed read answered inside a batch sent side by side took its time there (delivering()).
 * - Saved reads (LatencyTransport, below the pass transport that paced them): their booked latency by path and page.
 * - Not booked: the kind's typical latency (the book's medians).
 *
 * Each call goes to the trace (a JSON line: its pass, kind, path, host, page, key, latency, when asked, sent and answered,
 * its wait, its batch when sent side by side, and the first earlier call whose answer named its page: known_after), and
 * each pass's wall time and calls to report(). What PHP itself takes between calls is left out (about 2% live).
 */
final class LatencyFake
{
    /** The provider host the account's pacing is kept for. */
    public const HOST = 'api.ujeebu.com';

    private float $start = 0.0;
    private float $now = 0.0;
    /** @var array<string, int> book list => the next of its latencies */
    private array $cursor = [];
    private bool $delivering = false;
    private readonly SharedPacer $pacer;
    /** @var list<array{start: float, calls: array<string, int>, latency: float}> */
    private array $passes = [];
    private int $calls = 0;
    /** @var array<string, int> a page address (normalised) => the first call whose answer named it */
    private array $seen = [];
    private int $batches = 0;
    private ?int $batch = null;
    /** @var resource|null */
    private $trace = null;

    /**
     * @param array{calls: array<string, list<float>>, reads: array<string, list<float>>, typical: array<string, float>} $book
     * @param float $rps the account's requests a second to Ujeebu (its spacing is 1 / $rps)
     * @param int $inFlight the most requests of a kind (searches, page reads) in flight at once
     * @param string $locks where the fake's pacer keeps its turn and its slots (a fresh folder of the replay's)
     */
    public function __construct(private readonly array $book, private readonly float $rps, private readonly int $inFlight, string $locks, ?string $traceFile = null)
    {
        $this->pacer = new SharedPacer($locks, $rps > 0 ? 1.0 / $rps : 0.0, $this->sleeper(), $this->clock(), ['search' => $inFlight, 'pages' => $inFlight], 600.0);
        if ($traceFile !== null) {
            $h = fopen($traceFile, 'w');
            $this->trace = $h === false ? null : $h;
        }
    }

    public static function fromFile(string $book, float $rps, int $inFlight, string $locks, ?string $traceFile = null): self
    {
        $b = json_decode((string) file_get_contents($book), true);
        if (!is_array($b) || !is_array($b['typical'] ?? null)) { throw new \InvalidArgumentException("$book is no latency book (bin/pass-timings.php --book)"); }
        return new self($b + ['calls' => [], 'reads' => []], $rps, $inFlight, $locks, $traceFile);
    }

    /** Starts the fake's clock at $at (unix seconds): where the replay's clock starts. */
    public function begin(float $at): void
    {
        $this->start = $at;
        $this->now = 0.0;
        $this->sync();
    }

    /** Seconds since begin(). */
    public function elapsed(): float
    {
        return $this->now;
    }

    /** The fake's clock (seconds since begin(): exact, a small number), for the pass transport and its pacer. @return \Closure(): float */
    public function clock(): \Closure
    {
        return fn(): float => $this->now;
    }

    /** The fake's sleep: its clock moves on. @return \Closure(float): void */
    public function sleeper(): \Closure
    {
        return function (float $s): void { $this->advance($s); };
    }

    public function pacer(): SharedPacer
    {
        return $this->pacer;
    }

    /** The replay's configuration with the fake's limits: the account's spacing and the in-flight caps (the read-ahead width too). */
    public function config(HarvesterConfig $base): HarvesterConfig
    {
        $a = (new \ReflectionProperty(HarvesterConfig::class, 'cfg'))->getValue($base);
        $a['http']['min_interval_ms'] = $this->rps > 0 ? (int) round(1000 / $this->rps) : 0;
        $a['http']['in_flight'] = ['search' => $this->inFlight, 'pages' => $this->inFlight];
        return HarvesterConfig::fromArray($a);
    }

    public function advance(float $seconds): void
    {
        if ($seconds <= 0.0) { return; }
        $this->now += $seconds;
        $this->sync();
    }

    /** A pass starts (FrozenTape::state). */
    public function pass(): void
    {
        $this->passes[] = ['start' => $this->now, 'calls' => [], 'latency' => 0.0];
    }

    /** An AI call answered: its booked latency, else its model's estimate ($tokensOut below 0: none known, the typical AI call's). */
    public function ai(?string $key, int $tokensOut, string $answer = ''): void
    {
        $s = $this->booked('calls', (string) $key) ?? ($tokensOut >= 0 ? PassTimings::model($tokensOut) : $this->typical('ai'));
        $this->took('ai', $s, $this->now, '', '', (string) $key, $answer);
    }

    /** A provider call (a search, a resolve, a crawl call): its turn of the account, then its booked latency. */
    public function provider(string $kind, ?string $key, string $path, string $url, string $answer = ''): void
    {
        $asked = $this->now;
        $this->pacer->wait(self::HOST);
        $slot = $this->pacer->enter(self::HOST, 'search');
        try {
            $s = $this->booked('calls', (string) $key) ?? $this->typical($kind);
            $this->took($kind, $s, $asked, $path, $url, (string) $key, $answer);
        } finally {
            $this->pacer->leave($slot);
        }
    }

    /** A failed read answered from the recording: its turn, then its latency; nothing more inside a batch (delivering()). */
    public function failedRead(?string $key, string $path, string $url): void
    {
        if ($this->delivering) { return; }
        $asked = $this->now;
        $this->pacer->wait(self::HOST);
        $slot = $this->pacer->enter(self::HOST, 'pages');
        try {
            $this->took('read_failed', $this->readLatency($path, $url, $key, 'read_failed'), $asked, $path, $url, (string) $key, '');
        } finally {
            $this->pacer->leave($slot);
        }
    }

    /** A saved read the pass transport sent (it waited its turn there): its latency. */
    public function savedRead(string $path, string $url, string $body = ''): void
    {
        $this->took('read', $this->readLatency($path, $url, null, 'read'), $this->now, $path, $url, '', $body);
    }

    /**
     * A read's latency: its own (path and page) in order, else any read of the page, else its kind's typical. A read sent side
     * by side asks here before it goes, and its answer is given back inside delivering().
     */
    public function readLatency(string $path, string $url, ?string $key = null, string $kind = 'read'): float
    {
        return $this->booked('reads', "$path $url") ?? ($key !== null ? $this->booked('calls', $key) : null) ?? $this->typical($kind);
    }

    /**
     * $f runs while a batch's answer is given back (LatencyTransport::getEach): a recorded failure answering it takes no time
     * again. @template T @param callable(): T $f @return T
     */
    public function delivering(callable $f): mixed
    {
        $was = $this->delivering;
        $this->delivering = true;
        try {
            return $f();
        } finally {
            $this->delivering = $was;
        }
    }

    /** A batch sent side by side begins (its calls are traced with its number) or ends (null). */
    public function batch(bool $open): void
    {
        $this->batch = $open ? ++$this->batches : null;
    }

    /** A read sent side by side was answered: traced as it went (asked, sent, answered). */
    public function sideBySide(string $path, string $url, float $asked, float $sent, float $done, string $body): void
    {
        $this->trace('read', $done - $sent, $asked, $sent, $done, $path, $url, '', $body);
    }

    /**
     * Each pass's wall time (its start to the next's, the last's to now), its calls by kind and the latency they took.
     *
     * @return array{passes: list<array{wall: float, calls: array<string, int>, latency: float}>, total: float, rps: float, in_flight: int}
     */
    public function report(): array
    {
        $out = [];
        foreach ($this->passes as $i => $p) {
            $end = $this->passes[$i + 1]['start'] ?? $this->now;
            $out[] = ['wall' => round($end - $p['start'], 3), 'calls' => $p['calls'], 'latency' => round($p['latency'], 3)];
        }
        return ['passes' => $out, 'total' => round($this->elapsed(), 3), 'rps' => $this->rps, 'in_flight' => $this->inFlight];
    }

    public function close(): void
    {
        if (is_resource($this->trace)) { fclose($this->trace); }
        $this->trace = null;
    }

    private function took(string $kind, float $s, float $asked, string $path, string $url, string $key, string $answer): void
    {
        $sent = $this->now;
        $this->advance($s);
        $this->trace($kind, $s, $asked, $sent, $this->now, $path, $url, $key, $answer);
    }

    private function trace(string $kind, float $s, float $asked, float $sent, float $done, string $path, string $url, string $key, string $answer): void
    {
        $i = $this->calls++;
        if ($this->passes === []) { $this->pass(); }
        $p = count($this->passes) - 1;
        $this->passes[$p]['calls'][$kind] = ($this->passes[$p]['calls'][$kind] ?? 0) + 1;
        $this->passes[$p]['latency'] += $s;
        $known = $url !== '' ? ($this->seen[self::norm($url)] ?? null) : null;
        if (is_resource($this->trace)) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            fwrite($this->trace, json_encode(['i' => $i, 'pass' => $p, 'kind' => $kind, 'path' => $path, 'host' => str_starts_with($host, 'www.') ? substr($host, 4) : $host,
                'url' => $url, 'key' => $key, 'latency' => round($s, 4), 'asked' => round($asked, 4), 'sent' => round($sent, 4),
                'done' => round($done, 4), 'batch' => $this->batch, 'known_after' => $known], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
        }
        // The pages this answer names: a later read of one was known from here on.
        if ($answer !== '' && preg_match_all('#https?://[^\s"\'<>()\[\]{}|\\\\^`]+#i', str_replace('\\/', '/', $answer), $m) > 0) {
            foreach ($m[0] as $u) { $this->seen[self::norm($u)] ??= $i; }
        }
    }

    /** An address as two mentions of one page compare: scheme and www. aside, no fragment, no trailing slash or punctuation. */
    private static function norm(string $url): string
    {
        $u = rtrim(strtolower((string) preg_replace('/#.*$/', '', $url)), '/.,;:');
        return (string) preg_replace('#^https?://(www\.)?#', '', $u);
    }

    private function booked(string $list, string $key): ?float
    {
        $xs = $this->book[$list][$key] ?? null;
        if (!is_array($xs) || $xs === []) { return null; }
        $i = $this->cursor["$list\0$key"] ?? 0;
        $this->cursor["$list\0$key"] = $i + 1;
        return (float) $xs[min($i, count($xs) - 1)];
    }

    private function typical(string $kind): float
    {
        return (float) ($this->book['typical'][$kind] ?? 2.0);
    }

    private function sync(): void
    {
        \App\Lib\Clock::runFrom((int) floor($this->start + $this->now));
    }
}
