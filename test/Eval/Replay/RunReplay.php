<?php
namespace App\Test\Eval\Replay;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{DatasetRow, Run};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay, TaphraLlm};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileDatasetRepository, FileRunRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Eval\PublicSets;
use Taphra\Ai\AI;

/**
 * A recorded run replayed offline through the current engine (bin/replay-run.php), from what the
 * run left in the storage, read only:
 *
 * - the run's search is run again from the state before its first pass (rows and passes of
 *   earlier searches kept), in a file-backed storage under /tmp, for as many passes as it had up
 *   to the run;
 * - pages come from a /tmp copy of the pages the search saved (their fetch times set to the replay's now);
 * - the replay runs at the run's clock, not today's (App\Lib\Clock::runFrom): what the engine reads as
 *   now starts at the time the run's first pass started (its recording's start state, else the
 *   recording's own time, else the pass's start in the storage) and advances at the wall clock's
 *   pace, so a page's "posted 5 days ago", a date without its year, a word constraint and the saved
 *   pages' freshness resolve as they did live, whatever day the replay runs on;
 * - every LLM answer comes from the passes' recordings (storage/scourjet/llm-log, LlmReplay), by
 *   exact key, then (mode CONTENT, the default) by content key: the same page or batch asked
 *   under edited instructions gets the recorded answer, counted apart and reported as
 *   content-keyed; a call found neither way fails (LlmReplayMiss) and is counted per purpose;
 *   no AI provider is ever reached (RefusingAiProvider);
 * - every search-provider answer comes from the recordings too (SearchCall): a search they do not
 *   hold fails (SearchReplayMiss) and counts with the refused calls; every other outside call is
 *   refused (ReplayTransport);
 * - the first pass starts from the state the run's first pass started from (its recording's
 *   state: host knowledge, steering profile and frontier), not from the storage as it is now.
 *
 * The result is a scorecard of the original run (its rows up to its cycle and its passes'
 * summaries) and of the replay, with the LLM replay's counts. Nothing is written to the storage.
 */
final class RunReplay
{
    /** The stops a replay cannot reproduce: on time and on credits (it takes none and pays nothing for its saved pages). */
    public const LIMIT_STOPS = ['deadline', 'max_credits', 'max_time', 'max_seconds'];

    /** The environment a replay changes (restored after). */
    private const ENV = ['SCOURJET_STORAGE', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'UJEEBU_QA_KEY', 'UJEEBU_USE_QA', 'UJEEBU_PROD_KEY', 'OLLAMA_BASE_URL'];

    /** @return array<string, mixed> */
    /**
     * @param ?LiveCalls $live the calls of some purposes asked live instead (a parked change's own calls, which the recording lacks:
     *     bin/replay-record.php); null: every call is the recording's
     */
    public static function replay(string $storage, string $datasetId, string $runId, string $mode = LlmReplay::CONTENT, array $env = [], ?LiveCalls $live = null): array
    {
        $t0 = microtime(true);
        $storage = rtrim($storage, '/');
        $run = (new FileRunRepository("$storage/runs"))->find($runId);
        if ($run === null || $run->datasetId !== $datasetId) {
            throw new \RuntimeException("no run $runId of dataset $datasetId in $storage");
        }
        $ds = (new FileDatasetRepository("$storage/datasets"))->find($datasetId);
        if ($ds === null) { throw new \RuntimeException("no dataset $datasetId in $storage"); }
        $passes = self::passes($storage, $run);
        $files = [];
        $unrecorded = [];
        foreach ($passes as $p) {
            $f = LlmRecorder::file("$storage/llm-log", $datasetId, $p->id);
            if (is_file($f)) { $files[] = $f; } else { $unrecorded[] = $p->id; }
        }
        if (!in_array(LlmRecorder::file("$storage/llm-log", $datasetId, $runId), $files, true)) {
            throw new \RuntimeException("run $runId has no LLM recording ($storage/llm-log/$datasetId/$runId.jsonl.gz): it ran before LLM answers were recorded, "
                . 'or with llm.record off. Only bin/regression.php --full replays such a run (run 3), with an approximate stand-in.');
        }
        $first = $passes[0]->cycle;
        // The first pass's own recording (none when that pass was not recorded): its start state and its clock.
        $firstTape = $unrecorded === [] || $unrecorded[0] !== $passes[0]->id ? LlmReplay::fromFiles(array_slice($files, 0, 1)) : null;
        // An engine older than the clock (an effect table's base, --engine-at) reads the wall clock whatever the replay runs.
        $clock = self::engineReadsClock() ? self::runClock($firstTape, $passes[0]) : ['at' => null, 'from' => 'the wall clock: this engine predates App\\Lib\\Clock'];
        $allRows = (new RowStores("$storage/rows"))->forDataset($datasetId);
        $originalRows = array_values(array_filter($allRows, static fn(DatasetRow $r): bool => $r->cycle <= $run->cycle));
        $priorRows = array_values(array_filter($allRows, static fn(DatasetRow $r): bool => $r->cycle < $first));
        $priorRuns = array_values(array_filter((new FileRunRepository("$storage/runs"))->forDataset($datasetId), static fn(Run $r): bool => $r->cycle < $first));

        $tmp = sys_get_temp_dir() . '/sj_replay_run_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $dir = "$tmp/scourjet";
        $tape = LlmReplay::fromFiles($files, $mode);
        // The calls asked live (a parked change's own, which the recording lacks) go through LiveCalls; the rest is the recording's.
        $active = $live?->over($tape) ?? $tape;
        // A parked change that makes calls of its own (the kind net's kind_check), on here but absent from the recording:
        // the run was made with it off, so its replay runs with it off as well (Parked::unrecorded; an older engine tree
        // that cannot tell is left as it is).
        $switchedOff = [];
        $withEnv = static function (array $env, callable $f): mixed {
            $was = [];
            foreach ($env as $k => $v) { $was[$k] = getenv($k); putenv("$k=$v"); }
            try { return $f(); } finally { foreach ($was as $k => $v) { putenv($v === false ? $k : "$k=$v"); } }
        };
        if (method_exists(\App\Lib\Harvester\Parked::class, 'unrecorded')) {
            $switchedOff = $withEnv($env, static fn(): array => \App\Lib\Harvester\Parked::unrecorded($active->purposes()));
            if ($switchedOff !== []) {
                $off = array_filter(array_map('trim', explode(',', (string) ($env[\App\Lib\Harvester\Parked::OFF_ENV] ?? getenv(\App\Lib\Harvester\Parked::OFF_ENV) ?: ''))));
                $env[\App\Lib\Harvester\Parked::OFF_ENV] = implode(',', array_values(array_unique([...$off, ...$switchedOff])));
            }
        }
        // The environment as it was, put back after (named apart from the saved pages below, which once took its name).
        $savedEnv = [];
        foreach ([...self::ENV, ...array_keys($env)] as $k) { $savedEnv[$k] = getenv($k); }
        // What the caller sets for the engine (a strictness switch turned off: bin/effect.php).
        foreach ($env as $k => $v) { putenv("$k=$v"); }
        // A run stopped on its deadline or credit limit: a replay (no time, saved pages) goes further.
        $lastStop = (string) ($passes[count($passes) - 1]->summary['stopReason'] ?? '');
        $tape->stoppedOnLimit(in_array($lastStop, self::LIMIT_STOPS, true));
        $previousTape = ActiveLlmTape::swap($active);
        try {
            // From here the engine reads the run's time, not today's (null: none recorded, the wall clock).
            Clock::runFrom($clock['at']);
            self::offline($dir);
            // The dataset as it was before the search: its earlier rows and passes, no search state.
            @mkdir("$dir/datasets", 0777, true);
            $record = (array) json_decode((string) file_get_contents("$storage/datasets/$datasetId.json"), true);
            $searchId = (string) ($run->summary['search_id'] ?? '');
            $limits = $searchId !== '' && ($record['search']['id'] ?? null) === $searchId ? (array) ($record['search']['limits'] ?? []) : [];
            $record['search'] = [];
            $record['stats'] = [];
            file_put_contents("$dir/datasets/$datasetId.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            foreach (["plans/$datasetId", "cache/$datasetId", 'knowledge/ujeebu'] as $p) {
                if (!file_exists("$storage/$p")) { continue; }
                @mkdir(dirname("$dir/$p"), 0777, true);
                exec('cp -a ' . escapeshellarg("$storage/$p") . ' ' . escapeshellarg("$dir/$p"));
            }
            $rowsRepo = new RowStores("$dir/rows");
            foreach ($priorRows as $r) { $rowsRepo->save($r); }
            $runsRepo = new FileRunRepository("$dir/runs");
            foreach ($priorRuns as $r) { $runsRepo->save($r); }
            $pages = self::refreshPages("$dir/cache/$datasetId");
            // The first pass starts from the state the run's first pass started from.
            $start = $firstTape?->states()[0] ?? null;
            // What the pass's start state recorded is restored exactly (the plan, the recipe field mappings, the
            // saved pages' host notes); a recording made before they were recorded falls back to the heuristics below.
            $recorded = self::restoreRecorded($dir, $datasetId, $start);
            // The run's own date: word constraints ("last 30 days") resolve as they did live.
            self::fixRunDate(is_string($start['run_date'] ?? null) ? $start['run_date'] : null);
            // The saved pages' host notes as the run's first pass found them: the fetch options learned
            // during the run (read a host from its HTML, with js, through a stronger proxy) were not
            // known when it started, and a replay that knew them would read pages the run never read.
            $hostOptionsDropped = in_array('page_hosts', $recorded, true) ? 0 : self::hostOptionsBefore("$dir/cache/$datasetId", $passes[0]->startedAt ?? null);
            // The plan as the run started: the searches the run's own self-checks added at its end are not in it yet.
            $queriesDropped = in_array('plan', $recorded, true) ? 0 : self::planBefore("$dir/plans/$datasetId", $files);
            // The recipe field mappings as the run started: the ones its own mapping calls learned are not known yet.
            $mappingsDropped = in_array('field_mappings', $recorded, true) ? 0 : self::mappingsBefore("$dir/knowledge/ujeebu/mappings.json", $files,
                array_values(array_filter(array_map(static fn($f): string => (string) (((array) $f)['name'] ?? ''), $ds->schema))));

            // Searches are answered from the recording (a miss fails); the transport refuses the rest.
            // The saved pages are served by the transport at what they cost the run, not found in the
            // cache for free: the replay's engine meters and caches them, and meets its credit limit, as the run did.
            $saved = SavedPages::takeFrom("$dir/cache/$datasetId");
            $transport = new ReplayTransport(ReplayOracle::fromRun([], [], $ds->schema), $saved);
            $refusing = new RefusingAiProvider();
            ReplayExecutor::onlyOracle($refusing);
            $startState = self::startState($start);
            $restore = $start === null ? null : static function ($d) use ($dir, $datasetId, $start, $searchId): void {
                self::restore($dir, $datasetId, $start, $searchId, (string) ($d->search['id'] ?? ''));
            };
            // The services' LLM (planner self-check, steering) answers from the recording too.
            $executor = new ReplayExecutor($transport, $refusing, null, new FileSteeringProfileRepository("$dir/steering"), $restore);
            [$serviceModel, $serviceRole] = self::serviceLlm($files);
            $svc = RunServiceFactory::fileBacked($dir, new TaphraLlm($serviceModel, null, $serviceRole), $executor, false,
                new FileCancellationStore("$dir/cancel"));
            $svc->searchLoop()->begin($datasetId, ['max_passes' => count($passes)] + $limits);

            $replayRows = (new RowStores("$dir/rows"))->forDataset($datasetId);
            $replayRuns = array_values(array_filter($svc->runs($datasetId), static fn(Run $r): bool => $r->cycle >= $first));
            usort($replayRuns, static fn(Run $a, Run $b): int => $a->cycle <=> $b->cycle);
            $after = $svc->getDataset($datasetId);
            $search = $after->search;
            $leads = (array) ($after->stats['leads'] ?? []);
        } finally {
            Clock::runFrom(null);
            self::fixRunDate(null);
            ActiveLlmTape::swap($previousTape);
            AI::reset();
            foreach ($savedEnv as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
            // SJ_REPLAY_KEEP=1 (diagnosis): the replay's storage stays, and its path is said on stderr.
            if (getenv('SJ_REPLAY_KEEP') === '1') { fwrite(STDERR, "replay storage kept: $dir\n"); } else { PublicSets::removeTree($tmp); }
        }

        $summaries = static fn(array $runs): array => array_map(static fn(Run $r): array => $r->summary, $runs);
        $replaySummaries = $summaries($replayRuns);
        $replayPages = (int) array_sum(array_map(static fn(array $s): int => (int) ($s['pages'] ?? 0), $replaySummaries));
        $metered = (float) array_sum(array_map(static fn(array $s): float => (float) ($s['credits'] ?? 0), $replaySummaries));
        // What the replay would have paid live: what it metered, the saved copies it read at what
        // they cost when fetched, and its searches at the run's credits per search.
        // The saved pages it read are metered now (SavedPages): what it metered is its estimate, and
        // its reads of saved copies are the pages it would have fetched.
        $savedReads = $saved->served()['reads'];
        $estimate = $metered;
        // A search the recording does not hold is refused like a page the run never saved.
        $searchMisses = array_map(static fn(string $m): string => "search miss: $m", $tape->stats()['search']['missed']);
        $refused = array_values(array_unique(array_merge($transport->refused, $searchMisses)));
        sort($refused);
        return [
            'dataset' => $datasetId,
            'run' => $runId,
            'passes' => array_map(static fn(Run $r): string => $r->id, $passes),
            'unrecorded_passes' => $unrecorded,
            // The parked changes this replay ran with off because its recording holds none of their calls.
            'switched_off' => $switchedOff,
            // The calls asked live (LiveCalls), per pass; null when none were.
            'live' => $live?->report(array_map(static fn(Run $r): string => $r->id, $passes)),
            'mode' => $mode,
            'original' => Scorecard::of($originalRows, $ds->schema, $summaries($passes)),
            // Every page of a replay is a saved copy: they count as pages read, at what they cost.
            'replay' => Scorecard::of($replayRows, $ds->schema, $replaySummaries, ['pages' => $replayPages, 'credits' => $estimate]),
            'llm' => $tape->stats(),
            'ai_calls_refused' => count($refusing->refused()),
            'saved_pages' => $pages,
            'saved_pages_served' => $saved->served(),
            'start_state' => $startState + ['host_options_dropped' => $hostOptionsDropped, 'plan_queries_dropped' => $queriesDropped, 'mappings_dropped' => $mappingsDropped],
            // The time the replay's clock ran from, and where it was read.
            'clock' => ['at' => $clock['at'] !== null ? gmdate('Y-m-d\TH:i:s\Z', $clock['at']) : null, 'from' => $clock['from']],
            'searches_answered' => $tape->stats()['search']['answered'],
            'calls_refused' => count($transport->refused) + count($searchMisses),
            'refused' => $refused,
            'search' => ['status' => $search['status'] ?? null, 'stop' => $search['stopReason'] ?? null, 'passes' => $search['passes'] ?? null],
            'seconds' => round(microtime(true) - $t0, 1),
            // What the invariants are measured on (Wins\Invariants) and the effect table compares (bin/effect.php).
            'objective' => (string) ($ds->objective ?? ''),
            'schema' => array_map(static fn($f): array => (array) $f, $ds->schema),
            'leads' => ['open' => count((array) ($leads['items'] ?? [])), 'names' => array_values(array_filter(array_map(
                static fn($l): string => is_array($l) ? (string) ($l['name'] ?? '') : '', (array) ($leads['items'] ?? []))))],
            'rows_final' => self::stableRows($replayRows),
            // Each missed LLM call next to the closest recorded one (bin/replay-run.php --misses).
            'missed_calls' => $tape->missedCalls(),
            'unused_calls' => $tape->unusedCalls(),
            'reused_calls' => $tape->reusedCalls(),
        ];
    }

    /**
     * The rows as the replay left them, without what differs between two replays of the same
     * recording (ids, revs, times), in a stable order: every value with where it was read and its
     * flags, the review state and why, the notes.
     *
     * @param list<DatasetRow> $rows
     * @return list<array<string, mixed>>
     */
    public static function stableRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $sources = [];
            foreach ($r->fieldSources as $field => $seen) {
                foreach ((array) $seen as $e) {
                    if (!is_array($e)) { continue; }
                    $sources[$field][] = array_filter(['value' => $e['value'] ?? null, 'url' => $e['url'] ?? null, 'flags' => $e['flags'] ?? null, 'via' => $e['via'] ?? null, 'raw' => $e['raw'] ?? null,
                        'lang' => $e['lang'] ?? null],
                        static fn($v): bool => $v !== null && $v !== []);
                }
            }
            $out[] = [
                'fields' => $r->fields,
                'reviewState' => $r->reviewState,
                'reviewReason' => $r->reviewReason,
                'reviewCode' => $r->reviewCode,
                'notes' => $r->notes,
                'source' => (string) ($r->source['url'] ?? ''),
                'sources' => array_values(array_unique(array_map(static fn($s): string => is_array($s) ? (string) ($s['url'] ?? '') : '', $r->sources))),
                'fieldSources' => $sources,
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) json_encode($a['fields']), (string) json_encode($b['fields'])) ?: strcmp($a['source'], $b['source']));
        return $out;
    }

    /** The passes of the run's search up to the run (the run alone outside a search). @return list<Run> */
    private static function passes(string $storage, Run $run): array
    {
        $searchId = (string) ($run->summary['search_id'] ?? '');
        if ($searchId === '') { return [$run]; }
        $passes = array_values(array_filter((new FileRunRepository("$storage/runs"))->forDataset($run->datasetId),
            static fn(Run $r): bool => ($r->summary['search_id'] ?? null) === $searchId && $r->cycle <= $run->cycle));
        usort($passes, static fn(Run $a, Run $b): int => $a->cycle <=> $b->cycle);
        return $passes;
    }

    /** What the replay starts from. @return array{from:string, hosts:int, layout_rules:int, steering:bool, frontier_cursors:int} */
    private static function startState(?array $start): array
    {
        if ($start === null) {
            return ['from' => 'none (the first pass recorded no state: fresh host knowledge, no steering, an empty frontier)', 'hosts' => 0, 'layout_rules' => 0, 'steering' => false, 'frontier_cursors' => 0];
        }
        return ['from' => 'recording', 'hosts' => count((array) ($start['host_knowledge'] ?? [])), 'layout_rules' => count((array) ($start['layout_rules'] ?? [])),
            'steering' => is_array($start['steering'] ?? null),
            'frontier_cursors' => count((array) ($start['frontier']['cursors'] ?? []))];
    }

    /**
     * The recorded start state, in the replay's storage, before its first pass reads anything:
     * the host knowledge, the steering profile, the workspace's marks and the frontier as stored (the run's own search
     * id becomes the replay's, so a frontier of an earlier search still rolls over as it did; the
     * epoch is the replay's own, so the pass may write it).
     */
    public static function restore(string $dir, string $datasetId, array $start, string $runSearch, string $replaySearch): void
    {
        @mkdir("$dir/knowledge", 0777, true);
        file_put_contents("$dir/knowledge/hosts.json", json_encode((object) ($start['host_knowledge'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        // The layouts' learned rules as the pass had them (none recorded: none), the host facts imported from hosts.json above.
        \App\Lib\Harvester\Knowledge\RulesStore::inStorage($dir)->restoreLayoutRules((array) ($start['layout_rules'] ?? []));
        $steering = new FileSteeringProfileRepository("$dir/steering");
        if (is_array($start['steering'] ?? null)) {
            $steering->save($datasetId, SteeringProfile::fromArray($start['steering']));
        } else {
            @unlink("$dir/steering/$datasetId.steering.json");
        }
        $frontier = is_array($start['frontier'] ?? null) ? $start['frontier'] : [];
        $file = "$dir/frontier/$datasetId.json";
        $now = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        if (($frontier['search_id'] ?? null) === $runSearch && $runSearch !== '') { $frontier['search_id'] = $replaySearch; }
        if (array_key_exists('epoch', $now)) { $frontier['epoch'] = $now['epoch']; }
        @mkdir("$dir/frontier", 0777, true);
        file_put_contents($file, json_encode($frontier, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        // Engine v2's source memory as the pass read it (its priors: v2's own and what v1's searches learned of sites); none recorded: none.
        if (is_array($start['source_memory'] ?? null)) { \App\Lib\Engine\Memory\CompositeSourceMemory::restore($dir, $start['source_memory']); }
        // The workspace's marks as the pass saw them (its prompts' examples); none recorded: none.
        $ds = (array) json_decode((string) @file_get_contents("$dir/datasets/$datasetId.json"), true);
        $labels = "$dir/labels/" . preg_replace('/[^A-Za-z0-9_-]+/', '', (string) ($ds['workspaceId'] ?? 'default')) . '.jsonl';
        @unlink($labels);
        if ((array) ($start['labels'] ?? []) !== []) {
            $store = new \App\Lib\Harvester\Feedback\LabelStore("$dir/labels");
            foreach ((array) $start['labels'] as $l) { $store->append((string) ($ds['workspaceId'] ?? 'default'), (array) $l); }
        }
    }

    /**
     * The services' LLM as the run's worker had it (bin/scourjet-run.php: the role `planner`): the
     * model and role its recorded calls name. The pass's self-check asks it, and its role is the
     * call's purpose, so a replay built with another role would miss every self-check.
     *
     * @return array{0: string, 1: string} model, role
     */
    public static function serviceLlm(array $files): array
    {
        $byPurpose = [];
        foreach ($files as $f) {
            foreach (LlmReplay::read($f) as $e) {
                if (($e['type'] ?? 'llm') !== 'llm' || !is_string($e['model'] ?? null)) { continue; }
                if (($e['caller'] ?? '') === 'PassSelfCheck') { return [$e['model'], (string) $e['purpose']]; }
                if (in_array($e['purpose'] ?? '', ['planner', 'llm'], true)) { $byPurpose[$e['purpose']] ??= $e['model']; }
            }
        }
        if (isset($byPurpose['planner'])) { return [$byPurpose['planner'], 'planner']; }
        return [$byPurpose['llm'] ?? 'claude-haiku-4-5-20251001', isset($byPurpose['llm']) ? 'llm' : 'planner'];
    }

    /**
     * The time the replay's clock runs from: when the run's first pass started, by its recording
     * (LlmReplay::startedAt: the clock its start state kept, else the recording's own time), else by
     * the storage (the pass's startedAt); null when neither says (the wall clock, as before).
     *
     * @param ?LlmReplay $firstTape the first pass's recording, null when that pass was not recorded
     * @return array{at: ?int, from: string}
     */
    public static function runClock(?LlmReplay $firstTape, Run $first): array
    {
        $recorded = $firstTape?->startedAt(0);
        if ($recorded !== null) { return ['at' => $recorded['at'], 'from' => "the first pass's recording: {$recorded['from']}"]; }
        $t = is_string($first->startedAt) && $first->startedAt !== '' ? strtotime($first->startedAt, 0) : false;
        return is_int($t) && $t > 0 ? ['at' => $t, 'from' => "the first pass's start in the storage"] : ['at' => null, 'from' => 'the wall clock: the run recorded no time'];
    }

    /** True when the engine replayed (this checkout's, or another tree's: CodeTree) reads the time through App\Lib\Clock. */
    private static function engineReadsClock(): bool
    {
        $file = (new \ReflectionClass(\App\Lib\Harvester\Service\EngineRunExecutor::class))->getFileName();
        return is_string($file) && is_file(dirname($file, 3) . '/Clock.php');
    }

    /** The engine's run date fixed for the replay; an engine older than word constraints (an effect table's base) has none. */
    private static function fixRunDate(?string $date): void
    {
        try {
            \App\Lib\Harvester\Validators\RunDate::fix($date);
        } catch (\LogicException) {
            // the replayed engine (CodeTree) has no run date: nothing to fix
        }
    }

    /**
     * The state a pass's start recorded that the storage keeps changed at the run's end, written back
     * exactly: the plan the pass ran (its body, under its id), the recipe field mappings (Read\RecipeFieldMapper's
     * cache) and the saved pages' host notes (`.hosts.json`). A key the start state does not hold (a
     * recording older than them) is left to the heuristics.
     *
     * @param ?array<string, mixed> $start the first pass's recorded start state
     * @return list<string> the keys restored
     */
    public static function restoreRecorded(string $dir, string $datasetId, ?array $start): array
    {
        if ($start === null) { return []; }
        $out = [];
        $plan = $start['plan'] ?? null;
        if (is_array($plan) && is_string($plan['id'] ?? null) && is_array($plan['body'] ?? null)) {
            foreach (glob("$dir/plans/$datasetId/*.json") ?: [] as $f) {
                $p = json_decode((string) file_get_contents($f), true);
                if (!is_array($p) || ($p['id'] ?? null) !== $plan['id']) { continue; }
                $p['body'] = $plan['body'];
                file_put_contents($f, (string) json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $out[] = 'plan';
                break;
            }
        }
        if (array_key_exists('field_mappings', $start)) {
            @mkdir("$dir/knowledge/ujeebu", 0777, true);
            $file = "$dir/knowledge/ujeebu/mappings.json";
            if (is_array($start['field_mappings'])) {
                file_put_contents($file, (string) json_encode((object) $start['field_mappings'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                @unlink($file);
            }
            $out[] = 'field_mappings';
        }
        if (array_key_exists('page_hosts', $start)) {
            @mkdir("$dir/cache/$datasetId", 0777, true);
            $file = "$dir/cache/$datasetId/.hosts.json";
            if (is_array($start['page_hosts'])) {
                file_put_contents($file, (string) json_encode((object) $start['page_hosts'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                @unlink($file);
            }
            $out[] = 'page_hosts';
        }
        if (is_array($start['suggestions'] ?? null)) {
            // The reconsideration's cards as the pass started (reconsider_cards): one the person accepted is taken and applied
            // by the replay's first round as it was by the run's. The replay's search starts with no stats otherwise.
            $file = "$dir/datasets/$datasetId.json";
            $record = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
            $record['stats'] = array_replace((array) ($record['stats'] ?? []), ['suggestions' => $start['suggestions']]);
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, (string) json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $out[] = 'suggestions';
        }
        return $out;
    }

    /**
     * The dataset's plans without the searches the run's own self-checks added (their recorded
     * answers' add_queries), taken off the end of each plan's queries where the self-check put
     * them: a replay of the run starts from the plan the run started from.
     *
     * @param list<string> $files the run's recordings
     * @return int searches taken off
     */
    public static function planBefore(string $plans, array $files): int
    {
        $added = [];
        foreach ($files as $f) {
            foreach (LlmReplay::read($f) as $e) {
                if (($e['caller'] ?? '') !== 'PassSelfCheck') { continue; }
                foreach ((array) ($e['answer']['parsed']['adjustments'] ?? []) as $a) {
                    if (($a['kind'] ?? '') === 'add_queries') {
                        foreach ((array) ($a['queries'] ?? []) as $q) { if (is_string($q)) { $added[mb_strtolower(trim($q))] = true; } }
                    }
                }
            }
        }
        if ($added === []) { return 0; }
        $n = 0;
        foreach (glob("$plans/*.json") ?: [] as $f) {
            $p = json_decode((string) file_get_contents($f), true);
            $q = (array) ($p['body']['queries'] ?? []);
            $before = count($q);
            while ($q !== [] && is_string(end($q)) && isset($added[mb_strtolower(trim((string) end($q)))])) { array_pop($q); }
            if (count($q) === $before) { continue; }
            $n += $before - count($q);
            $p['body']['queries'] = $q;
            file_put_contents($f, (string) json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        return $n;
    }

    /**
     * The recipe field mappings (Read\RecipeFieldMapper's cache, knowledge/ujeebu/mappings.json)
     * without the ones the run's own mapping calls learned: every cached mapping that holds all the
     * pairs a recorded mapping answer gave. The run made that call because the mapping was not
     * cached yet; a replay that found it cached would not make it.
     *
     * A recorded answer that paired nothing (the scraped fields fit no column the names had left)
     * left a mapping of the names alone: every cached mapping of the dataset's columns that maps
     * none of the columns the call listed as left, and together with them makes up the columns.
     *
     * @param list<string> $files the run's recordings
     * @param list<string> $columns the dataset's columns
     * @return int mappings taken off
     */
    public static function mappingsBefore(string $file, array $files, array $columns = []): int
    {
        if (!is_file($file)) { return 0; }
        $answers = [];
        foreach ($files as $f) {
            foreach (LlmReplay::read($f) as $e) {
                if (($e['caller'] ?? '') !== 'RecipeFieldMapper') { continue; }
                $pairs = [];
                foreach ((array) ($e['answer']['parsed']['pairs'] ?? []) as $p) {
                    if (is_string($p['recipe_field'] ?? null) && is_string($p['schema_field'] ?? null)) { $pairs[$p['recipe_field']] = $p['schema_field']; }
                }
                if ($pairs !== []) { $answers[] = $pairs; continue; }
                $content = implode("\n", array_column((array) ($e['messages'] ?? []), 'content'));
                if (preg_match('/^DATASET FIELDS: (.+)$/m', $content, $m)) { $left[] = array_map('trim', explode(',', $m[1])); }
            }
        }
        $left ??= [];
        $cache = json_decode((string) file_get_contents($file), true);
        if (($answers === [] && $left === []) || !is_array($cache)) { return 0; }
        sort($columns);
        $n = 0;
        foreach ($cache as $key => $map) {
            if (!is_array($map)) { continue; }
            foreach ($answers as $pairs) {
                if (array_intersect_assoc($pairs, $map) === $pairs) { unset($cache[$key]); $n++; continue 2; }
            }
            foreach ($left as $fields) {
                $all = array_values(array_unique([...array_values($map), ...$fields]));
                sort($all);
                if ($columns !== [] && array_intersect($fields, $map) === [] && $all === $columns) { unset($cache[$key]); $n++; continue 2; }
            }
        }
        file_put_contents($file, (string) json_encode((object) $cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $n;
    }

    /**
     * The saved pages' host notes (PageCache's `.hosts.json`: per host, each fetch option with the
     * time it was learned) without the options learned at or after $since (the run's first pass
     * start). Options with no time are kept. @return int options dropped
     */
    public static function hostOptionsBefore(string $cache, ?string $since): int
    {
        $file = "$cache/.hosts.json";
        $t = $since !== null ? strtotime($since) : false;
        if (!is_file($file) || $t === false) { return 0; }
        $hosts = json_decode((string) file_get_contents($file), true);
        if (!is_array($hosts)) { return 0; }
        $dropped = 0;
        foreach ($hosts as $host => $notes) {
            if (!is_array($notes['at'] ?? null)) { continue; }
            foreach ($notes['at'] as $option => $at) {
                if (is_numeric($at) && (int) $at >= $t) { unset($hosts[$host]['at'][$option]); $dropped++; }
            }
            if ($hosts[$host]['at'] === []) { unset($hosts[$host]['at']); }
            if ($hosts[$host] === []) { unset($hosts[$host]); }
        }
        file_put_contents($file, (string) json_encode((object) $hosts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $dropped;
    }

    /**
     * No way out: storage under /tmp, every provider key blank but a dummy one for the search
     * provider (so it is wired; its transport is the ReplayTransport).
     */
    private static function offline(string $dir): void
    {
        @mkdir($dir, 0777, true);
        putenv("SCOURJET_STORAGE=$dir");
        foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'UJEEBU_QA_KEY', 'UJEEBU_USE_QA'] as $k) { putenv("$k="); }
        putenv('UJEEBU_PROD_KEY=replay-offline');
        putenv('OLLAMA_BASE_URL=http://127.0.0.1:9');
    }

    /**
     * The saved pages as fetched now, so none is past its freshness: now on the replay's clock (the
     * run's time, Clock), the time the replay's own reads are kept at. @return int pages
     */
    private static function refreshPages(string $cache): int
    {
        $now = Clock::now();
        $n = 0;
        foreach (glob("$cache/*.json.gz") ?: [] as $f) {
            $entry = json_decode((string) gzdecode((string) file_get_contents($f)), true);
            if (!is_array($entry)) { continue; }
            $entry['fetched_at'] = $now;
            file_put_contents($f, gzencode((string) json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE)));
            touch($f, $now);
            $n++;
        }
        foreach (glob("$cache/*.at") ?: [] as $f) { touch($f, $now); }
        return $n;
    }

    /**
     * True when the replay is the run's: every LLM call and search answered from the recording,
     * none of them more times than the run asked (a reused answer is a divergence), the recording
     * whole, and nothing reached out.
     */
    public static function clean(array $r): bool
    {
        $l = $r['llm'];
        return $l['misses'] === 0 && $l['reused'] === 0 && $l['search']['misses'] === 0 && $l['search']['reused'] === 0
            && ($l['corrupt'] ?? []) === [] && $r['ai_calls_refused'] === 0 && ($r['network_attempts'] ?? []) === [];
    }

    /** The replay as text: the scorecard diff, then what the LLM replay and the transport did. */
    public static function report(array $r): string
    {
        $out = "Replay of run {$r['run']} (dataset {$r['dataset']}): " . count($r['passes']) . ' pass(es) of its search: ' . implode(', ', $r['passes']) . "\n";
        if (($r['switched_off'] ?? []) !== []) {
            $out .= 'Run with these parked changes off, as the run was (its recording holds none of their calls): ' . implode(', ', $r['switched_off']) . "\n";
        }
        if ($r['unrecorded_passes'] !== []) {
            $out .= 'Passes without an LLM recording (their calls miss): ' . implode(', ', $r['unrecorded_passes']) . "\n";
        }
        $out .= "\n" . Scorecard::table($r['original'], $r['replay']);
        $out .= "(replay: pages count the saved copies it read; credits are estimated: what it metered, the recorded searches' credits\n"
            . " included, and the saved copies at what they cost when fetched. Pages the run never saved are refused, below, and cost nothing here.)\n\n";
        $l = $r['llm'];
        foreach ($l['corrupt'] ?? [] as $file => $n) {
            $out .= "RECORDING CORRUPT after $n lines ($file): what follows is not replayed\n";
        }
        $out .= sprintf("LLM: %d calls, %d answered from the recording, %d MISSED, %d DIVERGED (asked more often than the run did: its last answer reused)%s; %d recorded, unused: %s%s\n",
            $l['calls'], $l['answered'], $l['misses'], $l['reused'],
            $l['misses'] > 0 ? ' (failed, by purpose: ' . self::counts($l['missed_by_purpose']) . ($l['nearest'] > 0 ? "; {$l['nearest']} answered by the nearest recorded call, diagnosis only" : '') . ')' : '',
            $l['recorded'], $l['unused_by_purpose'] === [] ? 'none' : self::counts($l['unused_by_purpose']),
            $l['truncated'] ? '; THE RECORDING WAS CUT AT ITS SIZE CAP' : '');
        if ($l['missed_callers'] !== []) {
            $out .= 'Missed (re-record these): ' . implode(', ', $l['missed_callers']) . "\n";
        }
        $st = $r['start_state'];
        $out .= sprintf("Start state: %s%s\n", $st['from'], $st['from'] === 'recording'
            ? sprintf(' (host knowledge of %d hosts, learned layout rules of %d hosts, %s, a frontier of %d cursors)', $st['hosts'], $st['layout_rules'] ?? 0,
                $st['steering'] ? 'a steering profile' : 'no steering profile', $st['frontier_cursors']) : '');
        if (isset($r['clock'])) {
            $out .= $r['clock']['at'] !== null ? "Clock: the run's, from {$r['clock']['at']} ({$r['clock']['from']})\n" : "Clock: {$r['clock']['from']}\n";
        }
        $fell = ($l['answered_content'] ?? 0) + ($l['answered_similar'] ?? 0);
        if ($fell > 0) {
            $out .= sprintf("CONTENT-KEYED: %d of %d LLM answers (%.0f%%) came from the recording by their content, not by the exact prompt (by purpose: %s). The prompt changed since the recording: these answers may not reflect it. Run the live canary (bin/canary.php --paid) before accepting a prompt or planner change.\n",
                $fell, $l['calls'], 100 * ($l['content_share'] ?? 0), self::counts($l['content_by_purpose'] ?? []));
        }
        if (($l['beyond_stop'] ?? 0) + ($l['search']['beyond_stop'] ?? 0) > 0) {
            $out .= sprintf("BEYOND THE RUN'S STOP: the run stopped on its deadline or credit limit; the replay went further: %d LLM call(s) (%s) and %d search(es) past every recorded one. Not holes in the recording; not replayable.\n",
                $l['beyond_stop'], self::counts($l['beyond_stop_by_purpose'] ?? []), $l['search']['beyond_stop'] ?? 0);
        }
        $out .= sprintf("Fallback order: %s. Answers by exact key %d (%d of them with spend and time aside), by content key %d, by similar content %d. Searches by exact request %d, by their words and type %d.\n",
            implode(' then ', $l['order'] ?? ['exact']), $l['answered_exact'] ?? $l['answered'], $l['answered_volatile'] ?? 0, $l['answered_content'] ?? 0, $l['answered_similar'] ?? 0,
            $l['search']['answered_exact'] ?? $l['search']['answered'], $l['search']['answered_query'] ?? 0);
        $sr = $l['search'];
        $out .= sprintf("Searches: %d asked, %d answered from the recording, %d MISSED, %d DIVERGED%s; %d recorded, unused: %s\n", $sr['calls'], $sr['answered'], $sr['misses'], $sr['reused'],
            $sr['misses'] > 0 ? ' (failed, by endpoint: ' . self::counts($sr['missed_by_path']) . ')' : '', $sr['recorded'],
            $sr['unused_by_path'] === [] ? 'none' : self::counts($sr['unused_by_path']));
        // The page reads the run's saved pages do not hold (failed, or a block page): answered again as the run got them.
        $pr = (array) ($l['pages'] ?? []);
        if ((int) ($pr['recorded'] ?? 0) > 0) {
            $out .= sprintf("Page reads that failed or gave a block page live: %d recorded, %d answered as the run got them, %d unused.\n", $pr['recorded'], $pr['answered'], $pr['unused']);
        }
        $out .= sprintf("Saved pages: %d. Search answers served: %d. Outside calls refused: %d (%d distinct). AI provider calls refused: %d. Search: %s, stop %s, %s passes. %s s.\n",
            $r['saved_pages'], $r['searches_answered'], $r['calls_refused'], count($r['refused']), $r['ai_calls_refused'],
            $r['search']['status'] ?? '?', $r['search']['stop'] ?? '?', $r['search']['passes'] ?? '?', $r['seconds']);
        foreach (array_slice($r['refused'], 0, 10) as $x) { $out .= "  refused: $x\n"; }
        return $out;
    }

    private static function counts(array $byKey): string
    {
        return implode(', ', array_map(static fn($k, $v): string => "$k $v", array_keys($byKey), $byKey));
    }
}
