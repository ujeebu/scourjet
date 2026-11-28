<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Run;

/**
 * The record of the changes applied to a search's plan for its next run, kept on its stats as plan_change_applied
 * {from_plan, to_plan, run, changes, at}: the plan before and after (an applied change that makes no version, as a site read
 * last, has the same plan on both sides), the run that starts with it, and each change as a line of the card's changes
 * (PlanCard::changes: key, what, from, to, detail). A change read in the person's words (PlanChange) and the planner's
 * proposals the person applies (StrategyProposals) both keep it, so the plan card says what changed since the last plan.
 * Two changes applied for the same run, one on the other's plan, are one record, their lines in the order they were applied.
 */
final class AppliedChange
{
    /** Where the record is kept on the search's stats. */
    public const KEY = 'plan_change_applied';

    /**
     * The record of $changes applied for run $run, from plan $fromPlan to $toPlan, made one with $previous (the record kept now)
     * when that was applied for the same run and ends on $fromPlan.
     *
     * @param list<array{key: string, what: string, from: string, to: string, detail: list<string>}> $changes
     * @return array{from_plan: ?string, to_plan: ?string, run: int, changes: list<array<string, mixed>>, at: string}
     */
    public static function record(?string $fromPlan, ?string $toPlan, int $run, array $changes, mixed $previous = null): array
    {
        $after = is_array($previous) && (int) ($previous['run'] ?? 0) === $run && ($previous['to_plan'] ?? null) === $fromPlan;
        return ['from_plan' => $after ? ($previous['from_plan'] ?? $fromPlan) : $fromPlan, 'to_plan' => $toPlan, 'run' => $run,
            'changes' => [...($after ? array_values((array) ($previous['changes'] ?? [])) : []), ...array_values($changes)],
            'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
    }

    /** $stats with the record of $changes kept (record()). @param array<string, mixed> $stats @param list<array<string, mixed>> $changes @return array<string, mixed> */
    public static function kept(array $stats, ?string $fromPlan, ?string $toPlan, int $run, array $changes): array
    {
        return array_replace($stats, [self::KEY => self::record($fromPlan, $toPlan, $run, $changes, $stats[self::KEY] ?? null)]);
    }

    /** The run a change applied now is for: the one after the newest (a run that goes on keeps its own plan). @param list<Run> $runs */
    public static function nextRun(array $runs): int
    {
        return ($runs !== [] ? max(array_map(static fn(Run $r): int => $r->cycle, $runs)) : 0) + 1;
    }
}
