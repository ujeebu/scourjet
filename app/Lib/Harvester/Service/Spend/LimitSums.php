<?php
namespace App\Lib\Harvester\Service\Spend;

/**
 * A run's sums against a search's credit limit, as LimitCredits counts them: what the search spent so far, what that comes to
 * with the run, and the limit itself. The gate asks before the run when it goes past the limit; the pending decision keeps
 * the figures it compared (pending.limit), which the limit decision says (LimitDecision). $withoutAi: hosted, the balance
 * could not be read, so the sums are the page credits alone (the decision says that the AI is not counted). $held: the
 * credits of $spent whose debits are held until Ujeebu confirms them, which the header leaves out until then (the decision
 * says the header's spent and these apart). $planning: the credits of the search session's planning, which the header shows
 * and no limit counts (LimitCredits), so the decision says its spent is besides planning.
 */
final readonly class LimitSums
{
    public function __construct(public float $spent, public float $with, public float $cap, public bool $withoutAi = false, public float $held = 0.0, public float $planning = 0.0) {}

    /** Whether the run takes the search past its limit (at it is within). */
    public function past(): bool
    {
        return $this->with > $this->cap;
    }

    /**
     * The figures as the pending decision keeps them: whole credits, rounded as the limit decision shows credits, without_ai
     * when the AI is not in them, held when some of what was spent is not charged yet, and planning when the session's
     * planning was left out of them.
     *
     * @return array{spent: int, with: int, cap: int, without_ai?: true, held?: int, planning?: int}
     */
    public function toArray(): array
    {
        $held = (int) round($this->held);
        $planning = (int) round($this->planning);
        return ['spent' => (int) round($this->spent), 'with' => (int) round($this->with), 'cap' => (int) round($this->cap)]
            + ($this->withoutAi ? ['without_ai' => true] : []) + ($held > 0 ? ['held' => $held] : []) + ($planning > 0 ? ['planning' => $planning] : []);
    }
}
