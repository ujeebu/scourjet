<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Clock;
use App\Lib\Account\JsonFile;

/**
 * The spend guard of one search session: an allowance in credits (page credits and AI converted at
 * the rate read when it was granted, together), and every step of the search that costs money
 * reserves its worst cost inside it before it is made (reserve), then replaces the reservation by
 * what it cost (settle) or gives it back (release). Steps in flight at once each hold their own
 * reservation, so however they interleave, across processes too, the allowance is never passed by
 * what is reserved and spent.
 *
 * One JSON document per search session, <storage>/guards/<dataset id>/<search id>.json:
 * {allowance, spent, by_phase: {phase: credits}, tickets: {id: {kind, credits, phase, pid, at}}, rate},
 * changed only through JsonFile::update. Its lock is a leaf: nothing is locked while it is held.
 * A phase is `planning` or `pass:<n>` (the pass number in the search session); a ticket keeps the
 * process that took it, so a dead worker's tickets are settled at their full worst (settleOrphans).
 */
final class SpendGuard
{
    /** The smallest useful pass reads at least this many pages at their worst price... */
    public const MIN_PASS_READS = 20;
    /** ...and is at least this share of its estimate. */
    public const MIN_PASS_SHARE = 0.10;

    private JsonFile $file;
    /** @var \Closure():int */
    private \Closure $clock;

    /** @param bool $durable each write flushed to disk before its rename (tests of the arithmetic alone may skip it) */
    public function __construct(private readonly string $path, ?\Closure $clock = null, bool $durable = true)
    {
        $this->file = new JsonFile($path, true, $durable);   // strict: an unreadable guard fails closed
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** The guard of $searchId (a search session) of $datasetId under $storageDir. */
    public static function forSearch(string $storageDir, string $datasetId, string $searchId): self
    {
        return new self(rtrim($storageDir, '/') . '/guards/' . self::safe($datasetId) . '/' . self::safe($searchId) . '.json');
    }

    /** Whether the search session's guard exists (it was ever granted or reserved on). */
    public static function existsFor(string $storageDir, string $datasetId, string $searchId): bool
    {
        return is_file(rtrim($storageDir, '/') . '/guards/' . self::safe($datasetId) . '/' . self::safe($searchId) . '.json');
    }

    public function file(): string { return $this->path; }

    /**
     * The allowance from here: what was spent and is reserved so far, plus $credits, converted at
     * $rate from now on. 0 closes it (nothing more until the next grant).
     */
    public function grant(int $credits, CreditRate $rate): void
    {
        $this->file->update(static function (array $s) use ($credits, $rate): array {
            $s = self::shape($s);
            $s['allowance'] = $s['spent'] + self::sumTickets($s) + max(0, $credits);
            $s['rate'] = $rate->toArray();
            return $s;
        });
    }

    /**
     * Reserves $credits (a step's worst) for a step of $kind (page, ai) in $phase. The ticket, or
     * null when it does not fit what the allowance leaves. $via 'go': the step's call goes through
     * the Go transport, whose ledger says what became of it once its process is gone (settleOrphans).
     */
    public function reserve(string $kind, int $credits, string $phase, ?string $via = null): ?string
    {
        $credits = max(0, $credits);
        $ticket = null;
        $now = ($this->clock)();
        $pid = function_exists('getmypid') ? (int) getmypid() : 0;
        $this->file->update(static function (array $s) use ($kind, $credits, $phase, $now, $pid, $via, &$ticket): array {
            $s = self::shape($s);
            if ($s['spent'] + self::sumTickets($s) + $credits > $s['allowance']) { return $s; }
            $ticket = 't' . bin2hex(random_bytes(8));
            $s['tickets'][$ticket] = ['kind' => $kind, 'credits' => $credits, 'phase' => $phase, 'pid' => $pid, 'at' => $now] + ($via !== null ? ['via' => $via] : []);
            return $s;
        });
        return $ticket;
    }

    /** The open reservations, by ticket: kind, credits, phase, pid, at (and via, for a call through the Go transport). @return array<string, array<string, mixed>> */
    public function tickets(): array
    {
        return self::shape($this->file->read())['tickets'];
    }

    /**
     * The step cost $actualCredits as billed: its reservation is replaced by that, even above it (a
     * wrong price table shows as it was, for the key ledger's settle to catch). A ticket settled or
     * released already changes nothing.
     */
    public function settle(string $ticket, int $actualCredits, ?float $aiUsd = null): void
    {
        $this->file->update(static function (array $s) use ($ticket, $actualCredits, $aiUsd): array {
            $s = self::shape($s);
            $t = $s['tickets'][$ticket] ?? null;
            if (!is_array($t)) { return $s; }
            unset($s['tickets'][$ticket]);
            if ($aiUsd !== null && $aiUsd > 0) {
                // An AI step's own dollars, by phase: what a stopped pass's debit is made of.
                $s['ai_usd'][(string) $t['phase']] = round((float) ($s['ai_usd'][(string) $t['phase']] ?? 0) + $aiUsd, 8);
            }
            return self::book($s, (string) $t['phase'], max(0, $actualCredits));
        });
    }

    /** Settles a ticket at what it reserved (its step's outcome is unknown), as the guard file holds it. */
    public function settleAtReservation(string $ticket): void
    {
        $this->file->update(static function (array $s) use ($ticket): array {
            $s = self::shape($s);
            $t = $s['tickets'][$ticket] ?? null;
            if (!is_array($t)) { return $s; }
            unset($s['tickets'][$ticket]);
            return self::book($s, (string) $t['phase'], (int) ($t['credits'] ?? 0));
        });
    }

    /** The AI dollars the steps of $phase reported (their own usage at their models' rates). */
    public function aiUsdIn(string $phase): float
    {
        return (float) (self::shape($this->file->read())['ai_usd'][$phase] ?? 0.0);
    }

    /** The step was never made: its reservation is given back. */
    public function release(string $ticket): void
    {
        $this->file->update(static function (array $s) use ($ticket): array {
            $s = self::shape($s);
            unset($s['tickets'][$ticket]);
            return $s;
        });
    }

    /** What the allowance leaves for new steps (never below 0). */
    public function left(): int
    {
        $s = self::shape($this->file->read());
        return max(0, $s['allowance'] - $s['spent'] - self::sumTickets($s));
    }

    public function spent(): int { return self::shape($this->file->read())['spent']; }

    public function spentIn(string $phase): int { return (int) (self::shape($this->file->read())['by_phase'][$phase] ?? 0); }

    public function reserved(): int { return self::sumTickets(self::shape($this->file->read())); }

    public function allowance(): int { return self::shape($this->file->read())['allowance']; }

    /** The rate AI is converted at (null until the first grant). */
    public function rate(): ?CreditRate
    {
        $r = self::shape($this->file->read())['rate'];
        return is_array($r) ? CreditRate::fromArray($r) : null;
    }

    /**
     * Every ticket whose process $alive says is dead is settled at its full reservation (it may have
     * spent it): never lost, and never blocking the next step forever. How many were settled.
     *
     * $skip: tickets left as they are (a call through the Go transport its ledger settles: Http\Go\GoReconciler).
     *
     * @param \Closure(int): bool $alive
     * @param ?\Closure(string, array<string, mixed>): bool $skip
     */
    public function settleOrphans(\Closure $alive, ?\Closure $skip = null): int
    {
        $n = 0;
        $this->file->update(static function (array $s) use ($alive, $skip, &$n): array {
            $s = self::shape($s);
            foreach ($s['tickets'] as $id => $t) {
                if ($alive((int) ($t['pid'] ?? 0)) || ($skip !== null && $skip((string) $id, $t))) { continue; }
                unset($s['tickets'][$id]);
                $s = self::book($s, (string) ($t['phase'] ?? ''), (int) ($t['credits'] ?? 0));
                $n++;
            }
            return $s;
        });
        return $n;
    }

    /**
     * The least a pass must be able to spend to start: 20 page reads at their worst price, or 10% of
     * the pass's estimate when that is more, and one page reading call at its worst ($readingCallCredits:
     * WorstCost::readingCall at the search's rate), so the pass can read a page and extract it.
     */
    public static function smallestUsefulPass(WorstCost $w, int $passEstimateCredits, int $readingCallCredits = 0): int
    {
        return max(self::MIN_PASS_READS * $w->maxPageRead(), (int) ceil(self::MIN_PASS_SHARE * max(0, $passEstimateCredits))) + max(0, $readingCallCredits);
    }

    /** @param array<string,mixed> $s */
    private static function book(array $s, string $phase, int $credits): array
    {
        $s['spent'] += $credits;
        $s['by_phase'][$phase] = (int) ($s['by_phase'][$phase] ?? 0) + $credits;
        return $s;
    }

    /** @param array<string,mixed> $s @return array{allowance:int, spent:int, by_phase:array<string,int>, tickets:array<string,array<string,mixed>>, rate:?array, ai_usd:array<string,float>} */
    private static function shape(array $s): array
    {
        return [
            'allowance' => (int) ($s['allowance'] ?? 0),
            'spent' => (int) ($s['spent'] ?? 0),
            'by_phase' => array_map('intval', (array) ($s['by_phase'] ?? [])),
            'tickets' => array_filter((array) ($s['tickets'] ?? []), 'is_array'),
            'rate' => is_array($s['rate'] ?? null) ? $s['rate'] : null,
            'ai_usd' => array_map('floatval', (array) ($s['ai_usd'] ?? [])),
        ];
    }

    /** @param array{tickets: array<string,array<string,mixed>>} $s */
    private static function sumTickets(array $s): int
    {
        return array_sum(array_map(static fn(array $t): int => (int) ($t['credits'] ?? 0), $s['tickets']));
    }

    private static function safe(string $id): string
    {
        $id = (string) preg_replace('/[^A-Za-z0-9_-]/', '_', $id);
        return $id !== '' ? $id : '_';
    }
}
