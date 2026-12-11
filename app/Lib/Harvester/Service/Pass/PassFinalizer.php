<?php
namespace App\Lib\Harvester\Service\Pass;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, Run, RunStatus};
use App\Lib\Harvester\Repository\RunRepository;
use App\Lib\Harvester\Service\DatasetRecords;
use App\Lib\Harvester\Validators\RuleBreaker;

/**
 * A finished pass that was not cancelled: its provider credits counted once (the executor's
 * tally, a closing cost line for what came after the last event), its stop reason and status,
 * its summary, the dataset's stats over the whole dataset, and the notification of a run that is
 * not a pass of a search (SearchLoop announces a search once it ends).
 */
final class PassFinalizer
{
    /** Stop reasons that make a run Halted: it stopped early, yet keeps its summary and rows. */
    private const HALTED = ['max_credits', 'credit_cap', 'deadline', 'unproductive_sources', 'ai_refused', 'ai_unavailable'];

    /**
     * The engine's stops that say only that nothing more was read or found (never a limit, a halt or a target): a pass that
     * stopped so with nothing to show while the AI provider failed its reads ends ai_unavailable instead (aiUnavailable()).
     */
    private const NOTHING_MORE = ['no_moves', 'deadline', 'unproductive_sources', 'max_iterations', 'complete', 'fill_complete'];

    /** The engine's stops a refusal of the AI provider never hides: the row target met, a credit limit reached. */
    private const LIMITS = ['target_rows', 'max_credits', 'credit_cap'];

    public function __construct(
        private readonly RunRepository $runs,
        private readonly DatasetRecords $records,
        private readonly ?\App\Lib\Notify\NotificationService $notifier = null,
    ) {}

    /**
     * Either edition: the AI provider was down for the pass (the executor's aiUnavailable `down`: it failed the pass's reads
     * more often than it answered its AI calls, or the discovery breaker tripped; an outage, a rate limit, no connection, a
     * refusal: Llm\AiProviderFailure), and the pass added no row and filled no field before it stopped for want of anything more
     * (NOTHING_MORE). It is no pass without progress: it ends halted, ai_unavailable, and its search stops so and runs again
     * (SearchLoop), never used up. A pass the provider served, that met a failure now and then, is a pass as any other.
     *
     * @param array<string,mixed> $result
     */
    private static function aiUnavailable(array $result, string $stop, PassRowWriter $rows): bool
    {
        $ai = $result['aiUnavailable'] ?? null;
        if (!is_array($ai) || !in_array($stop, self::NOTHING_MORE, true)) { return false; }
        $failures = (int) ($ai['failures'] ?? 0);
        $down = (bool) ($ai['down'] ?? $failures > (int) ($ai['served'] ?? 0));
        return $failures > 0 && $down && $rows->newRows === 0 && $rows->filled === 0;
    }

    /**
     * @param array<string,mixed> $result the executor's result
     * @param ?int $monthLeft what the monthly credit cap left the pass (null: no monthly cap)
     */
    public function finish(Run $run, Dataset $ds, array $result, PassEventLog $log, PassRowWriter $rows, ?int $monthLeft): Run
    {
        // What the evidence gate dropped and re-cited, in one line (evidence_gate).
        if (($line = $rows->evidenceTally?->line() ?? '') !== '') {
            $log->record(\App\Lib\Harvester\Domain\RunStage::Score, 'notice', $line, 0.0, ['evidence' => true]);
        }
        $log->closeAt((float) ($result['credits'] ?? 0.0));
        $spent = $log->spent();
        $stop = (string) ($result['stopReason'] ?? 'complete');
        // The pass stopped at what the monthly cap left it: the monthly cap halted it.
        if ($monthLeft !== null && $stop === 'max_credits' && $spent >= $monthLeft) {
            $stop = 'credit_cap';
        }
        // Hosted: the AI provider refused ScourJet during the pass (AiRefusal): whatever the engine said after it (its halt, or
        // nothing left to read once no page could be read), the pass was cut short by the provider, never complete.
        // A limit it reached stands (its row target met, a credit limit): the refusal is said beside it (aiRefused below).
        $engineStop = $stop;
        if (!empty($result['aiRefused']) && !in_array($stop, self::LIMITS, true)) {
            $stop = 'ai_refused';
        } elseif (empty($result['aiRefused']) && self::aiUnavailable($result, $stop, $rows)) {
            $stop = 'ai_unavailable';
        }
        // 'unproductive_sources' (the plateau-tolerance halt) is Halted too, so the UI shows an
        // early stop the user should know about, not a clean finish.
        $status = in_array($stop, self::HALTED, true) ? RunStatus::Halted : RunStatus::Complete;
        $summary = [
            'newRows'    => $rows->newRows,
            'credits'    => $spent,
            'avgQuality' => $rows->avgQuality(),
            'merged'     => $rows->merged,
            'filled'     => $rows->filled,
            'pages'      => (int) ($result['pages'] ?? 0),
            'detailPages' => (int) ($result['detailPages'] ?? 0),
            'stopReason' => $stop,
        ] + ($stop !== $engineStop ? ['engineStopReason' => $engineStop] : []) + [   // the engine's own stop, when the AI provider's was said instead
            // The AI cost the pass spent, in US dollars: the search's approval asks on it (SearchLoop).
            'llmUsd'     => round((float) ($result['llmUsd'] ?? ((float) ($result['llmCredits'] ?? 0.0)) / 1000.0), 6),
            // Source diagnostics from the engine (bot-walled/empty hosts), so the next cycle's
            // review can route around them; seed productivity explains a plateau halt.
            // Values read from a page that did not show them, per host (kept, flagged unverified).
            // What the evidence gate kept, re-cited and dropped per column (evidence_gate).
            'retrospective' => ($rows->unverified !== [] ? ['unverified' => $rows->unverified] : [])
                + ($rows->evidenceTally !== null && $rows->evidenceTally->any() ? ['evidence' => $rows->evidenceTally->summary()] : []) + [
                'source_diagnostics' => (array) ($result['sourceDiagnostics'] ?? []),
                'seed_productivity'  => (array) ($result['seedProductivity'] ?? []),
            ],
        ];
        if (is_string($result['zeroPages'] ?? null) && $result['zeroPages'] !== '') {
            $summary['zeroPages'] = $result['zeroPages'];   // why the pass read no page, in plain words
        }
        if (!empty($result['unreadDocuments'])) {
            // type => documents the pass saw but could not read, and how many were rows' pages with empty columns
            $summary['unreadDocuments'] = (array) $result['unreadDocuments'];
        }
        if (is_array($result['leads'] ?? null)) {
            $summary['leads'] = (array) ($result['leads']['counts'] ?? []);   // open, new and confirmed leads (entries only named)
        }
        if (is_array($result['outOfTime'] ?? null)) {
            $summary['outOfTime'] = (array) $result['outOfTime'];   // ran out of time with leads open and credits left: no finished look (CS35)
        }
        if (!empty($result['rowFates'])) {
            $summary['retrospective']['row_fates'] = (array) $result['rowFates'];   // what became of the rows past the gate, per cause (Campaign\RowFates)
        }
        if (is_array($result['v2'] ?? null)) {
            $summary['retrospective']['v2'] = (array) $result['v2'];   // engine v2: the stop rule and each family's numbers (Engine\Run\ActionLoop)
        }
        if (!empty($result['recipes'])) {
            $summary['recipes'] = (array) $result['recipes'];   // what the learned recipes did (EngineRunExecutor::recipeSummary)
        }
        if (!empty($result['aiCapReached'])) {
            $summary['aiCapReached'] = true;   // hosted: the pass stopped at the AI cap of one pass (SearchLoop stops the search)
        }
        if (!empty($result['aiRefused'])) {
            $summary['aiRefused'] = true;   // hosted: the AI provider refused ScourJet's key (SearchLoop stops the search)
        }
        if (is_array($result['aiUnavailable'] ?? null)) {
            $summary['aiUnavailable'] = (array) $result['aiUnavailable'];   // the reads the AI provider could not serve, beside the sources' own failures
        }
        if (!empty($result['keyCapReached'])) {
            $summary['keyCapReached'] = true;   // hosted: the gateway said the account's key reached its monthly cap (SearchLoop stops the search)
        }
        if (!empty($result['providers'])) {
            // Each page and search provider's calls and dollars at the plan's rates, by connection (apart from Ujeebu's credits).
            $summary['providers'] = (array) $result['providers'];
        }
        if ((int) ($result['dataApiCredits'] ?? 0) > 0) {
            // The credits of its data API calls, within its credits (the edition's price; hosted, debited apart: Edition\BillingLedger).
            $summary['dataApiCredits'] = (int) $result['dataApiCredits'];
        }
        // What the run was started with that later steps read: its search, a fill-only pass's fields, and, for a search with
        // an allowance only, its spend guard's phase and the key whose ledger it books to; whether it is its search's first look.
        // And who ends it (PassEnd: its fold is its own until it is done).
        foreach (['search_id', 'fill', 'guard_phase', 'guard_id', 'key_id', 'ledger_entry', \App\Lib\Harvester\Service\FirstLook::RUN_KEY, \App\Lib\Harvester\Service\Pass\PassEnd::KEY] as $k) {
            if (isset($run->summary[$k])) { $summary[$k] = $run->summary[$k]; }
        }
        $run = $run->with([
            'status'     => $status,
            'haltReason' => $status === RunStatus::Halted ? $stop : null,
            'finishedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            'summary'    => $summary,
        ]);
        $this->runs->save($run);

        // Dataset stats reflect the WHOLE dataset, not just this cycle, so an empty or plateau
        // cycle never wipes cumulative quality or credits (the run summary keeps this cycle's own).
        $this->records->update($ds->id, ['status' => DatasetStatus::Complete]);
        if (is_array($result['leads'] ?? null)) {
            // The leads not yet confirmed stay on the dataset: the workbook counts them, the next pass follows them.
            $leads = ['items' => array_values((array) ($result['leads']['items'] ?? [])), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
            $leads['count'] = count($leads['items']);
            $this->records->patch($ds->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['leads' => $leads])]);
        }
        if (!empty($result['searchTypes'])) {
            // What each search type's results resolved to in this dataset: a type that gave the entity's own pages is kept (passSources).
            $seen = (array) $result['searchTypes'];
            $this->records->patch($ds->id, static function (Dataset $d) use ($seen): array {
                $all = (array) ($d->stats['search_types'] ?? []);
                foreach ($seen as $type => $c) {
                    foreach ((array) $c as $outcome => $n) { $all[$type][$outcome] = (int) ($all[$type][$outcome] ?? 0) + (int) $n; }
                }
                return ['stats' => array_replace($d->stats, ['search_types' => $all])];
            });
        }
        if (!empty($result['addColumns'])) {
            // The qualifiers of the item the request names are the dataset's columns from now on.
            $add = (array) $result['addColumns'];
            $this->records->patch($ds->id, static function (Dataset $d) use ($add): array {
                $have = array_map(static fn($f): string => strtolower((string) ($f['name'] ?? '')), $d->schema);
                return ['schema' => [...$d->schema, ...array_values(array_filter($add, static fn(array $f): bool => !in_array(strtolower((string) $f['name']), $have, true)))]];
            });
        }
        if (is_array($result['planItem'] ?? null)) {
            // The item only the plan named: the dataset's from now on, so the pass end's cuts (a different item, another
            // condition) and the next passes read the item the pass read by. Never over an item the dataset names.
            $item = (array) $result['planItem'];
            $this->records->patch($ds->id, static fn(Dataset $d): array => is_array($d->sources['item'] ?? null) ? [] : ['sources' => $d->sources + ['item' => $item]]);
        }
        if (!empty($result['rulesOff'])) {
            // A plan-written rule that rejected almost every value read stays off for the dataset.
            $off = (array) $result['rulesOff'];
            $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
            $this->records->patch($ds->id, static fn(Dataset $d): array => ['schema' => RuleBreaker::switchOff($d->schema, $off, $at)]);
            $summary['rulesOff'] = $off;
            $run = $run->with(['summary' => $summary]);
            $this->runs->save($run);
        }
        $this->records->reconcileRowStats($ds->id);

        // Notify per the workspace's settings (best-effort; no-op if unconfigured).
        if (!isset($run->summary['search_id'])) {
            $event = $status === RunStatus::Halted ? 'cap_halt' : 'run_complete';
            $this->notifier?->notifyRunEvent($event, $ds->toArray(), $run->toArray());
        }
        return $run;
    }
}
