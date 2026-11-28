<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Harvester\Domain\{Run, RunStatus};

/**
 * The rows the plan card's estimate divides by (PlanEstimate's supply): what this search's own runs measured once it has
 * run, else the plan's guess (its feasibility's supplyRange), never more than the rows still wanted.
 *
 * A plan's guess counts 8 to 20 rows a source, which a search of 49 sources said as "392 to 980 rows expected" after two
 * runs that found 38 and 22: the measured runs say better. Their rows a credit (new rows over what the run cost, in the
 * edition's units: SpendSummary's run figures) times the credits the estimate spends (what finishing takes, else the
 * next run) give the rows, the fewest from the dearest run and the most from the cheapest, so the card's three figures
 * still add up (PlanEstimate: a row's cost is those credits over these rows). Unpriced figures (hosted AI with no price)
 * leave the AI out of the credits: then the runs' own rows are the range, once a run.
 */
final class ExpectedRows
{
    /** The latest runs that measure the next: older ones read sources the plan has since used up. */
    public const MEASURED_RUNS = 3;

    /**
     * @param array<string, mixed> $planned the plan's guess, ['min' => int, 'max' => int] (may be empty)
     * @param list<array{rows: int, credits: int, unpriced: bool}> $measured this search's finished runs, oldest first: their new
     *        rows and what each cost in the edition's units
     * @param ?SpendFigure $over what the estimate spends (SpendSummary's finish, else its next run); null when none
     * @param int $overRuns the runs it takes (1 for the next run alone)
     * @param ?int $wanted the rows still wanted (the row limit less the rows found), null with no row limit
     * @param float $share the share of that work the run reads before its time limit (Estimates: to_finish.in_time), 1 for all
     *        of it: the rows of the share it reads
     * @return array{min?: int, max?: int} empty when nothing is expected to be said
     */
    public static function of(array $planned, array $measured, ?SpendFigure $over, int $overRuns, ?int $wanted, float $share = 1.0): array
    {
        $runs = array_slice(array_values(array_filter($measured, static fn(array $m): bool => (int) $m['credits'] > 0)), -self::MEASURED_RUNS);
        if ($runs !== []) {
            $priced = $over !== null && !$over->unpriced && array_filter($runs, static fn(array $m): bool => (bool) $m['unpriced']) === [];
            if ($priced) {
                $rates = array_map(static fn(array $m): float => max(0, (int) $m['rows']) / (int) $m['credits'], $runs);
                $range = [(int) floor($over->credits * min($rates)), (int) ceil($over->credits * max($rates))];
            } else {
                $rows = array_map(static fn(array $m): int => max(0, (int) $m['rows']), $runs);
                $range = [min($rows) * max(1, $overRuns), max($rows) * max(1, $overRuns)];
            }
        } elseif ((int) ($planned['max'] ?? 0) > 0) {
            $range = [max(0, (int) ($planned['min'] ?? 0)), (int) $planned['max']];
        } else {
            return [];
        }
        $share = max(0.0, min(1.0, $share));
        if ($share < 1.0) { $range = [(int) round($range[0] * $share), (int) round($range[1] * $share)]; }
        if ($wanted !== null) {
            $wanted = max(0, $wanted);
            $range = [min($range[0], $wanted), min($range[1], $wanted)];
        }
        return ['min' => $range[0], 'max' => $range[1]];
    }

    /**
     * The measured runs of a search: finished runs (not live, not queued) that read pages, oldest first, with their new
     * rows (the run summary's newRows) and their cost from the spend summary's figure of that run.
     *
     * @param list<Run> $runs
     * @return list<array{rows: int, credits: int, unpriced: bool}>
     */
    public static function measured(array $runs, SpendSummary $s): array
    {
        usort($runs, static fn(Run $a, Run $b): int => [$a->cycle, (string) $a->startedAt] <=> [$b->cycle, (string) $b->startedAt]);
        $out = [];
        foreach ($runs as $r) {
            if (!in_array($r->status, [RunStatus::Complete, RunStatus::Halted], true) || (int) ($r->summary['pages'] ?? 0) <= 0) { continue; }
            $f = $s->runs[$r->id] ?? null;
            if (!$f instanceof SpendFigure || $f->live) { continue; }
            $out[] = ['rows' => (int) ($r->summary['newRows'] ?? 0), 'credits' => $f->credits, 'unpriced' => $f->unpriced];
        }
        return $out;
    }
}
