<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Harvester\Domain\{Dataset, SearchState};

/**
 * What the search loop, the pass coordinator and planning need to keep a search's spending inside
 * what was granted: where its spend guards live (<storage>/guards), where its rate of AI dollars
 * to credits comes from (CreditRates; none self-hosted), the worst prices (WorstCost), and how a
 * process is known to be alive (a dead worker's reservations are settled at their worst).
 *
 * Every rule it serves applies only to a search whose limits carry an allowance
 * (allowance_credits): a search without one (every search the UI starts) never touches a guard.
 */
final class SearchMoney
{
    /** @var \Closure(int): bool */
    private \Closure $alive;

    public function __construct(
        private readonly string $storageDir,
        private readonly ?CreditRates $rates = null,
        private readonly ?WorstCost $worst = null,
        ?\Closure $alive = null,
        /** The budgets beside the search's own (an API key's): reserved before a pass, settled after it; null: none. */
        private readonly ?PassBudgets $budgets = null,
    ) {
        $this->alive = $alive ?? static fn(int $pid): bool => self::processAlive($pid);
    }

    /** True when the search runs under an allowance (its passes under its spend guard). */
    public static function hasAllowance(?SearchState $s): bool
    {
        return $s !== null && isset($s->limits['allowance_credits']);
    }

    /**
     * True when $ds's search was made over the API: its session $s runs under an allowance or holds before its first pass,
     * or the dataset was made by an API key or bought by a paid purchase (x402:<purchase id>). Any other origin is not.
     */
    public static function madeOverApi(Dataset $ds, ?SearchState $s): bool
    {
        if ($s !== null && (self::hasAllowance($s) || !empty($s->limits['hold_first_pass']))) { return true; }
        $by = $ds->origin['created_by'] ?? null;
        return $ds->createdByKey() !== null || (is_string($by) && str_starts_with($by, 'x402:'));
    }

    public function guard(string $datasetId, string $searchId): SpendGuard
    {
        return SpendGuard::forSearch($this->storageDir, $datasetId, $searchId);
    }

    /** The search session's guard: the one its limits name (guard_id: planning's, kept through begin), else its own id's. */
    public function guardFor(string $datasetId, SearchState $s): SpendGuard
    {
        return $this->guard($datasetId, self::guardId($s));
    }

    /** The guard a search session books to: its limits' guard_id, else its own id. */
    public static function guardId(SearchState $s): string
    {
        $g = $s->limits['guard_id'] ?? null;
        return is_string($g) && $g !== '' ? $g : $s->id;
    }

    /**
     * What a pass cost as its key books it, from its guard: its own phase's record. A search whose planning is charged step by
     * step books each step on its key when it is done (Service\PlanningCharge), never with a pass; an old record's planning,
     * debited with the session's first pass ($withPlanning), is booked with that pass, as it was.
     */
    public function passRecord(string $datasetId, string $guardId, string $phase, bool $withPlanning = false): int
    {
        $g = $this->guard($datasetId, $guardId);
        return $g->spentIn($phase) + ($withPlanning && $phase === 'pass:1' ? $g->spentIn('planning') : 0);
    }

    public function hasGuard(string $datasetId, string $searchId): bool
    {
        return SpendGuard::existsFor($this->storageDir, $datasetId, $searchId);
    }

    /** The rate of $ds's account now (null: none, or it cannot be read). */
    public function rate(Dataset $ds): ?CreditRate
    {
        try {
            return $this->rates?->forDataset($ds);
        } catch (\Throwable) {
            return null;
        }
    }

    public function budgets(): ?PassBudgets { return $this->budgets; }

    public function worst(): WorstCost { return $this->worst ?? WorstCost::installed(); }

    /** @return \Closure(int): bool */
    public function alive(): \Closure { return $this->alive; }

    /**
     * Whether process $pid exists and still runs (a pid of 0 or less never does). One that ended but was not reaped (a zombie:
     * the fold process or a pass worker a web request started, which the FPM worker never waits for, after a fatal error)
     * is gone: every wait on a live process (a fold's claim, a pass end's mark) would otherwise last to its idle limit.
     */
    public static function processAlive(int $pid): bool
    {
        if ($pid <= 0) { return false; }
        if (self::zombie($pid)) { return false; }
        if (function_exists('posix_kill')) { return @posix_kill($pid, 0) || (function_exists('posix_get_last_error') && posix_get_last_error() === 1); }
        return is_dir('/proc/' . $pid);
    }

    /** Whether $pid ended and waits to be reaped (its state in /proc/<pid>/stat is Z); false where there is no /proc. */
    private static function zombie(int $pid): bool
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (!is_string($stat) || ($end = strrpos($stat, ')')) === false) { return false; }
        return substr($stat, $end + 2, 1) === 'Z';   // "pid (name) S ...": the state follows the name's closing parenthesis
    }
}
