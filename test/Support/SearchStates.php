<?php
namespace App\Test\Support;

use App\Lib\Harvester\Domain\{CostEntry, Dataset, DatasetRow, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\Pass\PassEventLog;
use App\Lib\Harvester\Service\RunService;

/**
 * Searches seeded in each state the command center shows, for the browser tests: each returns the dataset id. Rows, runs,
 * events and cost lines are made here, never read from storage/benchmarks. What each search spent is fixed (its runs'
 * lines and the planning AI below), so a test says its words as literals, worked out by hand (preflight C10).
 *
 * $shape changes a seed for a test that needs it, by key; the defaults never change (preflight C31):
 * - every state: `in` (WorkspaceContext, a hosted account's workspace; default WorkspaceContext::default());
 * - ready, cancelled: `columns` (2 or more: name, phone_number, website, address, then detail_N), `supply` ([min, max] of the
 *   plan's reading, default [120, 400]), `cap` (max_rows, default 200), `planningAi` (the AI that planned it, charged
 *   when it was done, in dollars; default none);
 * - planning: `planningAi` (an earlier planning step's AI, charged when it was done: a re-plan going on; default none),
 *   `rows` (the rows an earlier run found, each its fields by column, name and website: a plan made again; default none);
 * - running: `logLines` (run 1's lines in its Log, default 3);
 * - done: `cause` (its stop reason, default max_rows), `lines` ([page credits, AI dollars] of run 1, default [300, 0.12]),
 *   `cut` (rows cut beside the rows kept, default 0), `logLines` (default 3), `request` (the request's words),
 *   `conditions` (list of conditions the request names, joined to its words), `queries` (the plan's searches),
 *   `extraColumns` (schema fields added after the columns), `passes` (a list of [page credits, AI dollars], a run each,
 *   logged by the search as its passes, none of them with pages measured, its totals theirs; default: run 1 of `lines`,
 *   logged by no pass);
 * - waitingDecision: `lines` ([page credits, AI dollars] of run 1, default [300, 0.12]), `ask` (its "ask me past" limit,
 *   default 300), `next` ([page credits, AI dollars] run 2 is estimated at, default [640, 0.31]), `limit` (the sums the run
 *   gate compared, as SearchLoop keeps them in pending.limit: {spent, with, cap}; default none, as a decision saved before the
 *   gate kept them has).
 */
final class SearchStates
{
    /** The plan card's search (PlanCardBrowserTest::ready()): waiting for Proceed, nothing spent. */
    public static function ready(RunService $svc, string $storage, array $shape = []): string
    {
        $names = ['name', 'phone_number', 'website', 'address'];
        $columns = [];
        for ($c = 0; $c < max(2, (int) ($shape['columns'] ?? 2)); $c++) {
            $columns[] = ['name' => $names[$c] ?? 'detail_' . $c, 'type' => 'string'] + ($c === 0 ? ['required' => true] : []);
        }
        $ds = $svc->createCustomDataset(self::in($shape), 'Dentists in Casablanca', $columns);
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => $d->sources + ['location' => 'Casablanca', 'serp_location' => 'Casablanca, Morocco'],
            'budget' => array_replace($d->budget, ['max_rows' => (int) ($shape['cap'] ?? 200)])]);
        [$min, $max] = $shape['supply'] ?? [120, 400];
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, [
            'queries' => ['dentists casablanca', 'dentiste casablanca', 'site:pagesjaunes.ma dentiste casablanca', 'cabinet dentaire casablanca', 'orthodontiste casablanca', 'dental clinic casablanca'],
            'seeds' => ['https://www.dabadoc.com/ma/dentiste/casablanca'], 'entity_type' => 'dentist',
        ], PlanStatus::Draft, [], ['verdict' => 'pass', 'supplyRange' => ['min' => $min, 'max' => $max]], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->searchLoop()->begin($ds->id, [], false, true);
        if (isset($shape['planningAi'])) { self::planningAi($svc, $storage, $ds->id, (float) $shape['planningAi']); }
        return $ds->id;
    }

    /** Waiting with the engine's question before any plan (understand_first), nothing spent. */
    public static function question(RunService $svc, string $storage, array $shape = []): string
    {
        $ds = $svc->createCustomDataset(self::in($shape), 'Companies that use scraping APIs', [['name' => 'company', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']]);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'waiting',
            'pending' => ['question' => ['text' => 'Do you want companies that buy scraping APIs, or that sell them?', 'options' => ['Buyers', 'Sellers']]]])->toArray()]);
        return $ds->id;
    }

    /**
     * Planning, on its sources step; the request's reading so far cost $0.02 of AI, not charged until the step is done
     * (PlanningCharge: a planning's AI is charged when it completes, never while it goes on): nothing spent yet.
     */
    public static function planning(RunService $svc, string $storage, array $shape = []): string
    {
        $ds = $svc->createCustomDataset(self::in($shape), 'Coworking spaces in Lisbon', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']]);
        $now = \App\Lib\Clock::now();
        $s = SearchState::fresh([])->with(['status' => 'planning', 'planner' => ['token' => 'tok', 'pid' => null, 'at' => $now, 'stage' => 'choosing_sources', 'stage_at' => $now, 'review' => true]]);
        $svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        // A re-plan going on: an earlier planning step's AI (`planningAi`, dollars), charged when that step was done.
        if (isset($shape['planningAi'])) { self::planningAi($svc, $storage, $ds->id, (float) $shape['planningAi']); }
        if (isset($shape['rows'])) { self::rows($storage, $ds->id, 1, (array) $shape['rows']); }
        return $ds->id;
    }

    /**
     * Run 1 done (2 rows; 120 page credits, $0.04 of AI and the $0.05 of planning charged with it: a search planned before
     * planning was charged step by step, an old record), run 2 running with 3 events of 5 credits each (credits_total 5, 10,
     * 15; llm_usd 0.01, 0.02, 0.03) and their page lines, as a pass writes them.
     */
    public static function running(RunService $svc, string $storage, array $shape = []): string
    {
        $id = self::withPlan($svc, $storage, 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string', 'required' => true]], $shape);
        $s = SearchState::fresh([])->with(['status' => 'running', 'passes' => 1]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        $now = \App\Lib\Clock::now();
        $r1 = self::run($storage, $id, $s->id, 1, RunStatus::Complete, ['credits' => 120.0, 'llmUsd' => 0.04, 'newRows' => 2], $now - 600, $now - 300);
        self::log($storage, $r1, (int) ($shape['logLines'] ?? 3), 'run one line', $now - 500);
        self::lines($storage, $id, $r1->id, 120.0, 0.04);
        self::oldPlanningAi($svc, $id, 0.05, $s->id, $r1->id);
        self::cost($storage, $id, $r1->id, 'LLM', 'llm:planning', 50.0);
        self::rows($storage, $id, 1, [['name' => 'Clinic A', 'phone' => '+212 522 00 00 01'], ['name' => 'Clinic B', 'phone' => '']]);
        $r2 = self::run($storage, $id, $s->id, 2, RunStatus::Running, [], $now - 20, null);
        $pass = new PassEventLog($r2, new FileRunRepository($storage . '/runs'), new FileRunEventRepository($storage . '/events'), null, new FileCostRepository($storage . '/cost'));
        foreach ([1, 2, 3] as $n) {
            $pass->record(RunStage::Discover, 'progress', 'Reading clinics.example page ' . $n . ': ' . $n . ' new', 5.0, ['credits_total' => 5.0 * $n, 'llm_usd' => round(0.01 * $n, 4)]);
        }
        return $id;
    }

    /** Paused after run 1 (3 rows; 80 page credits, $0.02 of AI). */
    public static function paused(RunService $svc, string $storage, array $shape = []): string
    {
        $id = self::withPlan($svc, $storage, 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']], $shape);
        $s = SearchState::fresh([])->with(['status' => 'paused', 'passes' => 1]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        $r = self::finished($storage, $id, $s->id, ['credits' => 80.0, 'llmUsd' => 0.02, 'newRows' => 3], 3);
        self::lines($storage, $id, $r->id, 80.0, 0.02);
        self::rows($storage, $id, 1, [['name' => 'Padaria A', 'website' => 'https://a.example'], ['name' => 'Padaria B', 'website' => ''], ['name' => 'Padaria C', 'website' => 'https://c.example']]);
        return $id;
    }

    /** Waiting for the OK to go past the credit limit after run 1 (6 rows; 300 page credits, $0.12 of AI), run 2 estimated. */
    public static function waitingDecision(RunService $svc, string $storage, array $shape = []): string
    {
        $id = self::withPlan($svc, $storage, 'Tech conferences in Europe', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'city', 'type' => 'string']], $shape);
        [$page, $ai] = $shape['lines'] ?? [300.0, 0.12];
        [$nextPage, $nextAi] = $shape['next'] ?? [640, 0.31];
        $s = SearchState::fresh(['max_rows' => 400, 'ask_credits' => (int) ($shape['ask'] ?? 300)])->with(['status' => 'waiting', 'passes' => 1, 'credits' => (float) $page,
            'pending' => ['step' => 'Pass 2', 'est_credits' => $nextPage, 'est_ai_usd' => $nextAi, 'est_seconds' => 1320, 'crosses' => 'credits',
                'to_finish' => ['credits' => 1900, 'llm_usd' => 0.9, 'seconds' => 3900, 'passes' => 3, 'within_limits' => true]]
                + (isset($shape['limit']) ? ['limit' => (array) $shape['limit']] : [])]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        $r = self::finished($storage, $id, $s->id, ['credits' => (float) $page, 'llmUsd' => (float) $ai, 'newRows' => 6], 3);
        self::lines($storage, $id, $r->id, (float) $page, (float) $ai);
        self::rows($storage, $id, 1, array_map(static fn(int $i): array => ['name' => 'Conference ' . $i, 'city' => $i % 2 ? 'Lisbon' : ''], range(1, 6)));
        return $id;
    }

    /**
     * Done, run 1 ($rows rows of $columns columns, the second of them filled on every other row, so half are complete;
     * its stop reason max_rows at a row limit of $rows; 300 page credits and $0.12 of AI).
     */
    public static function done(RunService $svc, string $storage, int $rows = 12, int $columns = 4, array $shape = []): string
    {
        $names = ['name', 'phone', 'website', 'address'];
        $schema = [];
        for ($c = 0; $c < max(1, $columns); $c++) { $schema[] = ['name' => $names[$c] ?? 'detail_' . $c, 'type' => 'string'] + ($c === 0 ? ['required' => true] : []); }
        $schema = [...$schema, ...(array) ($shape['extraColumns'] ?? [])];
        $request = (string) ($shape['request'] ?? 'Dental clinics in Casablanca');
        if (($shape['conditions'] ?? []) !== []) { $request .= ' that ' . implode(' and that ', (array) $shape['conditions']); }
        $id = self::withPlan($svc, $storage, $request, $schema, $shape, (array) ($shape['queries'] ?? ['dentists casablanca']));
        $cause = (string) ($shape['cause'] ?? 'max_rows');
        $s = SearchState::fresh(['max_rows' => $rows])->with(['status' => 'done', 'passes' => 1, 'stopReason' => $cause]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        [$page, $ai] = $shape['passes'][0] ?? $shape['lines'] ?? [300.0, 0.12];
        $r = self::finished($storage, $id, $s->id, ['credits' => (float) $page, 'llmUsd' => (float) $ai, 'newRows' => $rows], (int) ($shape['logLines'] ?? 3));
        self::lines($storage, $id, $r->id, (float) $page, (float) $ai);
        if (isset($shape['passes'])) { self::passes($svc, $storage, $id, $s, $r, (array) $shape['passes'], $rows); }
        $made = [];
        for ($i = 1; $i <= $rows; $i++) {
            $fields = [];
            foreach ($schema as $k => $f) { $fields[$f['name']] = $k === 1 && $i % 2 === 1 ? '' : ($k === 0 ? 'Clinic ' . $i : 'Value ' . $k . ' of clinic ' . $i); }
            $made[] = $fields;
        }
        self::rows($storage, $id, 1, $made);
        $cut = [];
        for ($i = 1; $i <= (int) ($shape['cut'] ?? 0); $i++) { $cut[] = ['name' => 'Cut clinic ' . $i]; }
        self::rows($storage, $id, 1, $cut, 'cut');
        return $id;
    }

    /** Stopped by $error after run 1, whose pass failed with 6 rows stored (60 page credits, $0.03 of AI). */
    public static function stopped(RunService $svc, string $storage, string $error = 'worker_died', array $shape = []): string
    {
        $id = self::withPlan($svc, $storage, 'Vegan restaurants in Berlin', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'opening_hours', 'type' => 'string']], $shape);
        $s = SearchState::fresh([])->with(['status' => 'stopped', 'passes' => 1, 'stopReason' => $error, 'error' => $error]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        $now = \App\Lib\Clock::now();
        $r = self::run($storage, $id, $s->id, 1, RunStatus::Failed, ['credits' => 60.0, 'llmUsd' => 0.03, 'newRows' => 6], $now - 900, $now - 600, $error);
        self::log($storage, $r, 3, 'run one line', $now - 800);
        self::lines($storage, $id, $r->id, 60.0, 0.03);
        self::rows($storage, $id, 1, array_map(static fn(int $i): array => ['name' => 'Restaurant ' . $i, 'opening_hours' => $i % 2 ? 'Mon to Fri' : ''], range(1, 6)));
        return $id;
    }

    /** Stopped out of credits after run 1 (4 rows; 100 page credits, $0.01 of AI). */
    public static function outOfCredits(RunService $svc, string $storage, array $shape = []): string
    {
        $id = self::withPlan($svc, $storage, 'Bookshops in Madrid', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']], $shape);
        $s = SearchState::fresh([])->with(['status' => 'stopped', 'passes' => 1, 'stopReason' => 'out_of_credits']);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        $r = self::finished($storage, $id, $s->id, ['credits' => 100.0, 'llmUsd' => 0.01, 'newRows' => 4], 3);
        self::lines($storage, $id, $r->id, 100.0, 0.01);
        self::rows($storage, $id, 1, array_map(static fn(int $i): array => ['name' => 'Libreria ' . $i, 'website' => 'https://l' . $i . '.example'], range(1, 4)));
        return $id;
    }

    /**
     * Stopped because planning failed (the AI did not answer): its $0.01 of AI is not charged (hosted ScourJet's own, an
     * absorbed line), self-hosted the person's own key paid it (a Planning line, as any planning).
     */
    public static function planFailed(RunService $svc, string $storage, array $shape = []): string
    {
        $ds = $svc->createCustomDataset(self::in($shape), 'Vegan restaurants in Berlin with opening hours', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'opening_hours', 'type' => 'string']]);
        $s = SearchState::fresh([])->with(['status' => 'stopped', 'stopReason' => 'llm_unavailable', 'error' => 'planning_failed']);
        $svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        self::planningAi($svc, $storage, $ds->id, 0.01, failed: true, hosted: isset($shape['in']));
        return $ds->id;
    }

    /** Done with no row: run 1 found nothing (40 page credits, no AI). */
    public static function zero(RunService $svc, string $storage, array $shape = []): string
    {
        $id = self::withPlan($svc, $storage, 'Underwater basket weaving clubs in Reykjavik', [['name' => 'club', 'type' => 'string', 'required' => true], ['name' => 'fee', 'type' => 'string']], $shape);
        $s = SearchState::fresh([])->with(['status' => 'done', 'passes' => 1, 'stopReason' => 'sources_exhausted', 'credits' => 40.0]);
        $svc->updateDataset($id, ['search' => $s->toArray()]);
        $r = self::finished($storage, $id, $s->id, ['credits' => 40.0, 'newRows' => 0], 2);
        self::lines($storage, $id, $r->id, 40.0, 0.0);
        return $id;
    }

    /** The plan card's search, cancelled before it ran (Stop on the card: done, stopped by the person, no run, nothing spent). */
    public static function cancelled(RunService $svc, string $storage, array $shape = []): string
    {
        $id = self::ready($svc, $storage, $shape);
        $svc->searchLoop()->stop($id);
        return $id;
    }

    /** $runId's cost lines as a pass writes them: its page credits (one data provider line) and its AI (one LLM line, $1 = 1000). */
    public static function lines(string $storage, string $datasetId, string $runId, float $pageCredits, float $aiUsd): void
    {
        if ($pageCredits > 0.0) { self::cost($storage, $datasetId, $runId, 'ujeebu', 'discover:page', $pageCredits); }
        if ($aiUsd > 0.0) { self::cost($storage, $datasetId, $runId, 'LLM', 'llm:tokens', $aiUsd * 1000.0); }
    }

    // ── Parts ───────────────────────────────────────────────────────────────

    private static function in(array $shape): WorkspaceContext
    {
        return $shape['in'] ?? WorkspaceContext::default();
    }

    /** A dataset with its plan approved. @param list<array<string, mixed>> $schema @param list<string> $queries */
    private static function withPlan(RunService $svc, string $storage, string $request, array $schema, array $shape, array $queries = ['a search of it']): string
    {
        $ds = $svc->createCustomDataset(self::in($shape), $request, $schema);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => $queries, 'entity_type' => 'place'], PlanStatus::Draft, [],
            ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return $ds->id;
    }

    /** A run of $id's search $searchId, saved. */
    private static function run(string $storage, string $id, string $searchId, int $cycle, RunStatus $status, array $summary, int $started, ?int $finished, ?string $halt = null): Run
    {
        $run = new Run(bin2hex(random_bytes(8)), $id, 'plan', $cycle, $status, gmdate('Y-m-d\TH:i:s\Z', $started), $finished !== null ? gmdate('Y-m-d\TH:i:s\Z', $finished) : null,
            ['search_id' => $searchId] + $summary, $halt ?? ($status === RunStatus::Complete ? 'complete' : null));
        (new FileRunRepository($storage . '/runs'))->save($run);
        return $run;
    }

    /** Run 1, finished a quarter of an hour ago, with $logLines lines in its Log. */
    private static function finished(string $storage, string $id, string $searchId, array $summary, int $logLines): Run
    {
        $now = \App\Lib\Clock::now();
        $r = self::run($storage, $id, $searchId, 1, RunStatus::Complete, $summary, $now - 900, $now - 600);
        self::log($storage, $r, $logLines, 'run one line', $now - 800);
        return $r;
    }

    private static function log(string $storage, Run $run, int $lines, string $words, int $at): void
    {
        $events = new FileRunEventRepository($storage . '/events');
        for ($k = 1; $k <= $lines; $k++) {
            $events->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, $events->nextSeq($run->id), gmdate('Y-m-d\TH:i:s\Z', $at + $k), RunStage::Discover, 'progress', $words . ' ' . $k, 0.0, []));
        }
    }

    private static function cost(string $storage, string $id, string $runId, string $provider, string $op, float $credits): void
    {
        (new FileCostRepository($storage . '/cost'))->record(new CostEntry(bin2hex(random_bytes(8)), $id, $runId, $provider, $op, $credits, gmdate('Y-m-d\TH:i:s\Z')));
    }

    /**
     * done()'s `passes`: run 1 ($first, made of the first) and a run more for each pass after it, each with its [page credits,
     * AI dollars] in its summary and its lines, logged by the search $s as its passes (passLog, no pages measured), its
     * totals theirs.
     * @param list<array{0: float, 1: float}> $passes
     */
    private static function passes(RunService $svc, string $storage, string $id, SearchState $s, Run $first, array $passes, int $rows): void
    {
        $now = \App\Lib\Clock::now();
        $log = [];
        foreach (array_values($passes) as $k => [$page, $ai]) {
            $r = $first;
            if ($k > 0) {
                $r = self::run($storage, $id, $s->id, $k + 1, RunStatus::Complete, ['credits' => (float) $page, 'llmUsd' => (float) $ai, 'newRows' => 0], $now - 500, $now - 400);
                self::lines($storage, $id, $r->id, (float) $page, (float) $ai);
            }
            $log[$r->id] = ['rows' => $k === 0 ? $rows : 0, 'credits' => (float) $page, 'seconds' => 0, 'pages' => 0, 'merged' => 0, 'filled' => 0, 'detail_pages' => 0, 'llm_usd' => (float) $ai];
        }
        $svc->updateDataset($id, ['search' => $s->with(['passes' => count($log), 'credits' => array_sum(array_column($log, 'credits')), 'passLog' => $log])->toArray()]);
    }

    /**
     * A planning step's $usd of AI as PlanningCharge records it when the step is done: a Planning line of no run and the step
     * on the dataset (stats.planning_ai, open: the session the search is in counts it). $failed: a planning that failed on our
     * side, hosted ScourJet's own (an absorbed line, no step), self-hosted the person's own bill (as any planning).
     */
    private static function planningAi(RunService $svc, string $storage, string $id, float $usd, bool $failed = false, bool $hosted = false): void
    {
        $step = 'seed' . bin2hex(random_bytes(4));
        $absorbed = $failed && ($hosted || \App\Lib\Account\Edition::isHosted());
        (new FileCostRepository($storage . '/cost'))->record(new CostEntry('ai_planning_' . $step, $id, '', 'LLM', $absorbed ? 'llm:absorbed:planning' : 'llm:planning', $usd * 1000.0, gmdate('Y-m-d\TH:i:s\Z')));
        if ($absorbed) { return; }
        $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['planning_ai' => ['usd' => $usd, 'steps' => [$step => ['usd' => $usd, 'at' => gmdate('Y-m-d\TH:i:s\Z')]]]])]);
    }

    /** An old record's drafting AI, $usd, as PlanWorkflow noted it before planning was charged step by step; charged with $pass when given. */
    private static function oldPlanningAi(RunService $svc, string $id, float $usd, string $searchId, ?string $pass = null): void
    {
        $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['planning' => ['usd' => $usd, 'search' => $searchId, 'at' => gmdate('c')]
            + ($pass !== null ? ['pass' => $pass, 'charged_at' => gmdate('c')] : [])] + ($pass !== null ? ['planning_charged' => [$pass => $usd]] : []))]);
    }

    /** @param list<array<string, string>> $rows the rows' fields */
    private static function rows(string $storage, string $id, int $cycle, array $rows, string $state = 'pending'): void
    {
        $repo = new FileRowRepository($storage . '/rows');
        foreach ($rows as $k => $fields) {
            $rid = RunService::newRowId();
            $repo->save(new DatasetRow($rid, $id, $cycle, $fields, ['host' => 'rows.example', 'url' => 'https://rows.example/' . $k . '-' . substr($rid, 0, 6)], [], 80, $state, $state === 'cut' ? 'Not one asked for' : null, $rid));
        }
    }
}
