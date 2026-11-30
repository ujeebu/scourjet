<?php
namespace App\Test\Eval\ToolChoice;

use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmReplay, LlmTape, TaphraLlm};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Eval\PublicSets;
use App\Test\Eval\Replay\{RefusingAiProvider, ReplayExecutor};
use Taphra\Ai\AI;

/**
 * The tool-choice reference set (test/regression/tool-choice.json): requests across the kinds of
 * search ScourJet serves, each with the tools its drafted plan must, should and must not run in its
 * first round, and why (the catalog, and what phases 2 to 5 measured). The check reads only the
 * plan: a request is drafted (the drafter and the planner, as a user's search is), then its first
 * round is run dry (dryRound(): the production pass wiring on an empty web that answers every search
 * with nothing and every page read with a refusal, so each tool the round would call is asked once,
 * in the order the frontier gives) and each tool asked is named as the pass's tool ledger names it
 * (serp:<type>, site_search:<site>, answer:<engine>, seed_url, extract). Drafting costs AI; the
 * round costs nothing.
 *
 * Each live draft is recorded (its LLM calls, LlmRecorder), so the gate drafts it again offline
 * from the recording (LlmReplay, exact keys: an edited drafting prompt misses, and the request is
 * reported as not replayed) and runs its round through this checkout's engine. A request whose
 * draft does not replay fails its `replayed` win: record the set again (bin/tool-choice.php).
 */
final class ToolChoice
{
    public const SET = 'test/regression/tool-choice.json';
    /** Where the recorded drafts live: <setting>/<request id>.jsonl.gz and its .json (what it drafted). */
    public const DRAFTS = 'test/fixtures/tool-choice';
    /** The setting the gate replays: the switches as committed. */
    public const GATE_SETTING = 'defaults';
    /**
     * An expectation's scope: `round` (the default) holds on the drafted plan's first round, run dry
     * by the gate; `pass` holds on a whole live or replayed pass's tool ledger (checkPass()), for a
     * tool the plan does not choose up front, such as a crawl. The gate's check leaves pass-scoped
     * expectations out: they add no metric and change no score.
     */
    public const ROUND = 'round';
    public const PASS = 'pass';

    /** @return array<string, mixed> the reference set */
    public static function set(string $root): array
    {
        $set = json_decode((string) file_get_contents("$root/" . self::SET), true);
        if (!is_array($set) || !is_array($set['requests'] ?? null)) { throw new \RuntimeException(self::SET . ' is not a reference set'); }
        return $set;
    }

    /** @return list<string> what is wrong with the set's shape (empty: none) */
    public static function validate(array $set): array
    {
        $errors = [];
        $ids = [];
        foreach ((array) ($set['requests'] ?? []) as $i => $r) {
            $id = (string) ($r['id'] ?? '');
            if ($id === '' || preg_match('/^[a-z0-9-]+$/', $id) !== 1) { $errors[] = "request $i has no id of lower-case letters, digits and dashes"; continue; }
            if (isset($ids[$id])) { $errors[] = "request $id is listed twice"; }
            $ids[$id] = true;
            foreach (['kind', 'request'] as $k) { if (!is_string($r[$k] ?? null) || trim($r[$k]) === '') { $errors[] = "request $id has no $k"; } }
            $eids = [];
            foreach (['must', 'should', 'must_not'] as $type) {
                foreach ((array) ($r[$type] ?? []) as $e) {
                    $eid = (string) ($e['id'] ?? '');
                    if ($eid === '') { $errors[] = "request $id: a $type expectation has no id"; continue; }
                    if (isset($eids[$eid])) { $errors[] = "request $id: expectation $eid is listed twice"; }
                    $eids[$eid] = true;
                    if (!is_string($e['tool'] ?? null) || preg_match('/^[a-z_]+(\*|:[a-z0-9.*_-]+)?$/', $e['tool']) !== 1) { $errors[] = "request $id: $eid names no tool"; }
                    if (!is_string($e['why'] ?? null) || trim($e['why']) === '') { $errors[] = "request $id: $eid says not why"; }
                    $scope = $e['scope'] ?? self::ROUND;
                    if (!in_array($scope, [self::ROUND, self::PASS], true)) { $errors[] = "request $id: $eid's scope is round or pass"; }
                    // A crawl is weighed only after a step of the plan's own tools showed its host productive: a dry first
                    // round never reaches one, so an expectation on a crawl tool is the pass's.
                    if ($scope === self::ROUND && is_string($e['tool'] ?? null) && (self::matches($e['tool'], 'crawl') || self::matches($e['tool'], 'crawl:sitemap'))) {
                        $errors[] = "request $id: $eid names a crawl tool, which no first round runs: its scope is pass";
                    }
                }
            }
            if ($eids === []) { $errors[] = "request $id expects nothing"; }
        }
        return $errors;
    }

    /**
     * One request drafted as a user's search is (createFromPrompt: the drafter and the planner, and
     * understand_first's reading when it is on; a question is answered with the request's `answer`,
     * else its first option), in a fresh storage of its own with no settings, planned in this process
     * through $tape (a recorder live, a replay offline). The run date is fixed when given (a replay
     * drafts on its recording's date).
     *
     * @param array<string, mixed> $request one entry of the set
     * @return array{objective: string, schema: list<array<string,mixed>>, sources: array<string,mixed>, providers: array<string,mixed>, budget: array<string,mixed>, plan: array<string,mixed>, asked: ?array, status: string}
     */
    public static function draft(array $request, string $storage, LlmTape $tape, ?string $runDate = null): array
    {
        $previous = ActiveLlmTape::swap($tape);
        $env = getenv('SCOURJET_STORAGE');
        putenv("SCOURJET_STORAGE=$storage");
        \App\Lib\Harvester\Validators\RunDate::fix($runDate);
        // On that date's clock too (its noon, UTC; App\Lib\Clock): what the drafter and planner read as now is the recording's day.
        \App\Lib\Clock::runFrom(\App\Test\Eval\Golden\GoldenCases::noonOf($runDate));
        try {
            $svc = RunServiceFactory::fileBacked($storage, new TaphraLlm('claude-haiku-4-5-20251001'), null, false);
            $limits = ['max_rows' => 25, 'max_credits' => 300, 'max_seconds' => 900, 'max_passes' => 1];
            $ds = $svc->createFromPrompt(WorkspaceContext::default(), (string) $request['request'], null, $limits, array_values((array) ($request['columns'] ?? [])), true);
            $s = (array) $svc->getDataset($ds->id)->search;
            $asked = null;
            if (($s['status'] ?? '') === 'waiting' && is_array($s['pending']['question'] ?? null)) {
                // understand_first held the search on its one question: answered as a user would.
                $q = (array) $s['pending']['question'];
                $options = array_values(array_map('strval', (array) ($q['options'] ?? [])));
                $answer = trim((string) ($request['answer'] ?? ($options[0] ?? '')));
                $asked = ['question' => (string) ($q['text'] ?? ''), 'options' => $options, 'answer' => $answer];
                if ($answer === '' || !$svc->answerQuestion($ds->id, $answer)) { throw new \RuntimeException('the draft waits on a question it could not answer'); }
                $s = (array) $svc->getDataset($ds->id)->search;
            }
            $plan = $svc->approvedPlan($ds->id) ?? $svc->getPlan($ds->id);
            if ($plan === null) { throw new \RuntimeException('the draft made no plan (search ' . ($s['status'] ?? '?') . ', ' . ($s['stopReason'] ?? '') . ', ' . ($s['error'] ?? '') . ')'); }
            $d = $svc->getDataset($ds->id);
            return ['objective' => $d->objective, 'schema' => array_map(static fn($f): array => (array) $f, $d->schema), 'sources' => $d->sources,
                'providers' => $d->providers, 'budget' => $d->budget, 'plan' => $plan->body, 'asked' => $asked, 'status' => (string) ($s['status'] ?? '')];
        } finally {
            \App\Lib\Clock::runFrom(null);
            \App\Lib\Harvester\Validators\RunDate::fix(null);
            ActiveLlmTape::swap($previous);
            putenv($env === false ? 'SCOURJET_STORAGE' : "SCOURJET_STORAGE=$env");
        }
    }

    /**
     * The first round of a draft's pass, run dry: the draft's dataset and approved plan in a fresh
     * storage of their own, one pass of one round through the production wiring (ReplayExecutor) on
     * an empty web (EmptyWeb), no AI (RefusingAiProvider: with no page, the round asks none). The
     * round's steps are the calls the web was asked, in order, each named as the tool ledger names
     * its tool. The switches are the process's (app/Config/parked.json, SJ_PARKED_ON/OFF, and
     * SJ_FEATURES_ON/OFF).
     *
     * @param array<string, mixed> $draft what draft() gave
     * @return list<array{tool: string, input: string}>
     */
    public static function dryRound(array $draft, string $tmp): array
    {
        $storage = "$tmp/scourjet";
        @mkdir($storage, 0777, true);
        $keep = ['SCOURJET_STORAGE', 'UJEEBU_PROD_KEY', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'UJEEBU_QA_KEY'];
        $env = [];
        foreach ($keep as $k) { $env[$k] = getenv($k); }
        $logged = ini_set('error_log', '/dev/null');
        $previous = ActiveLlmTape::swap(null);
        $web = new EmptyWeb();
        try {
            putenv("SCOURJET_STORAGE=$storage");
            putenv('UJEEBU_PROD_KEY=tool-choice-offline');
            foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'UJEEBU_QA_KEY'] as $k) { putenv("$k="); }
            $refusing = new RefusingAiProvider();
            $executor = new ReplayExecutor($web, $refusing, null, new FileSteeringProfileRepository("$storage/steering"));
            $svc = RunServiceFactory::fileBacked($storage, new TaphraLlm(), $executor, false, new FileCancellationStore("$storage/cancel"));
            ReplayExecutor::onlyOracle($refusing);
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), (string) $draft['objective'], (array) $draft['schema'], (array) $draft['sources'],
                ['serp' => ['ujeebu-prod'], 'scrape' => ['ujeebu-prod']] + (array) $draft['providers']);
            // One round: what the plan runs first, before any result could steer it.
            $budget = array_replace((array) $draft['budget'], ['max_iterations' => 1, 'max_rows' => 25, 'max_credits' => 300, 'max_seconds' => 900, 'max_llm_usd' => 0]);
            $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['budget' => array_replace($d->budget, $budget)]);
            (new FilePlanVersionRepository("$storage/plans"))->save(new PlanVersion('toolchoice01', $ds->id, 1, 1, (array) $draft['plan'], PlanStatus::Approved, [], [], [], gmdate('c'), gmdate('c')));
            $svc->searchLoop()->begin($ds->id, ['max_passes' => 1]);
        } finally {
            ActiveLlmTape::swap($previous);
            AI::reset();
            foreach ($env as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
            ini_set('error_log', (string) $logged);
        }
        return self::steps($web->asked, $draft);
    }

    /**
     * The calls an empty web was asked, as the round's tools, in order: a search by its type
     * (serp:<type>: the type it was sent, a shopping search being a web search), an answer engine's
     * prompt (answer:<engine>, or serp:ai for Google's AI mode), a page read of one of the plan's own
     * pages (seed_url), an article read (extract), any other page read: a site's own search
     * (site_search:<site>; a dry round finds no result to lead elsewhere). Resolving redirect links is
     * free and no tool of the round.
     *
     * @param list<array{path: string, q: array<string, mixed>}> $asked
     * @return list<array{tool: string, input: string}>
     */
    public static function steps(array $asked, array $draft): array
    {
        $plan = (array) ($draft['plan'] ?? []);
        $seeds = array_values(array_filter(array_map('strval', [...(array) ($plan['seeds'] ?? []), ...(array) (($draft['sources'] ?? [])['seed_urls'] ?? [])]), 'strlen'));
        foreach ((array) ($plan['inputs'] ?? []) as $in) { if (is_array($in) && is_string($in['url'] ?? null)) { $seeds[] = $in['url']; } }
        $sites = [];
        foreach ((array) ($plan['inputs'] ?? []) as $in) { if (is_array($in) && is_string($in['site'] ?? null)) { $sites[] = self::bare($in['site']); } }
        $out = [];
        foreach ($asked as $a) {
            $path = $a['path'];
            $q = $a['q'];
            if (str_ends_with($path, '/serp/resolve')) { continue; }
            if (str_ends_with($path, '/serp')) {
                $type = strtolower(trim((string) ($q['search_type'] ?? 'search'))) ?: 'search';
                $out[] = ['tool' => 'serp:' . $type, 'input' => (string) ($q['search'] ?? '')];
                continue;
            }
            if (preg_match('#/(chatgpt|gemini)$#', $path, $m)) { $out[] = ['tool' => 'answer:' . $m[1], 'input' => mb_substr((string) ($q['prompt'] ?? ''), 0, 120)]; continue; }
            if (str_ends_with($path, '/extract')) { $out[] = ['tool' => 'extract', 'input' => (string) ($q['url'] ?? '')]; continue; }
            $url = (string) ($q['url'] ?? '');
            if ($url === '') { continue; }
            $host = self::bare((string) parse_url($url, PHP_URL_HOST));
            if (in_array($url, $seeds, true)) { $out[] = ['tool' => 'seed_url', 'input' => $url]; continue; }
            // Any other page a dry round reads is a site's own search (the plan's, or one the tool policy adds): no result
            // exists to lead anywhere else. Named by the plan's site when it names one, else by its host.
            $site = $host;
            foreach ($sites as $s) { if ($host === $s || str_ends_with($host, ".$s")) { $site = $s; break; } }
            $out[] = ['tool' => "site_search:$site", 'input' => $url];
        }
        // A read the round asked again (a step-up, the next proxy tier) is one step of its tool.
        $seen = [];
        $steps = [];
        foreach ($out as $s) {
            $k = $s['tool'] . ' ' . $s['input'];
            if (isset($seen[$k]) && !str_starts_with($s['tool'], 'serp:')) { continue; }
            $seen[$k] = true;
            $steps[] = $s;
        }
        return $steps;
    }

    /**
     * A scratch directory of this class's own: one directly under the system's temp directory whose
     * name starts sj_toolchoice_ (as made here, with a random part); anything else is refused, never
     * removed.
     */
    public static function removeOwn(string $dir): void
    {
        $dir = rtrim($dir, '/');
        if (dirname($dir) !== rtrim(sys_get_temp_dir(), '/') || preg_match('/^sj_toolchoice_[a-z_]*\d+_[0-9a-f]{6}$/', basename($dir)) !== 1 || is_link($dir)) {
            throw new \RuntimeException("not a tool-choice scratch directory, not removed: $dir");
        }
        PublicSets::removeTree($dir);
    }

    private static function bare(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower(trim($host)));
    }

    /** A tool pattern matches a tool: exactly, or a prefix before a '*' ("answer:*", "site_search:*"). */
    public static function matches(string $pattern, string $tool): bool
    {
        return str_ends_with($pattern, '*') ? str_starts_with($tool, substr($pattern, 0, -1)) : $tool === $pattern;
    }

    /**
     * The request's expectations on its round: a `must` or `should` tool is among the round's steps
     * (within its first `within` steps, when it says so); a `must_not` tool is not among them, or,
     * with `alone`, is not the only kind of step (another tool runs beside it). Pass-scoped
     * expectations are not the round's: they are left out (checkPass()).
     *
     * @param list<array{tool: string, input: string}> $round
     * @return list<array{id: string, type: string, tool: string, held: bool, at: ?int, why: string, within: ?int, alone: bool}>
     */
    public static function check(array $request, array $round): array
    {
        $out = [];
        foreach (['must', 'should', 'must_not'] as $type) {
            foreach ((array) ($request[$type] ?? []) as $e) {
                if (($e['scope'] ?? self::ROUND) !== self::ROUND) { continue; }
                $tool = (string) $e['tool'];
                $within = isset($e['within']) ? (int) $e['within'] : null;
                $alone = !empty($e['alone']);
                $at = null;
                foreach ($round as $i => $s) { if (self::matches($tool, $s['tool'])) { $at = $i + 1; break; } }
                $others = array_filter($round, static fn(array $s): bool => !self::matches($tool, $s['tool']));
                $held = match ($type) {
                    'must_not' => $alone ? ($at === null || $others !== []) : $at === null,
                    default => $at !== null && ($within === null || $at <= $within),
                };
                $out[] = ['id' => (string) $e['id'], 'type' => $type, 'tool' => $tool, 'held' => $held, 'at' => $at, 'why' => (string) $e['why'], 'within' => $within, 'alone' => $alone];
            }
        }
        return $out;
    }

    /**
     * The request's pass-scoped expectations on one pass: $tools are the tool ids of its ledger
     * (ToolLedger: serp:<type>, site_search:<site>, crawl, crawl:sitemap, ...) that took a step.
     * `must` and `should`: the tool took a step; `must_not`: it took none.
     *
     * @param list<string> $tools
     * @return list<array{id: string, type: string, tool: string, held: bool, why: string}>
     */
    public static function checkPass(array $request, array $tools): array
    {
        $out = [];
        foreach (['must', 'should', 'must_not'] as $type) {
            foreach ((array) ($request[$type] ?? []) as $e) {
                if (($e['scope'] ?? self::ROUND) !== self::PASS) { continue; }
                $ran = array_filter($tools, static fn(string $t): bool => self::matches((string) $e['tool'], $t)) !== [];
                $out[] = ['id' => (string) $e['id'], 'type' => $type, 'tool' => (string) $e['tool'], 'held' => $type === 'must_not' ? !$ran : $ran, 'why' => (string) $e['why']];
            }
        }
        return $out;
    }

    /**
     * The engine features a recorded draft was drafted with: the ones its draft names (`features`, kept since 2026-11-30, when
     * understand_first went on as committed), else, for a draft of the gate's setting recorded before that, none (every
     * feature was off as committed then); null for another setting's older draft (drafted with the environment's features,
     * as the check's --round sets them). Names no longer in strictness.json are left out.
     *
     * @param array<string, mixed> $recorded the recorded draft
     * @return ?list<string>
     */
    public static function recordedFeatures(array $recorded): ?array
    {
        if (is_array($recorded['features'] ?? null)) {
            return array_values(array_intersect(array_map('strval', $recorded['features']), array_keys(\App\Lib\Harvester\Strictness::features())));
        }
        return ($recorded['setting'] ?? self::GATE_SETTING) === self::GATE_SETTING ? [] : null;
    }

    /** A recorded draft's files: [recording, its draft]. @return array{0: string, 1: string} */
    public static function files(string $root, string $setting, string $id): array
    {
        $base = "$root/" . self::DRAFTS . "/$setting/$id";
        return ["$base.jsonl.gz", "$base.json"];
    }

    /**
     * The gate's check (bin/regression.php, `tool_choice`): every request of the set drafted again
     * from its recorded draft (exact replay) and its first round run dry, with the switches as
     * committed. Metrics tool_choice.<request>.<expectation> (1 held, 0 missed) and
     * tool_choice.<request>.replayed (1 when the draft replayed from its recording).
     *
     * @return array{metrics: array<string, array{value: int, better: string, tolerance: int}>, details: array<string, mixed>}
     */
    public static function measure(string $root, string $setting = self::GATE_SETTING): array
    {
        $set = self::set($root);
        $metrics = [];
        $details = [];
        foreach ($set['requests'] as $r) {
            $id = (string) $r['id'];
            [$rec, $json] = self::files($root, $setting, $id);
            if (!is_file($rec) || !is_file($json)) { $details[$id] = ['error' => 'no recorded draft']; continue; }
            $one = self::replayOne($r, $rec, $json);
            $metrics["tool_choice.$id.replayed"] = ['value' => $one['replayed'] ? 1 : 0, 'better' => 'higher', 'tolerance' => 0];
            foreach ($one['checks'] as $c) {
                $metrics["tool_choice.$id.{$c['id']}"] = ['value' => $c['held'] ? 1 : 0, 'better' => 'higher', 'tolerance' => 0];
            }
            $details[$id] = $one;
        }
        return ['metrics' => $metrics, 'details' => $details];
    }

    /**
     * One recorded draft drafted again offline and its round run dry. A draft that does not replay
     * (a drafting prompt changed: its calls miss) is measured on the draft as recorded, and says so.
     *
     * @return array{replayed: bool, error: ?string, round: list<array{tool: string, input: string}>, checks: list<array<string, mixed>>, entity_type: string, own_type: string}
     */
    public static function replayOne(array $request, string $recording, string $draftFile, bool $planMayChange = false): array
    {
        $recorded = (array) json_decode((string) file_get_contents($draftFile), true);
        $tmp = sys_get_temp_dir() . '/sj_toolchoice_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $error = null;
        $draft = null;
        try {
            $replay = LlmReplay::fromFiles([$recording], LlmReplay::EXACT);
            $logged = ini_set('error_log', '/dev/null');
            $keys = [];
            foreach (['ANTHROPIC_API_KEY', 'UJEEBU_PROD_KEY'] as $k) { $keys[$k] = getenv($k); putenv("$k="); }
            // Drafted again with the features it was recorded with, as a run's replay runs with the parked changes its run had
            // (Parked::unrecorded): exactly those on and every other one off (recordedFeatures()), so a draft recorded without
            // understand_first is never read first, a call its recording does not hold.
            foreach ([\App\Lib\Harvester\Strictness::FEATURES_ENV, \App\Lib\Harvester\Strictness::FEATURES_OFF_ENV] as $k) { $keys[$k] = getenv($k); }
            $features = self::recordedFeatures($recorded);
            if ($features !== null) {
                $off = array_values(array_diff(array_keys(\App\Lib\Harvester\Strictness::features()), $features));
                putenv(\App\Lib\Harvester\Strictness::FEATURES_ENV . ($features !== [] ? '=' . implode(',', $features) : ''));
                putenv(\App\Lib\Harvester\Strictness::FEATURES_OFF_ENV . ($off !== [] ? '=' . implode(',', $off) : ''));
            }
            // Drafted on the engine it was recorded with (its sources.engine; none recorded: v1, as every draft was before new
            // searches recorded v2, harvester.yml engine.new_searches), so its calls are the recording's.
            \App\Lib\Engine\EngineChoice::useForNewSearches(\App\Lib\Engine\EngineChoice::valid($recorded['sources']['engine'] ?? null) ?? \App\Lib\Engine\EngineChoice::V1);
            try {
                ReplayExecutor::onlyOracle(new RefusingAiProvider());
                $draft = self::draft($request, "$tmp/draft/scourjet", $replay, is_string($recorded['run_date'] ?? null) ? $recorded['run_date'] : null);
            } finally {
                \App\Lib\Engine\EngineChoice::useForNewSearches(null);
                foreach ($keys as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
                ini_set('error_log', (string) $logged);
                AI::reset();
            }
            $stats = $replay->stats();
            if (($stats['misses'] ?? 0) > 0 || ($stats['search']['misses'] ?? 0) > 0) {
                $error = 'the draft no longer replays from its recording (' . (int) $stats['misses'] . ' LLM call(s) missed: ' . implode(', ', array_keys((array) $stats['missed_by_purpose'])) . ')';
            } elseif ($draft['plan'] != ($recorded['plan'] ?? null)) {
                // Redrafted with a parked change of the draft on (--redraft-parked): another plan is what it measures.
                if ($planMayChange) { $changed = self::planChange((array) ($recorded['plan'] ?? []), (array) $draft['plan']); }
                else { $error = 'the draft replays to another plan than the one recorded'; }
            }
        } catch (\Throwable $e) {
            $error = 'the draft no longer replays from its recording: ' . $e::class . ': ' . mb_substr($e->getMessage(), 0, 200);
        }
        try {
            $round = self::dryRound($error === null && $draft !== null ? $draft : $recorded, "$tmp/round");
        } finally {
            self::removeOwn($tmp);
        }
        $used = $error === null && $draft !== null ? $draft : $recorded;
        $own = $used['sources']['serp_search_type'] ?? 'search';
        return ['replayed' => $error === null, 'error' => $error, 'plan_changed' => $changed ?? null, 'round' => $round, 'checks' => self::check($request, $round),
            'entity_type' => (string) ($used['plan']['entity_type'] ?? $used['sources']['entity_type'] ?? ''), 'own_type' => is_array($own) ? (string) (reset($own) ?: 'search') : (string) $own];
    }

    /**
     * How a redrafted plan differs from its recorded one: each list whose length changed, as "name a -> b",
     * and "same lists, other entries" when only entries changed.
     *
     * @param array<string, mixed> $was @param array<string, mixed> $now
     */
    public static function planChange(array $was, array $now): string
    {
        $out = [];
        foreach (array_unique([...array_keys($was), ...array_keys($now)]) as $k) {
            if (is_array($was[$k] ?? null) && is_array($now[$k] ?? null) && count($was[$k]) !== count($now[$k])) {
                $out[] = $k . ' ' . count($was[$k]) . ' -> ' . count($now[$k]);
            }
        }
        return $out !== [] ? implode(', ', $out) : 'same lists, other entries';
    }

    /** The report's section: per request, its round's tools and each expectation. @param array<string, mixed> $details */
    public static function section(array $details): string
    {
        $md = "## Tool choice: the reference set's first rounds (drafts replayed, rounds run dry)\n\n| request | replayed | first round | missed |\n|---|---|---|---|\n";
        foreach ($details as $id => $d) {
            if (isset($d['round'])) {
                $tools = implode(', ', array_map(static fn(array $s): string => $s['tool'], array_slice($d['round'], 0, 12))) . (count($d['round']) > 12 ? ', ...' : '');
                $missed = implode('; ', array_map(static fn(array $c): string => "{$c['type']} {$c['tool']}", array_filter($d['checks'], static fn(array $c): bool => !$c['held'])));
                $md .= sprintf("| %s | %s | %s | %s |\n", $id, $d['replayed'] ? 'yes' : 'NO: ' . $d['error'], $tools, $missed ?: 'none');
            } else {
                $md .= sprintf("| %s | %s | | |\n", $id, (string) ($d['error'] ?? '?'));
            }
        }
        return $md . "\n";
    }
}

/**
 * The web of a dry round: every search answers no result (a jobs search no posting, a maps search no
 * place), an answer engine an empty reply, Google's redirect resolving the answer as given; every
 * page read is refused as a missing page. Each call is kept, in order.
 */
final class EmptyWeb implements HttpTransport
{
    /** @var list<array{path: string, q: array<string, mixed>}> */
    public array $asked = [];

    public function get(string $url, array $headers = []): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->asked[] = ['path' => $path, 'q' => $q];
        $json = ['Content-Type' => 'application/json', 'Ujb-credits' => '5'];
        if (str_ends_with($path, '/serp')) {
            return new HttpResponse(200, (string) json_encode(['organic_results' => [], 'jobs' => [], 'maps_results' => [], 'news_results' => [], 'video_results' => []]), $json);
        }
        if (preg_match('#/(chatgpt|gemini)$#', $path)) {
            return new HttpResponse(200, (string) json_encode(['conversation' => ['messages' => [['role' => 'assistant', 'content' => '']]]]), $json);
        }
        return new HttpResponse(404, 'a dry round reads no page');
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->asked[] = ['path' => $path, 'q' => (array) (json_decode($body, true) ?: [])];
        if (str_ends_with($path, '/serp/resolve')) { return new HttpResponse(200, $body, ['Content-Type' => 'application/json', 'Ujb-credits' => '0']); }
        return new HttpResponse(404, 'a dry round reads no page');
    }
}
