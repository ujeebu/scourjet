<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, WorkspaceContext};
use App\Lib\Harvester\Llm\{SpendProbe, TaphraLlm, Unmetered};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunExecutor, RunServiceFactory};
use App\Test\Production\TempDir;
use App\Test\Support\{MeteringProof, ScriptedModel};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * Every AI call the app makes is metered: counted from the API's usage by a meter (a pass's LlmMeter,
 * or the pass's while one is set: ActiveLlmMeter) or a spend probe (SpendProbe: planning, the pass end,
 * the self-check, and every action a person takes outside a pass: Service\AiActions). A call counted by
 * neither is billed to nobody and in no budget; it is written to the error log (Llm\Unmetered).
 *
 * Proved four ways:
 * - the inventory: ScourJet's one AI client (Llm\TaphraLlm) is built only where this test lists it, in app/
 *   and bin/, each with a meter or with the reason its calls are metered elsewhere; every class that asks
 *   the AI (calls ->complete or ->extract on an Llm) is listed, with the files that build it;
 * - the structure (Support\MeteringProof, over all of app/): no public method outside the AI layer reaches
 *   an AI call except inside a metered span (the AI call itself inside act(), passEndAi() or a probe), every
 *   caller found through the code (through a local variable too, when the method states its type), not taken
 *   from a list; no probe throws its dollars away; the review's mutations, which take a call out of its meter
 *   or drop a probe's dollars, are each rejected;
 * - the workers in bin/ build their client with no meter of their own (a stray call is logged, never kept in a
 *   meter no one bills) and call only facade methods the structure shows metered;
 * - the run: a search created, planned, run, steered, reviewed, given feedback and marks, and drafted again
 *   from Setup, through the web app's own wiring against a model that reports usage: not one call is counted
 *   nowhere.
 */
final class MeteredAiCallsTest extends TestCase
{
    /**
     * Where the app builds its AI client, and how the calls of each client are metered: 'meter' (the second argument,
     * a run's LlmMeter), or why one built with none is metered all the same. file => [count, how].
     */
    private const CLIENTS = [
        'app/Console/HarvestCampaignCommand.php' => [2, 'meter'],
        'app/Console/HarvestRunCommand.php' => [2, 'meter'],
        'app/Lib/Harvester/HarvesterFactory.php' => [5, 'meter'],
        'app/Lib/Harvester/Service/EngineRunExecutor.php' => [4, 'meter'],
        // The web app's and the workers' client: every service that asks it meters the call (the second check).
        'app/Lib/Harvester/Service/RunServiceProvider.php' => [2, 'none: its calls are metered by the services that make them'],
        // The row-kind net's: asked only at a pass end, under the pass's meter and a probe (RunCoordinator::passEndAi).
        'app/Lib/Harvester/Service/RunServiceFactory.php' => [1, 'none: the pass end sets the pass meter and a probe around it'],
        // Operator console commands: no account is billed (self-hosted CLI tools); their calls are logged as metered nowhere.
        'app/Console/HarvestFeedbackCommand.php' => [1, 'none: an operator CLI tool, billed to no account'],
        'app/Console/HarvestInitCommand.php' => [1, 'none: an operator CLI tool, billed to no account'],
        'app/Console/HarvestReviewCommand.php' => [1, 'none: an operator CLI tool, billed to no account'],
        // The workers the app starts: the web app's services (fileBacked), with no meter of their own (WORKERS below).
        'bin/scourjet-run.php' => [1, 'none: a worker; its services meter each call where it is made'],
        'bin/scourjet-plan.php' => [1, 'none: a worker; its services meter each call where it is made'],
        'bin/scourjet-scheduler.php' => [1, 'none: a worker; its services meter each call where it is made'],
        'bin/scourjet-pass-end.php' => [1, 'none: a worker; its services meter each call where it is made'],
        // The Go scheduler's start of a refresh (refresh_core): the web app's services, as the cron scheduler's.
        'bin/scourjet-refresh.php' => [1, 'none: a worker; its services meter each call where it is made'],
        // The content check's client (hosted on ScourJet's key, self-hosted on the install's Anthropic key): its one call is metered by its spend probe
        // (Policy\ContentPolicy::check), the check's dollars then paid as the search's planning or as an action (PolicySpend).
        'app/Lib/Harvester/Policy/PolicyCheck.php' => [2, 'none: the content check meters its call with its spend probe'],
        // Engine v2's deciding model: the source plan's client has no meter (asked only in planning, under its spend probe, as the
        // planner); a reconsideration's is built per pass on the pass's own meter (V2Pass hands it the pass's LlmMeter).
        'app/Lib/Engine/DecidingModel.php' => [1, 'meter'],
        // Engine v2's judged samples (source_samples): the fast model's client built per pass on the pass's own meter (V2Pass::sampleClient).
        'app/Lib/Engine/Run/V2Pass.php' => [1, 'meter'],
        // Operator offline tools: billed to no account.
        'bin/audit-precheck.php' => [1, 'meter'],
        'bin/replay-record.php' => [1, 'none: re-records a call for an offline replay, billed to no account'],
        // The request clarity live check (operator, paid, the reading only): its spend is counted by its own probe under its cap.
        // The assistant's live check (operator, paid, on a scratch copy of a search): its calls are the assistant's own, each an action (AiActions).
        'bin/assist-answer-check.php' => [1, 'none: an operator live check; each call is an action of the scratch search, billed to no account'],
        'bin/clarity-check.php' => [1, 'none: an operator live check of the request\'s reading on a scratch storage, billed to no account; each call priced by SpendProbe from the API\'s own usage and held under its --cap-usd'],
    ];

    /** The workers the app starts, and the facade methods each calls: each must be one the structure shows metered. */
    private const WORKERS = ['bin/scourjet-run.php', 'bin/scourjet-plan.php', 'bin/scourjet-scheduler.php', 'bin/scourjet-pass-end.php', 'bin/scourjet-refresh.php'];

    /** Each class that asks the AI, and the files that build it (the inventory of AI callers). */
    private const CALLERS = [
        'ConfigSynthesizer' => ['app/Console/HarvestInitCommand.php', 'app/Lib/Harvester/Service/RunServiceFactory.php'],
        'CampaignEvaluator' => ['app/Lib/Harvester/HarvesterFactory.php', 'app/Lib/Harvester/Service/EngineRunExecutor.php'],
        'RetrospectiveAnalyst' => ['app/Console/HarvestCampaignCommand.php', 'app/Console/HarvestRunCommand.php'],
        'LlmExtractor' => ['app/Lib/Harvester/HarvesterFactory.php'],
        // The row-kind net's (at a pass end, under passEndAi) and engine v2's judged samples' (on the pass's meter: MeteringProof::METERED_CALLS).
        'KindCheck' => ['app/Lib/Engine/Run/V2Pass.php', 'app/Lib/Harvester/Service/RunServiceFactory.php'],
        'RowJudge' => ['app/Lib/Harvester/HarvesterFactory.php', 'app/Lib/Harvester/Service/EngineRunExecutor.php'],
        'Planner' => ['app/Console/HarvestCampaignCommand.php', 'app/Console/HarvestRunCommand.php', 'app/Lib/Harvester/Service/RunServiceFactory.php'],
        // CandidateRows builds one with no AI client (its mappings only).
        'RecipeFieldMapper' => ['app/Lib/Harvester/Discovery/CandidateRows.php', 'app/Lib/Harvester/HarvesterFactory.php'],
        'RevealDiscovery' => ['app/Lib/Harvester/Service/EngineRunExecutor.php'],
        'SingleRecordExtractor' => ['app/Console/HarvestReviewCommand.php', 'app/Lib/Harvester/HarvesterFactory.php', 'app/Lib/Harvester/Service/EngineRunExecutor.php'],
        'CycleReviewer' => ['app/Lib/Harvester/Service/RunServiceFactory.php'],
        'FeedbackInterpreter' => ['app/Console/HarvestFeedbackCommand.php', 'app/Console/HarvestReviewCommand.php', 'app/Lib/Harvester/Service/RunServiceFactory.php'],
        'FeedbackProposer' => ['app/Console/HarvestReviewCommand.php', 'app/Lib/Harvester/Service/RunServiceFactory.php'],
        // A steering note read for the searches (relation_direction): each call an action (AiActions, kind notes).
        'NoteSearches' => ['app/Lib/Harvester/Service/RunServiceFactory.php'],
        // A change to the plan read (change_cards): with the planning before the first pass (PlanWorkflow::counted), an action after it (kind change).
        'ChangeInterpreter' => ['app/Lib/Harvester/Service/RunServiceFactory.php'],
        // A message typed after a run read first (SteerAsk), on the change interpreter's own client: each call an action (kind change).
        'SteerReader' => ['app/Lib/Harvester/Steering/ChangeInterpreter.php'],
        // A question about a search answered (the plan-and-data assistant): each call an action (QuestionAnswers, kind answer).
        'AnswerPrompt' => ['app/Lib/Harvester/Service/RunServiceFactory.php'],
        // SelfCheck builds one with no AI client when the LLM budget is spent.
        'PassSelfCheck' => ['app/Lib/Harvester/Service/RunServiceFactory.php', 'app/Lib/Harvester/Service/SelfCheck.php'],
        'AssignmentReader' => ['app/Lib/Harvester/Understanding/Wiring.php'],
        // The content check's classifier: asked only inside ContentPolicy::check's spend probe.
        'PolicyClassifier' => ['app/Lib/Harvester/Policy/ContentPolicy.php'],
        // Engine v2's source plan (the drafter port, under planning's probe) and its reconsideration (on the pass's meter).
        'SourcePlanDrafter' => ['app/Lib/Harvester/Service/RunServiceFactory.php'],
        'Reconsider' => ['app/Lib/Engine/Run/V2Pass.php'],
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    /** @return list<string> every PHP file under app/ (and bin/ with $bin), relative to the root */
    private function appFiles(bool $bin = false): array
    {
        $out = [];
        foreach ($bin ? ['app', 'bin'] : ['app'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (str_ends_with($f->getPathname(), '.php')) { $out[] = substr($f->getPathname(), strlen($this->root) + 1); }
            }
        }
        sort($out);
        return $out;
    }

    /** The top-level arguments of the call whose parenthesis opens at $from - 1, trimmed. @return list<string> */
    private static function arguments(string $src, int $from): array
    {
        $args = []; $cur = ''; $depth = 0;
        for ($i = $from, $n = strlen($src); $i < $n; $i++) {
            $c = $src[$i];
            if (in_array($c, ['(', '[', '{'], true)) { $depth++; }
            if (in_array($c, [')', ']', '}'], true)) {
                if ($depth === 0) { $args[] = trim($cur); break; }
                $depth--;
            }
            if ($c === ',' && $depth === 0) { $args[] = trim($cur); $cur = ''; continue; }
            $cur .= $c;
        }
        return $args;
    }

    public function test_the_app_builds_its_ai_client_only_where_listed_each_with_a_meter_or_a_stated_reason(): void
    {
        $found = [];
        foreach ($this->appFiles(true) as $file) {
            $src = (string) file_get_contents($this->root . '/' . $file);
            if (!preg_match_all('/new\s+(?:\\\\?App\\\\Lib\\\\Harvester\\\\Llm\\\\)?TaphraLlm\(/', $src, $m, PREG_OFFSET_CAPTURE)) { continue; }
            $metered = 0;
            foreach ($m[0] as [$new, $at]) {
                // The second argument is the meter: present and not null.
                $args = self::arguments($src, $at + strlen($new));
                if (isset($args[1]) && $args[1] !== '' && strtolower($args[1]) !== 'null') { $metered++; }
            }
            $found[$file] = [count($m[0]), $metered];
        }
        ksort($found);
        // The places this tree has (the public tree leaves some evaluation scripts out).
        $expected = array_filter(self::CLIENTS, fn(string $file): bool => is_file($this->root . '/' . $file), ARRAY_FILTER_USE_KEY);
        ksort($expected);
        $this->assertSame(array_keys($expected), array_keys($found), 'a new place builds the AI client: list it in CLIENTS with how its calls are metered');
        foreach ($expected as $file => [$count, $how]) {
            $this->assertSame($count, $found[$file][0], "$file builds the client $count times");
            $this->assertSame($how === 'meter' ? $count : 0, $found[$file][1], "$file: " . ($how === 'meter' ? 'each with a meter' : 'with no meter (' . $how . ')'));
        }
    }

    public function test_every_class_that_asks_the_ai_is_listed_with_the_files_that_build_it(): void
    {
        $callers = [];
        foreach ($this->appFiles() as $file) {
            if (str_starts_with($file, 'app/Lib/Harvester/Llm/')) { continue; }   // the client itself
            $src = (string) file_get_contents($this->root . '/' . $file);
            if (preg_match('/\$this->llm\??->(extract|complete)\(/', $src)) { $callers[] = basename($file, '.php'); }
        }
        sort($callers);
        $listed = array_keys(self::CALLERS);
        sort($listed);
        $this->assertSame($listed, $callers, 'a class that asks the AI is new: list it in CALLERS, and say how its calls are metered');

        foreach (self::CALLERS as $class => $files) {
            $built = [];
            foreach ($this->appFiles() as $file) {
                if (preg_match('/new\s+(?:\\\\?[A-Za-z\\\\]+\\\\)?' . $class . '\(/', (string) file_get_contents($this->root . '/' . $file))) { $built[] = $file; }
            }
            $this->assertSame($files, $built, "$class is built only where listed");
        }
    }

    public function test_no_public_method_outside_the_ai_layer_reaches_an_ai_call_unmetered(): void
    {
        $proof = new MeteringProof(MeteringProof::tree($this->root));
        $this->assertSame([], $proof->violations(), 'a public method reaches the AI outside any meter: put the AI call inside act(), passEndAi() or a probe');
        // A call trusted to be metered by its instance's client: that class is built, somewhere, on a client with a meter.
        foreach (array_keys(MeteringProof::METERED_CALLS) as $edge) {
            $callee = explode('::', explode(' -> ', $edge)[1])[0];
            $metered = array_filter(self::CALLERS[$callee] ?? [], static fn(string $f): bool => (self::CLIENTS[$f][1] ?? '') === 'meter');
            $this->assertNotSame([], $metered, "$edge: its $callee is built where the client has a pass's meter");
        }
        // The wrappers trusted to meter what they are handed are named, never matched by a method's name, and each is held to its body.
        $this->assertSame(['PlanWorkflow::counted', 'AiActions::run'], array_keys(MeteringProof::WRAPPERS));
        $this->assertSame([], $proof->wrapperFaults(), 'each wrapper calls what it is handed only inside a probe, or hands it to one that does');
        // The proof sees the AI where it is: the five actions' calls reach it, each only inside its act().
        $reach = $proof->reaching();
        foreach (['FeedbackInterpreter::interpret', 'CycleReviewer::review', 'FeedbackProposer::propose', 'Planner::plan', 'KindCheck::check', 'PolicyClassifier::classify',
            'ChangeInterpreter::read', 'AnswerPrompt::ask'] as $m) {
            $this->assertArrayHasKey($m, $reach, "$m asks the AI");
        }
        foreach (['ReviewWorkflow::steer', 'ReviewWorkflow::steerProfile', 'ReviewWorkflow::reviewCycle', 'ReviewWorkflow::proposeFeedback',
            'ReviewWorkflow::applyFeedback', 'ReviewWorkflow::interpretMarksIfChanged', 'RunService::steer', 'RunService::draftPlan', 'PlanWorkflow::planAndBegin',
            'ContentPolicy::check', 'RunService::createFromPrompt', 'RunService::checkNote', 'PlanWorkflow::draftPlanCounted', 'ChangeReader::read',
            'RunService::readChange', 'QuestionAnswers::answer', 'PlanDataAssistant::reply', 'PlanDataAssistant::ask'] as $m) {
            $this->assertArrayNotHasKey($m, $reach, "$m meters its AI");
        }
    }

    public function test_the_proof_rejects_each_mutation_that_takes_a_call_out_of_its_meter(): void
    {
        $f = json_decode((string) file_get_contents($this->root . '/test/fixtures/metering-mutations/mutations.json'), true);
        $this->assertCount(14, $f['mutations']);
        $tree = MeteringProof::tree($this->root);
        foreach ($f['mutations'] as $mut) {
            $this->assertSame(1, substr_count($tree[$mut['file']], $mut['search']), "{$mut['name']}: its text is in the tree once");
            $mutated = $tree;
            $mutated[$mut['file']] = str_replace($mut['search'], $mut['replace'], $tree[$mut['file']]);
            $this->assertArrayHasKey($mut['rejects'], (new MeteringProof($mutated))->violations(), "{$mut['name']}: rejected");
        }
    }

    public function test_the_workers_build_their_client_with_no_meter_and_call_only_metered_facade_methods(): void
    {
        $reach = (new MeteringProof(MeteringProof::tree($this->root)))->reaching();
        foreach (self::WORKERS as $file) {
            $src = (string) file_get_contents($this->root . '/' . $file);
            $this->assertSame(1, preg_match_all('/new\s+(?:\\\\?App\\\\Lib\\\\Harvester\\\\Llm\\\\)?TaphraLlm\(/', $src, $m, PREG_OFFSET_CAPTURE), $file);
            $this->assertSame('null', self::arguments($src, $m[0][0][1] + strlen($m[0][0][0]))[1] ?? '', "$file: no meter of its own, so no call hides in a meter no one bills");
            preg_match_all('/\$svc->(\w+)\(/', $src, $calls);
            $this->assertNotSame([], $calls[1], $file);
            foreach (array_unique($calls[1]) as $method) {
                $this->assertArrayNotHasKey('RunService::' . $method, $reach, "$file calls RunService::$method, which must meter its AI");
            }
        }
    }

    public function test_a_call_counted_by_nothing_is_told_in_the_log(): void
    {
        Unmetered::forget();
        ScriptedModel::install(static fn(): array => ['{"ok":true}', ['input_tokens' => 1000, 'output_tokens' => 200]]);
        $prev = ini_set('error_log', '/dev/null');
        try {
            (new TaphraLlm('claude-haiku-4-5-20251001', null, 'llm', 'openai'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'hello']]);
            $this->assertCount(1, Unmetered::seen(), 'no meter, no probe: told');
            $this->assertEqualsWithDelta(0.002, Unmetered::seen()[0]['usd'], 1e-12);
            $this->assertSame('MeteredAiCallsTest', Unmetered::seen()[0]['caller']);
            Unmetered::forget();
            $probe = SpendProbe::start();
            (new TaphraLlm('claude-haiku-4-5-20251001', null, 'llm', 'openai'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'hello']]);
            $this->assertEqualsWithDelta(0.002, $probe->stop(), 1e-12);
            $this->assertSame([], Unmetered::seen(), 'a probe counted it');
        } finally {
            ini_set('error_log', (string) $prev);
            AI::reset();
            Unmetered::forget();
        }
    }

    public function test_a_search_planned_run_steered_reviewed_and_marked_through_the_web_wiring_makes_no_unmetered_call(): void
    {
        $dir = TempDir::make('sj_metered_');
        putenv('SCOURJET_STORAGE=' . $dir);
        putenv('SJ_PARKED_OFF=kind_net');
        Unmetered::forget();
        $calls = ScriptedModel::install(static function (string $system, string $user, array $schema): array {
            $usage = ['input_tokens' => 1500, 'output_tokens' => 300];
            if (str_contains($system, 'durable steering')) { return ['{"guidance":"Only bakeries with a website"}', $usage]; }
            if (str_contains($system, 'review a finished web-data harvest')) { return ['{"insights":["x"],"suggested_queries":["y"]}', $usage]; }
            if (str_contains($system, 'data-quality critic')) { return ['{"summary":"s","blanket_guidance":"g","pattern_rules":[],"row_marks":[]}', $usage]; }
            if (str_contains($system, 'usage policy')) { return ['{"decision":"allow","category":"none","severity":"normal","confidence":0.97}', $usage]; }
            if (str_contains($system, 'change to the plan')) {
                $same = ['changed' => false, 'after' => ''];
                return [(string) json_encode(['request' => $same, 'row_kind' => $same, 'row_criteria' => $same, 'where' => $same, 'conditions' => [], 'columns_add' => [],
                    'columns_remove' => [], 'searches_drop' => [], 'searches_add' => [], 'site_searches_drop' => [], 'rows_only' => true, 'unchanged_why' => 'About rows.']), $usage];
            }
            return ['{}', $usage];   // planning and the self-check: answers they cannot use, billed all the same
        });
        try {
            $exec = new class implements RunExecutor {
                public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
                {
                    $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                    for ($i = 0; $i < 3; $i++) { $onRow(['name' => 'Bakery ' . bin2hex(random_bytes(3))], ['url' => 'https://dir.example/' . bin2hex(random_bytes(3))]); }
                    return ['credits' => 0.0, 'stopReason' => 'unproductive_sources', 'llmUsd' => 0.01, 'llmCredits' => 10.0];
                }
            };
            // The web app's wiring: one client, no meter of its own (RunServiceProvider), and the content check the front controller
            // installs on that same client (Policy\PolicyCheck::forApp): each person-written text below is checked, metered by its probe.
            $client = new TaphraLlm('claude-haiku-4-5-20251001', null, 'llm', 'openai');
            $svc = RunServiceFactory::fileBacked($dir, $client, $exec, false, new FileCancellationStore($dir . '/cancel'));
            \App\Lib\Harvester\Policy\ContentChecks::install(\App\Lib\Harvester\Policy\PolicyCheck::of(new \App\Lib\Harvester\Policy\ContentPolicy($client, $dir . '/policy')));
            // A request planned in this process (its planning fails on the scripted answers: its AI is counted all the same).
            try { $svc->createFromPrompt(new WorkspaceContext('ws_metered', 'local'), 'Bakeries in Porto with a website'); } catch (\Throwable) {}
            $ds = $svc->createCustomDataset(new WorkspaceContext('ws_metered', 'local'), 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true]]);
            $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['bakeries porto']], PlanStatus::Draft, [], [], [], null, null);
            (new FilePlanVersionRepository($dir . '/plans'))->save($pv);
            $svc->approvePlan($pv->id);
            $change = ['request' => 'Bakeries in Porto', 'row' => 'bakery', 'criteria' => '', 'where' => 'Porto', 'columns' => ['name'],
                'searches' => ['bakeries porto'], 'site_searches' => [], 'rows_cap' => 0];
            $svc->readChange($ds->id, $change, 'Only bakeries with a website');   // a change read before the first pass: with its planning
            $svc->searchLoop()->begin($ds->id);   // a pass and its self-check
            $svc->readChange($ds->id, $change, 'Only bakeries with a website');   // and after it: an action of its own
            $rows = $svc->rows($ds->id);
            $svc->steer($ds->id, 'Only bakeries with a website');
            $svc->reviewCycle($ds->id);
            $svc->proposeFeedback($ds->id);
            $svc->applyFeedback($ds->id, [$rows[0]->id => ['action' => 'cut', 'reason' => 'no website']], 'Prefer websites');
            $svc->markRows($ds->id, [$rows[1]->id], 'cut', [$rows[1]->id => 'not a bakery']);
            $svc->searchLoop()->begin($ds->id);   // the marks read at the pass's start
            try { $svc->draftPlan($ds->id); } catch (\Throwable) {}   // Setup's "Draft a plan"

            $this->assertGreaterThanOrEqual(9, count($calls), 'the model was asked by each step');
            $this->assertCount(2, array_filter((array) $calls, static fn($c): bool => str_contains((string) $c['system'], 'change to the plan')), 'the change was read twice');
            $policy = array_filter((array) $calls, static fn($c): bool => str_contains((string) json_encode($c), 'usage policy'));
            $this->assertGreaterThanOrEqual(3, count($policy), 'the content check was asked too (the request, the steering note, the feedback note)');
            $this->assertSame([], Unmetered::seen(), 'every call was counted by a meter or a probe');
        } finally {
            \App\Lib\Harvester\Policy\ContentChecks::install(null);
            putenv('SCOURJET_STORAGE');
            putenv('SJ_PARKED_OFF');
            AI::reset();
            Unmetered::forget();
            TempDir::remove($dir, 'sj_metered_');
        }
    }
}
