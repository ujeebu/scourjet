<?php
namespace App\Lib\Harvester\Money;

/**
 * What a search made over the API may spend on its planning, in credits, kept on its limits as
 * planning_budget {hard, soft}. hard: the guard's planning grant, never crossed (on the account
 * path ScourJet's own planning allowance, api.planning_allowance_usd at the account's rate; with a
 * paid run, its cap). soft: once the planning's recorded spend reaches it, planning stops with
 * planning_failed (a paid run's planning reserve); null: none.
 */
final readonly class PlanningBudget
{
    public function __construct(public int $hardCredits, public ?int $softCredits) {}

    /** @param mixed $a the limits' planning_budget */
    public static function fromLimit(mixed $a): ?self
    {
        if (!is_array($a) || !is_numeric($a['hard'] ?? null)) { return null; }
        return new self(max(0, (int) $a['hard']), is_numeric($a['soft'] ?? null) ? max(0, (int) $a['soft']) : null);
    }

    /** @return array{hard: int, soft: ?int} */
    public function toArray(): array
    {
        return ['hard' => $this->hardCredits, 'soft' => $this->softCredits];
    }
}
