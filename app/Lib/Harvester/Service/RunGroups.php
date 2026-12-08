<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, Run};
use App\Lib\Harvester\Service\Spend\SearchSpend;

/**
 * Details, Runs: the dataset's runs (the engine's passes, each by its number on screen: its cycle), grouped by the start
 * they belong to (the search, summary.search_id: a start, a Find more, a scheduled repeat), newest first; the runs from
 * before searches form one "Earlier runs" group.
 *
 * A run that looked for more rows with the rules the self-check adjusted after the run before it says so, for good, with
 * what changed (AdjustedRules::byRun).
 *
 * Each run says what it spent in the words of the one spend truth (SearchSpend: SpendSummary over the ledger and the
 * pricing the composition root gives it, SpendRoot): the figure its block in the command center says, the run going on
 * now so far, from its own events as the page follows it (Workbook::livePass).
 */
final class RunGroups
{
    public function __construct(private readonly RunService $svc, private readonly SearchSpend $spend) {}

    /**
     * @return list<array{title: string, started: string, current: bool, passes: list<array{id: string, n: int, status: string,
     *   live: bool, date: string, rows: int, confirmed: ?int, spend: string, seconds: ?int, end: string,
     *   adjusted: ?array{after: int, changes: list<string>}}>}> adjusted: the rules it ran with, adjusted after run `after`
     */
    public function of(Dataset $ds): array
    {
        $current = (string) ($ds->search['id'] ?? '');
        $all = $this->svc->runs($ds->id);   // newest first
        // Each run's rows as the table has them (ResultRows), and how many are confirmed: never the leads held past the row
        // limit, nor the rows cut.
        $rows = $this->svc->rows($ds->id, ['includeCut' => true]);
        $found = ResultRows::perRun($all, $rows);
        $confirmed = ResultRows::confirmedPerRun($all, $rows);
        $spend = $this->spentByRun($ds, $all);
        // The run that looked for more rows with the rules the self-check adjusted after the run before it (AdjustedRules).
        $adjusted = AdjustedRules::byRun($ds, $all);
        $groups = [];
        foreach ($all as $r) {
            $sid = (string) ($r->summary['search_id'] ?? '');
            $groups[$sid !== '' ? $sid : '-'][] = $r;
        }
        $out = [];
        foreach ($groups as $key => $runs) {
            $passes = [];
            foreach ($runs as $r) {
                $s = $r->summary;
                $live = in_array($r->status->value, ['running', 'queued'], true);
                $start = $r->startedAt ? strtotime($r->startedAt, Clock::now()) : false;
                $end   = $r->finishedAt ? strtotime($r->finishedAt, Clock::now()) : ($live ? Clock::now() : false);
                $passes[] = [
                    'id'      => $r->id,
                    'n'       => $r->cycle,
                    'status'  => $r->status->value,
                    'live'    => $live,
                    'date'    => $start !== false ? gmdate('M j', $start) : '',
                    'rows'    => (int) ($found[$r->id] ?? 0),
                    'confirmed' => $confirmed[$r->id] ?? null,
                    'spend'   => $spend[$r->id] ?? '',
                    'seconds' => ($start !== false && $end !== false) ? max(0, $end - $start) : null,
                    'end'     => SearchCopy::passEnd($r->haltReason ?? ($s['stopReason'] ?? null), $r->status->value, $s),
                    'adjusted' => $adjusted[$r->id] ?? null,
                ];
            }
            $oldest = end($runs);
            $started = $oldest->startedAt && ($t = strtotime($oldest->startedAt, Clock::now())) !== false ? gmdate('M j', $t) : '';
            // The runs it holds by their numbers, a first look's (0) aside: it is no run of its own.
            $numbers = array_values(array_filter(array_map(static fn(Run $r): int => $r->cycle, $runs), static fn(int $n): bool => $n !== FirstLook::CYCLE));
            $first = $numbers !== [] ? min($numbers) : null;
            $last = $numbers !== [] ? max($numbers) : null;
            $out[] = [
                'title'   => $key === '-' ? 'Earlier runs' : ($first === null ? FirstLook::runName(FirstLook::CYCLE) : ($first === $last ? 'Run ' . $first : 'Runs ' . $first . ' to ' . $last)),
                'started' => $key === '-' ? '' : $started,
                'current' => $key !== '-' && $key === $current,
                'passes'  => $passes,
            ];
        }
        return $out;
    }

    /**
     * What each run spent, in words (SpendSummary::view's runs), the pass going on now from its events.
     * @param list<Run> $runs the dataset's runs, newest first
     * @return array<string, string> run id => its figure
     */
    private function spentByRun(Dataset $ds, array $runs): array
    {
        return $this->spend->of($ds, $runs)->view()['runs'];
    }
}
