<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Money\{ActiveSpendGuard, PlanningBudget, SearchMoney, SpendGuard, SpendRefused};

/**
 * The spend guard a search made over the API is planned inside (PlanWorkflow::planAndBegin): made when its planning starts
 * (open()), kept on its limits from then (guard_id and planning_budget, carried through begin), and the rule planning inside
 * it goes on by (holds()). A search the UI made has none.
 */
final class PlanningGuard
{
    public function __construct(private readonly DatasetRecords $records, private readonly ?SearchMoney $money, private readonly ?SearchLoop $loop = null) {}

    /**
     * The guard a search made over the API is planned in (hold_first_pass, or a planning_budget of its own), made when its
     * planning starts, under the search lock, while $owns (the worker still owns its planning): the planning search's id
     * becomes the guard the search books to from here (guard_id, kept through begin), its planning budget is saved on its
     * limits (on the account path api.planning_allowance_usd at the account's rate, hard, no soft reserve; a paid run states
     * its own), and the guard is granted the budget's hard part the first time (a retry plans within what is left of it).
     * Null for a search the UI made (no guard).
     *
     * @param \Closure(): bool $owns
     * @return ?array{guard: SpendGuard, budget: PlanningBudget, rate: \App\Lib\Harvester\Money\CreditRate}
     * @throws SpendRefused when the account's rate cannot be read (no planning is made without a budget)
     */
    public function open(string $datasetId, \Closure $owns): ?array
    {
        if ($this->money === null) { return null; }
        return SearchLoop::withLockOf($this->loop, $datasetId, function () use ($datasetId, $owns): ?array {
            $state = $this->records->searchState($datasetId);
            if ($state === null || !$owns() || (empty($state->limits['hold_first_pass']) && !isset($state->limits['planning_budget']))) {
                return null;
            }
            $rate = $this->money->rate($this->records->get($datasetId));
            if ($rate === null) {
                throw ActiveSpendGuard::refuse('no rate to convert the planning budget at', ActiveSpendGuard::NO_RATE);
            }
            $budget = PlanningBudget::fromLimit($state->limits['planning_budget'] ?? null)
                ?? new PlanningBudget($rate->credits((float) \App\Lib\Account\Edition::get('api.planning_allowance_usd', 0)), null);
            $limits = array_replace($state->limits, ['planning_budget' => $budget->toArray(), 'guard_id' => SearchMoney::guardId($state)]);
            $this->records->update($datasetId, ['search' => $state->with(['limits' => $limits])->toArray()]);
            $guard = $this->money->guard($datasetId, (string) $limits['guard_id']);
            if ($guard->allowance() === 0 && $guard->spent() === 0) {
                $guard->grant($budget->hardCredits, $rate);
            }
            return ['guard' => $guard, 'budget' => $budget, 'rate' => $rate];
        });
    }

    /**
     * Planning inside its guard goes on only while no step was refused and its recorded spend is under its soft reserve.
     * @param ?array{guard: SpendGuard, budget: PlanningBudget} $guarded
     * @throws SpendRefused
     */
    public static function holds(?array $guarded): void
    {
        if ($guarded === null) { return; }
        if (ActiveSpendGuard::windDown()) {
            throw new SpendRefused('Planning would cross its planning budget.');
        }
        $soft = $guarded['budget']->softCredits;
        if ($soft !== null && $guarded['guard']->spentIn('planning') >= $soft) {
            throw ActiveSpendGuard::refuse('planning reached its reserve of ' . $soft . ' credits', ActiveSpendGuard::RESERVE);
        }
    }
}
