<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, Run};
use App\Lib\Harvester\Steering\PassSelfCheck;

/**
 * The planner's self-check after a search's first pass (PassSelfCheck), applied to the passes
 * that follow and kept in the dataset's stats.self_check with the engine's note ("Adjusted after
 * pass 1: …") and what each adjustment changed, so it can be undone and said (AdjustedRules, which
 * keeps the record of the search before when the next one's comes):
 * - lower_host: the host is lowered in the frontier for LOWERED (read last, never blocked);
 * - detail_fields: the fields are read from the host's own pages (held in the frontier);
 * - add_queries: the searches join the approved plan (provenance self_check).
 *
 * It changes no limit and starts nothing: the next pass is decided by SearchLoop as before (the
 * caps, and the approval threshold that asks before crossing it), and any read it adds is a
 * read within them. The LLM call is skipped (the findings are taken as they are) when the LLM
 * budget is spent, and recorded as LLM spend of the pass it checked. It runs once per search.
 */
final class SelfCheck
{
    /** Why a host is lowered in the frontier (Frontier::lower). */
    public const LOWERED = 'self_check';

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly PlanWorkflow $plans,
        private readonly FrontierService $frontiers,
        private readonly PassSelfCheck $check,
        private readonly ?LlmBudget $llmBudget = null,
        private readonly ?BudgetLedger $ledger = null,
        private readonly ?\App\Lib\Harvester\Repository\SteeringProfileRepository $steering = null,
        /** Where the adjustments wait for the person when strategy_approval is on (null: applied as before). */
        private readonly ?StrategyProposals $proposals = null,
    ) {}

    /**
     * What the search is for, given to the self-check (relation_direction on; [] off, so it asks as before): what one row is
     * and what makes it in scope (Judge\KindCheck::resolved), the relation of another kind its rows are asked by, and the
     * person's steering (their notes as written, the guidance read from them).
     *
     * @return array{one_row_is?: string, in_scope?: string, relation?: array, steering?: array}
     */
    private function searchContext(Dataset $ds): array
    {
        if (!\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Understanding\Assignment::SWITCH)) { return []; }
        $resolved = \App\Lib\Harvester\Judge\KindCheck::resolved($ds->sources);
        $profile = $this->steering !== null ? \App\Lib\Harvester\Steering\SteeringProfile::forPass($this->steering, $ds->id) : null;
        // Only a search asked by a relation of another kind, or one the person steered with a note, is told more: any other
        // asks as before, so the recorded self-checks of the frozen searches still answer with the switch on.
        if (($resolved['relation'] ?? []) === [] && ($profile === null || $profile->notes === [])) { return []; }
        return array_filter([
            'one_row_is' => $resolved['kind'],
            'in_scope' => $resolved['criteria'],
            'relation' => $resolved['relation'] ?? [],
            'steering' => $profile !== null ? array_filter(['notes' => $profile->notes, 'guidance' => $profile->guidance], static fn($v): bool => $v !== '' && $v !== []) : [],
        ], static fn($v): bool => $v !== '' && $v !== []);
    }

    /**
     * After a finished pass: when it is its search's first (not a fill-only pass, and the search
     * not checked yet), check it and apply the adjustments. Returns stats.self_check as saved,
     * or null when this pass is not checked.
     */
    public function afterPass(Run $run): ?array
    {
        $searchId = $run->summary['search_id'] ?? null;
        if (!is_string($searchId) || $searchId === '' || is_array($run->summary['fill'] ?? null)) { return null; }
        // A first look is no pass of the run: nothing is adjusted for "the next run" after it (a production search of
        // 2026-11-29: its look's self-check showed as a run 2 change and stayed after the search was cancelled).
        if (FirstLook::isPass($run)) { return null; }
        $ds = $this->records->get($run->datasetId);
        // After the session's first pass of the run, its first looks aside.
        $before = array_diff(array_map('strval', array_keys((array) ($ds->search['passLog'] ?? []))), array_map('strval', (array) ($ds->search['sample']['looks'] ?? [])));
        if (($ds->search['id'] ?? null) !== $searchId || $before !== []) { return null; }
        if (($ds->stats['self_check']['search_id'] ?? null) === $searchId) { return null; }
        \App\Lib\Harvester\Campaign\StepStarted::say('Reviewing the first run');   // its AI weighs what the run found
        $plan = $this->plans->approvedPlan($ds->id);
        if ($plan === null) { return null; }

        // A query planned with its own search type ({query, params}) is its words.
        $queries = array_values(array_filter(array_map(static fn($q): string => is_array($q) ? (string) ($q['query'] ?? '') : (string) $q,
            (array) ($plan->body['queries'] ?? [])), 'strlen'));
        $summary = PassSelfCheck::summarize($ds->schema, $this->rows->rows($ds->id), $this->frontiers->frontier($ds->id), (array) ($ds->stats['relevance'] ?? []), $queries);
        $check = $this->llmBudget?->reason($ds->id) !== null ? new PassSelfCheck() : $this->check;
        $proposal = $check->propose($ds->objective, $summary, $this->searchContext($ds));
        if (isset($proposal['error'])) { error_log('SJ self-check LLM failed for ' . $ds->id . ': ' . $proposal['error']); }
        // The call is LLM spend of the pass it checked ($1 = 1000 ledger credits, as a run's).
        $this->ledger?->recordLlmSpend($ds->id, $run->id, (float) ($proposal['llm_usd'] ?? 0.0) * 1000.0);

        // strategy_approval or change_cards on: the adjustments wait for the person, one proposal each (a search each), and
        // nothing is applied now (StrategyProposals::betweenRuns).
        if ($this->proposals !== null && StrategyProposals::betweenRuns()) {
            $items = [];
            foreach ($proposal['adjustments'] as $a) {
                foreach (match ($a['kind']) {
                    'add_queries' => array_map(static fn(string $q): array => ['kind' => 'add_query', 'query' => $q], array_values(array_diff((array) $a['queries'], $queries))),
                    'lower_host' => [['kind' => 'lower_host', 'host' => $a['host']]],
                    'detail_fields' => [['kind' => 'detail_fields', 'host' => $a['host'], 'fields' => $a['fields']]],
                    default => [],
                } as $item) {
                    $items[] = $item + ['why' => (string) ($a['why'] ?? ''), 'source' => 'self_check'];
                }
            }
            $added = $this->proposals->propose($ds->id, $items);
            $record = [
                'search_id' => $searchId, 'pass' => 1, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'used_llm' => $proposal['used_llm'],
                'findings' => array_map(static fn(array $c): array => array_diff_key($c, ['rank' => true]), $proposal['candidates']),
                'adjustments' => [], 'proposed' => array_column($added, 'id'),
                'note' => $added !== [] ? 'Proposed after pass 1: ' . count($added) . (count($added) === 1 ? ' change' : ' changes') . ' for you to accept or skip.' : '',
                'undone' => false,
            ];
            $this->records->patch($ds->id, static fn(Dataset $d): array => ['stats' => AdjustedRules::keep($d->stats, $record)]);
            return $record;
        }

        $applied = [];
        $lower = [];
        foreach ($proposal['adjustments'] as $a) {
            if ($a['kind'] === 'lower_host') {
                $lower[] = $a['host'];
                $applied[] = $a;
            } elseif ($a['kind'] === 'detail_fields') {
                $held = $this->frontiers->holdDetailFields($ds->id, $a['host'], $a['fields']);
                if ($held !== []) { $applied[] = ['fields' => $held] + $a; }
            } elseif ($a['kind'] === 'add_queries') {
                $current = $this->plans->approvedPlan($ds->id);
                if ($current === null) { continue; }
                $have = array_values(array_map('strval', (array) ($current->body['queries'] ?? [])));
                $new = array_values(array_diff($a['queries'], $have));
                if ($new === []) { continue; }
                $this->plans->editPlan($current->id, array_replace($current->body, ['queries' => array_merge($have, $new)]), 'self_check');
                $applied[] = ['queries' => $new] + $a;
            }
        }
        if ($lower !== []) { $this->frontiers->lowerHosts($ds->id, self::LOWERED, $lower); }

        $record = [
            'search_id' => $searchId,
            'pass' => 1,
            'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            'used_llm' => $proposal['used_llm'],
            'findings' => array_map(static fn(array $c): array => array_diff_key($c, ['rank' => true]), $proposal['candidates']),
            'adjustments' => $applied,
            'note' => $applied !== [] ? PassSelfCheck::note(1, $applied) : '',
            'undone' => false,
        ];
        $this->records->patch($ds->id, static fn(Dataset $d): array => ['stats' => AdjustedRules::keep($d->stats, $record)]);
        return $record;
    }

    /** Take back the adjustments made after pass 1. False when there is nothing to undo. */
    public function undo(string $datasetId): bool
    {
        $record = (array) ($this->records->get($datasetId)->stats['self_check'] ?? []);
        if (($record['adjustments'] ?? []) === [] || !empty($record['undone'])) { return false; }
        foreach ($record['adjustments'] as $a) {
            if ($a['kind'] === 'detail_fields') {
                $this->frontiers->holdDetailFields($datasetId, $a['host'], $a['fields'], true);
            } elseif ($a['kind'] === 'add_queries') {
                $current = $this->plans->approvedPlan($datasetId);
                if ($current === null) { continue; }
                $left = array_values(array_diff(array_map('strval', (array) ($current->body['queries'] ?? [])), $a['queries']));
                $this->plans->editPlan($current->id, array_replace($current->body, ['queries' => $left]), 'user');
                // Their cursors (tagged by the searches' text, recorded with the adjustment) and the
                // listings only they led to, not read yet, leave the frontier, even a running pass's.
                $this->frontiers->dropQueries($datasetId, $a['queries']);
            }
        }
        $this->frontiers->lowerHosts($datasetId, self::LOWERED, []);
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [
            'self_check' => array_replace((array) ($d->stats['self_check'] ?? []), ['undone' => true, 'undone_at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]),
        ])]);
        return true;
    }
}
