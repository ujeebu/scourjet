<?php
namespace App\Lib\Harvester\Http;

use App\Lib\Clock;

/**
 * Spaces requests to one provider host across processes: a small timestamp file per host
 * (<dir>/pace-<host>) holds the earliest time the next request may go out. Workers take an
 * exclusive lock, wait until that time, then move it forward by the interval. A cooldown
 * (an account rate limit) pushes the same timestamp out, so every worker waits it together.
 */
final class SharedPacer
{
    /** @var callable(float):void */
    private $sleep;
    /** @var callable():float */
    private $clock;

    /** How often a request waiting for an in-flight slot looks again, in seconds. */
    private const SLOT_POLL = 0.05;

    /**
     * @param array<string,int> $inFlight request kind (search | pages) => most requests of that kind to one host in flight at once, across workers (none: no cap)
     * @param float $maxSlotWait longest a request waits for a slot before it goes without one (never a deadlock)
     * @param string $slotScope whose in-flight slots these are: '' the server's shared ones; hosted, an account's own (its key has its own limits)
     */
    public function __construct(
        private readonly string $dir,
        private readonly float $intervalSeconds = 1.0,
        ?callable $sleep = null,
        ?callable $clock = null,
        private readonly array $inFlight = [],
        private readonly float $maxSlotWait = 180.0,
        private readonly string $slotScope = '',
    ) {
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) round($s * 1_000_000)); };
        $this->clock = $clock ?? static fn(): float => Clock::micro();
    }

    /** Blocks until a request to $host may go out, and reserves the slot; the seconds it waited (another worker's lock included). */
    public function wait(string $host): float
    {
        $from = ($this->clock)();
        $this->locked($host, function (float $next): float {
            $now = ($this->clock)();
            if ($next > $now) {
                ($this->sleep)($next - $now);
                $now = ($this->clock)();
            }
            return $now + $this->intervalSeconds;
        });
        return max(0.0, ($this->clock)() - $from);
    }

    /**
     * Takes one of the host's in-flight slots for a request of $kind (search | pages), waiting while
     * other workers hold them all: a slot is a lock file held for the request (a worker that dies
     * lets go of it). Null when the kind has no cap, or when no slot freed within maxSlotWait (the
     * request then goes anyway). Give the slot back with leave(). $waited: the seconds it waited for one.
     *
     * @return resource|null
     */
    public function enter(string $host, string $kind, ?float &$waited = null)
    {
        $waited = 0.0;
        $cap = (int) ($this->inFlight[$kind] ?? 0);
        if ($cap < 1 || (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir))) {
            return null;
        }
        $safe = preg_replace('/[^a-z0-9.-]+/', '_', strtolower($host)) . '-' . preg_replace('/[^a-z]+/', '', $kind);
        $scope = preg_replace('/[^a-z0-9]+/', '', strtolower($this->slotScope));
        if ($scope !== '') { $safe .= '-' . $scope; }
        while (true) {
            for ($i = 0; $i < $cap; $i++) {
                $fh = @fopen($this->dir . '/slot-' . $safe . '-' . $i, 'c');
                if ($fh === false) { return null; }
                if (flock($fh, LOCK_EX | LOCK_NB)) { return $fh; }
                fclose($fh);
            }
            if ($waited >= $this->maxSlotWait) { return null; }
            ($this->sleep)(self::SLOT_POLL);
            $waited += self::SLOT_POLL;
        }
    }

    /** Gives back a slot enter() took (null: none was taken). @param resource|null $slot */
    public function leave($slot): void
    {
        if (is_resource($slot)) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }

    /**
     * wait() without blocking, for requests sent side by side (RetryingTransport::getEach): 0.0 when a
     * request to $host may go out now (its turn is taken, as wait() takes it), else the seconds until
     * its turn (nothing taken: ask again then).
     */
    public function tryWait(string $host): float
    {
        $left = 0.0;
        $this->locked($host, function (float $next) use (&$left): float {
            $now = ($this->clock)();
            if ($next > $now) {
                $left = $next - $now;
                return $next;
            }
            return $now + $this->intervalSeconds;
        });
        return $left;
    }

    /**
     * enter() without waiting: one of the host's in-flight slots for a request of $kind (give it back
     * with leave()), null when the kind has no cap (go without one), false when every slot is taken.
     *
     * @return resource|false|null
     */
    public function tryEnter(string $host, string $kind)
    {
        $cap = (int) ($this->inFlight[$kind] ?? 0);
        if ($cap < 1 || (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir))) {
            return null;
        }
        $safe = preg_replace('/[^a-z0-9.-]+/', '_', strtolower($host)) . '-' . preg_replace('/[^a-z]+/', '', $kind);
        $scope = preg_replace('/[^a-z0-9]+/', '', strtolower($this->slotScope));
        if ($scope !== '') { $safe .= '-' . $scope; }
        for ($i = 0; $i < $cap; $i++) {
            $fh = @fopen($this->dir . '/slot-' . $safe . '-' . $i, 'c');
            if ($fh === false) { return null; }
            if (flock($fh, LOCK_EX | LOCK_NB)) { return $fh; }
            fclose($fh);
        }
        return false;
    }

    /** The most requests of $kind to one host in flight at once (0: no cap). */
    public function cap(string $kind): int
    {
        return max(0, (int) ($this->inFlight[$kind] ?? 0));
    }

    /** No request to $host before $ts (never moves the time backwards). */
    public function holdUntil(string $host, float $ts): void
    {
        $this->locked($host, static fn(float $next): float => max($next, $ts));
    }

    /** @param callable(float):float $update gets the stored time, returns the new one (called under the lock) */
    private function locked(string $host, callable $update): void
    {
        $safe = preg_replace('/[^a-z0-9.-]+/', '_', strtolower($host));
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            $update(0.0);   // no shared state available: pace this process only
            return;
        }
        $fh = @fopen($this->dir . '/pace-' . $safe, 'c+');
        if ($fh === false) {
            $update(0.0);
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $next = (float) stream_get_contents($fh);
            $new = $update($next);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, sprintf('%.6F', $new));
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
