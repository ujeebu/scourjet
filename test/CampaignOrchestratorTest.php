<?php
namespace App\Test;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Store\ArrayRunRecorder;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

class CampaignOrchestratorTest extends TestCase
{

    /**
     * The real page reader over the test's Ujeebu provider: /markdown (billed like the old
     * /extract response) read by an LLM that answers $extractJson's entries.
     */
    private function reader(UjeebuProvider $uj, string $extractJson): UjeebuPageReader
    {
        $entries = json_decode($extractJson, true)['data']['entries'] ?? [];
        return new UjeebuPageReader($uj, null, new LlmExtractor((new FakeLlm())->pushExtract(['rows' => $entries]), 'm'), new RecipeFieldMapper(null, 'm', null));
    }
    /** @return array{0:CampaignOrchestrator,1:InMemoryRowSink,2:ArrayRunRecorder,3:CostMeter,4:Llm} */
    private function build(array $configOverrides, Llm $judgeLlm, ?array $entries = null, ?\App\Lib\Harvester\Store\RowSink $sink = null): array
    {
        $serp = json_encode(['organic_results' => [['title' => 'Dir', 'link' => 'https://dir.test/d', 'position' => 1]]]);
        $entries ??= [
            ['name' => 'Austin Dental', 'contact' => '100 Congress Ave, Austin', 'phone' => '(512) 555-0142'],
            ['name' => 'Cardiology Z', 'contact' => '200 Barton Springs, Austin', 'phone' => '(512) 555-0188'],
        ];
        $extract = json_encode(['page_type' => 'directory', 'data' => ['entries' => $entries]]);
        // The listing page shows what is read from it (a value its page does not show is unverified).
        $markdown = implode("\n", array_map(static fn(array $e): string => '- ' . implode(' | ', array_map('strval', $e)), $entries));
        $http = (new ArrayHttpTransport())
            ->on('/serp', new HttpResponse(200, $serp, ['Ujb-credits' => '25']))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => $markdown]), ['Ujb-credits' => '10']));
        $meter = new CostMeter();
        $uj = new UjeebuProvider($http, $meter, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);

        $config = JobConfig::fromArray(array_merge([
            'objective' => 'Find dentists in Austin',
            'schema' => [
                ['name' => 'name',    'type' => 'string', 'required' => true,  'priority' => 'high'],
                ['name' => 'phone',   'type' => 'phone',  'required' => true,  'priority' => 'high', 'validator' => 'phone:US'],
                ['name' => 'address', 'type' => 'string', 'required' => false, 'priority' => 'med'],
            ],
            'dedup_key' => ['phone', 'name'],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 1, 'target_rows' => 0],
        ], $configOverrides));

        $orch = new CampaignOrchestrator(
            new Discoverer($uj, $this->reader($uj, $extract)),
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge($judgeLlm, 'haiku'),
            new RowEnricher($uj),
            new CampaignEvaluator(new FakeLlm(), 'sonnet'),
            $sink ??= new InMemoryRowSink(),
            $rec = new ArrayRunRecorder(),
            $meter,
            $config,
        );
        return [$orch, $sink, $rec, $meter, $judgeLlm];
    }

    private function plan(): Plan
    {
        return Plan::fromArray([
            'discovery_mode' => 'search',
            'steps' => [['tool' => 'serp.search', 'params' => ['search' => 'dentist directory Austin'], 'purpose' => 'find']],
            'seed_queries' => ['dentist directory Austin'],
            'estimated_credits' => 100,
        ]);
    }

    public function test_wall_clock_deadline_stops_the_run(): void
    {
        $judgeLlm = new FakeLlm();
        [$orch] = $this->build(['budget' => ['max_credits' => 100000, 'max_iterations' => 50]], $judgeLlm);
        // deadline=1000, injected clock already past it → the run stops immediately on 'deadline'.
        $summary = $orch->run($this->plan(), 'dentists', 1000, static fn(): int => 5000);
        $this->assertSame('deadline', $summary->stopReason);
    }

    public function test_plateau_tolerance_halts_when_enough_cursors_of_a_round_are_dry(): void
    {
        // SERP returns a link but extraction yields NO rows → every seed query is "dry".
        $serp = json_encode(['organic_results' => [['title' => 'X', 'link' => 'https://dry.test/d', 'position' => 1]]]);
        $extract = json_encode(['page_type' => 'directory', 'data' => ['entries' => []]]);
        $http = new ArrayHttpTransport();
        foreach (range(1, 10) as $_) { $http->on('/serp', new HttpResponse(200, $serp, ['Ujb-credits' => '25'])); }
        $http->on('/markdown', new HttpResponse(200, '{"markdown":"listing page"}', ['Ujb-credits' => '10']));
        $meter = new CostMeter();
        $uj = new UjeebuProvider($http, $meter, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);

        $config = JobConfig::fromArray([
            'objective' => 'Find dentists',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
            'budget'  => ['max_credits' => 1000000, 'max_iterations' => 100, 'plateau_tolerance_pct' => 30],
        ]);
        $orch = new CampaignOrchestrator(
            new Discoverer($uj, $this->reader($uj, $extract)),
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'haiku'),
            new RowEnricher($uj),
            new CampaignEvaluator(new FakeLlm(), 'sonnet'),
            new InMemoryRowSink(),
            new ArrayRunRecorder(),
            $meter,
            $config,
        );
        // 10 planned seed queries that all lead to the same empty listing. One round (all ten
        // queries allowed in it) searches them all and reads the listing: the 9 queries that found nothing new and the listing
        // are dry (past the 30% tolerance) and nothing open is left unread, so the pass halts.
        $plan = Plan::fromArray([
            'discovery_mode' => 'search',
            'seed_queries'   => array_map(static fn($i) => "dead query $i", range(1, 10)),
            'estimated_credits' => 100,
        ]);

        $orch->queriesPerRound(10);
        $summary = $orch->run($plan, 'ds');

        $this->assertSame('unproductive_sources', $summary->stopReason, 'halts on the dry-cursor tolerance');
        $this->assertSame(0, $summary->totalRows);
        $this->assertCount(1, $summary->iterations, 'after one round');
        $sp = $summary->retrospective['seed_productivity'];
        $this->assertSame(10, $sp['planned'], 'the cursors the round read: 9 queries and the listing');
        $this->assertSame(10, $sp['dry']);
        $this->assertContains('https://dry.test/d', $sp['dry_seeds']);
        $this->assertSame(30, $sp['tolerance_pct']);
    }

    public function test_default_path_keeps_validated_rows_without_any_llm_call(): void
    {
        $judgeLlm = new FakeLlm();
        [$orch, $sink, $rec, , $judge] = $this->build([], $judgeLlm);

        $summary = $orch->run($this->plan(), 'dentists');

        $this->assertSame(2, $summary->totalRows, 'gate keeps both validated rows');
        $this->assertSame([], $judge->calls, 'no per-row LLM judging on the default path');
        $this->assertSame('max_iterations', $summary->stopReason);
        $this->assertSame(1.0, $summary->coverage['phone']);
        $this->assertSame(35, $summary->totalCredits);

        // retrospective is built deterministically for the exploration loop
        $this->assertSame('max_iterations', $summary->retrospective['stop_reason']);
        $this->assertSame('dir.test', $summary->retrospective['sources'][0]['domain']);
        $this->assertSame(2, $summary->retrospective['sources'][0]['rows']);
    }

    public function test_a_pages_own_duplicates_merge_into_one_candidate(): void
    {
        // The same practice listed twice on one page (once with its address, once without):
        // the resolver's keys (here the shared phone, with agreeing names) fold them into one row
        // that keeps the address. Without a user dedup key the two would differ.
        [$orch, $sink] = $this->build(['dedup_key' => []], new FakeLlm(), [
            ['name' => 'Austin Family Dental', 'phone' => '(512) 555-0142'],
            ['name' => 'Austin Family Dental Care', 'contact' => '100 Congress Ave, Austin', 'phone' => '512-555-0142'],
            ['name' => 'Cardiology Z', 'contact' => '200 Barton Springs, Austin', 'phone' => '(512) 555-0188'],
        ]);

        $summary = $orch->run($this->plan(), 'dentists');

        $this->assertSame(2, $summary->totalRows);
        $rows = array_values($sink->rows);
        $this->assertSame('Austin Family Dental', $rows[0]->data['name']);
        $this->assertSame('100 Congress Ave, Austin', $rows[0]->data['address'] ?? null);
    }

    public function test_a_folded_duplicate_is_handed_over_as_a_sighting_with_its_conflicting_value(): void
    {
        $calls = [];
        $sink = new \App\Lib\Harvester\Service\Engine\CallbackRowSink(new InMemoryRowSink(), function (array $data, array $prov) use (&$calls): void {
            $calls[] = [$data, $prov];
        });
        [$orch] = $this->build(['dedup_key' => []], new FakeLlm(), [
            ['name' => 'Austin Family Dental', 'contact' => '100 Congress Ave, Austin', 'phone' => '(512) 555-0142'],
            ['name' => 'Austin Family Dental Care', 'contact' => '9 Other St, Austin', 'phone' => '512-555-0142'],
        ], $sink);

        $orch->run($this->plan(), 'dentists');

        $this->assertCount(2, $calls, 'the candidate, then its duplicate');
        $this->assertArrayNotHasKey('sighting', $calls[0][1]);
        $this->assertTrue($calls[1][1]['sighting'], 'the duplicate may only merge');
        $this->assertSame('9 Other St, Austin', $calls[1][0]['address'], 'its conflicting value reaches the merge');
        $this->assertSame('100 Congress Ave, Austin', $calls[0][0]['address'], 'the first value stays');
    }

    public function test_a_default_dedup_key_on_the_name_does_not_fold_namesakes_on_a_page(): void
    {
        // Same name, different phones and addresses: two entities unless the user said the
        // name is unique.
        $entries = [
            ['name' => 'Austin Dental', 'contact' => '100 Congress Ave, Austin', 'phone' => '(512) 555-0142'],
            ['name' => 'Austin Dental', 'contact' => '200 Barton Springs, Austin', 'phone' => '(512) 555-0188'],
        ];
        [$orch] = $this->build(['dedup_key' => ['name'], 'dedup_key_user_set' => false], new FakeLlm(), $entries);
        $this->assertSame(2, $orch->run($this->plan(), 'dentists')->totalRows, 'a default key is no user rule');

        [$orch] = $this->build(['dedup_key' => ['name'], 'dedup_key_user_set' => true], new FakeLlm(), $entries);
        $this->assertSame(1, $orch->run($this->plan(), 'dentists')->totalRows, "the user's own key folds them");
    }

    public function test_a_default_dedup_key_is_an_ordinary_strong_key_on_a_page(): void
    {
        // Two practices at one address with different names and phones.
        $entries = [
            ['name' => 'Austin Dental', 'contact' => '100 Congress Ave, Austin', 'phone' => '(512) 555-0142'],
            ['name' => 'Cardiology Z', 'contact' => '100 Congress Ave, Austin', 'phone' => '(512) 555-0188'],
        ];
        [$orch] = $this->build(['dedup_key' => ['address'], 'dedup_key_user_set' => false], new FakeLlm(), $entries);
        $this->assertSame(2, $orch->run($this->plan(), 'dentists')->totalRows, 'a default key merges only under the identity rules');

        [$orch] = $this->build(['dedup_key' => ['address'], 'dedup_key_user_set' => true], new FakeLlm(), $entries);
        $this->assertSame(1, $orch->run($this->plan(), 'dentists')->totalRows, "the user's own key folds them");
    }

    public function test_engine_counts_only_rows_the_owner_inserted(): void
    {
        // Two directories list the same practice. The sink's owner (RunService) merges the
        // second listing into the stored row, so the engine's total is 3 entities, not 4.
        $serp = json_encode(['organic_results' => [
            ['title' => 'Dir A', 'link' => 'https://dir-a.test/d', 'position' => 1],
            ['title' => 'Dir B', 'link' => 'https://dir-b.test/d', 'position' => 2],
        ]]);
        $http = (new ArrayHttpTransport())
            ->on('/serp', new HttpResponse(200, $serp, ['Ujb-credits' => '25']))
            ->on('/markdown', new HttpResponse(200, '{"markdown":"listing page"}', ['Ujb-credits' => '10']))
            ->on('/markdown', new HttpResponse(200, '{"markdown":"listing page"}', ['Ujb-credits' => '10']));
        $meter = new CostMeter();
        $uj = new UjeebuProvider($http, $meter, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);
        $llm = (new FakeLlm())
            ->pushExtract(['rows' => [
                ['name' => 'Austin Dental', 'phone' => '(512) 555-0142'],
                ['name' => 'Cardiology Z', 'phone' => '(512) 555-0188'],
            ]])
            ->pushExtract(['rows' => [
                ['name' => 'Austin Dental', 'contact' => '100 Congress Ave, Austin', 'phone' => '(512) 555-0142'],
                ['name' => 'Ortho Y', 'phone' => '(512) 555-0199'],
            ]]);
        $reader = new UjeebuPageReader($uj, null, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null));
        $config = JobConfig::fromArray([
            'objective' => 'Find dentists in Austin',
            'schema' => [
                ['name' => 'name',    'type' => 'string', 'required' => true],
                ['name' => 'phone',   'type' => 'phone',  'required' => true, 'validator' => 'phone:US'],
                ['name' => 'address', 'type' => 'string'],
            ],
            'dedup_key' => [],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 1, 'target_rows' => 0],
        ]);
        $stored = [];
        $sink = new \App\Lib\Harvester\Service\Engine\CallbackRowSink(new InMemoryRowSink(), function (array $data) use (&$stored): string {
            if (isset($stored[$data['name']])) { return 'merged'; }
            $stored[$data['name']] = true;
            return 'inserted';
        });
        $orch = new CampaignOrchestrator(new Discoverer($uj, $reader), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'haiku'), new RowEnricher($uj), new CampaignEvaluator(new FakeLlm(), 'sonnet'),
            $sink, new ArrayRunRecorder(), $meter, $config);

        $summary = $orch->run($this->plan(), 'dentists');

        $this->assertSame(['Austin Dental', 'Cardiology Z', 'Ortho Y'], array_keys($stored));
        $this->assertSame(3, $summary->totalRows, 'the merged listing is not counted as a new row');
    }

    public function test_target_rows_stops_saving_inside_a_page(): void
    {
        // One page yields two valid rows; the target is 1. The run must not overshoot by a page. With keep_accepted_rows off
        // (on as committed, it stores the rest of a page already read: KeepAcceptedRowsTest).
        $was = getenv(\App\Lib\Harvester\Parked::OFF_ENV);
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=keep_accepted_rows');
        try {
            [$orch, $sink] = $this->build(['budget' => ['max_credits' => 100000, 'max_iterations' => 5, 'target_rows' => 1]], new FakeLlm());
            $summary = $orch->run($this->plan(), 'dentists');
        } finally {
            putenv($was === false ? \App\Lib\Harvester\Parked::OFF_ENV : \App\Lib\Harvester\Parked::OFF_ENV . '=' . $was);
        }

        $this->assertSame(1, $summary->totalRows);
        $this->assertCount(1, $sink->rows);
        $this->assertSame('target_rows', $summary->stopReason);
    }

    public function test_budget_met_still_persists_already_discovered_rows(): void
    {
        // Discovery costs 35 cr (serp 25 + extract 10); the cap is 35. So by the time the two
        // non-escalated rows are upserted the budget is already met. Saving a row is free (no
        // credits), so they MUST still persist — a prior bug `break`-ed the loop and dropped
        // every already-discovered row when a non-escalated row hit the met budget. (The cap was
        // 30, passed by the page read: a request whose worst does not fit is no longer sent.)
        $judgeLlm = new FakeLlm();
        [$orch, $sink] = $this->build(['budget' => ['max_credits' => 35, 'max_iterations' => 1, 'target_rows' => 0]], $judgeLlm);

        $summary = $orch->run($this->plan(), 'dentists');

        $this->assertSame(2, $summary->totalRows, 'budget-met rows are saved, not discarded');
        $this->assertCount(2, $sink->rows);
    }

    public function test_semantic_filter_uses_llm_to_drop_off_target(): void
    {
        $judgeLlm = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'completeness' => 1.0, 'on_target' => true,  'plausible' => true, 'confidence' => 0.9, 'escalate' => false],
            ['index' => 1, 'completeness' => 0.5, 'on_target' => false, 'plausible' => true, 'confidence' => 0.8, 'escalate' => false],
        ]]);
        [$orch, $sink, , , $judge] = $this->build(['semantic_filter' => true], $judgeLlm);

        $summary = $orch->run($this->plan(), 'dentists');

        $this->assertSame(1, $summary->totalRows, 'LLM judge drops the off-target row');
        $this->assertCount(1, $judge->calls, 'exactly one batched judge call');
        $this->assertArrayHasKey('phone:+15125550142', $sink->rows);
        $this->assertArrayNotHasKey('phone:+15125550188', $sink->rows);
    }

    public function test_config_drained_hosts_are_skipped_without_any_exploration_profile(): void
    {
        // SERP returns a link on dir.test; the job statically marks dir.test as drained.
        // No exploration profile is set, so this proves the deterministic (config) skip path.
        [$orch, $sink, , $meter] = $this->build(['sources' => ['drained_hosts' => ['dir.test']]], new FakeLlm());

        $summary = $orch->run($this->plan(), 'dentists');

        $this->assertSame(0, $summary->totalRows, 'drained host never extracted');
        $this->assertSame(25, $meter->total(), 'only the serp call billed — no extract credits on the drained host');
        $this->assertCount(0, $sink->rows);
    }

    public function test_deadline_stops_the_cycle_before_spending_credits(): void
    {
        [$orch, , , $meter] = $this->build([], new FakeLlm());

        // wall-clock deadline already in the past -> first loop check trips
        $summary = $orch->run($this->plan(), 'dentists', deadline: 100, now: static fn(): int => 200);

        $this->assertSame('deadline', $summary->stopReason);
        $this->assertSame(0, $summary->totalRows);
        $this->assertSame(0, $meter->total(), 'no Ujeebu calls were made past the deadline');
    }

    public function test_judge_failure_degrades_to_gate_instead_of_crashing(): void
    {
        $throwing = new class implements Llm {
            public function complete(array $messages, array $opts = []): string { throw new \RuntimeException('llm down'); }
            public function extract(array $schema, array $messages, array $opts = []): array { throw new \RuntimeException('llm down'); }
        };
        [$orch, $sink] = $this->build(['semantic_filter' => true], $throwing);

        $summary = $orch->run($this->plan(), 'dentists');

        // judge threw -> kept the gate's validated rows rather than aborting the run
        $this->assertSame(2, $summary->totalRows);
        $this->assertSame('max_iterations', $summary->stopReason);
    }

    /**
     * Part 2 — budget guard: when two escalating rows (url present, phone missing) are
     * discovered and max_credits is exhausted after the first enrich scrape, the second
     * row must be stored with its listing data but WITHOUT phone (no second scrape call).
     * The run must complete cleanly (not crash or leave rows uninserted).
     */
    public function test_budget_guard_stops_enrichment_after_cap_is_reached(): void
    {
        // SERP → 25cr, extract → 10cr; both rows have url but NO phone → both escalate.
        // First enrich scrape → 2cr: total = 37. max_credits = 60 = 25 + 10 + a scrape's worst (25): the first enrich scrape
        // fits at its worst, the second (37 + 25 > 60) does not and is never sent.
        $serp = json_encode(['organic_results' => [['title' => 'Dir', 'link' => 'https://dir.test/d', 'position' => 1]]]);
        $extract = json_encode(['page_type' => 'directory', 'data' => ['entries' => [
            ['name' => 'Row A', 'address' => '1 Main St', 'url' => 'https://dir.test/a'],
            ['name' => 'Row B', 'address' => '2 Oak Ave',  'url' => 'https://dir.test/b'],
        ]]]);
        // First enrich scrape (Row A): returns a phone number + bills 2 credits.
        $scrapeA = '<ul itemprop="telephone"><li><a href="tel:+15125550001">(512) 555-0001</a></li></ul>';
        // Second enrich scrape (Row B): should NEVER be called — no response queued.
        $http = (new ArrayHttpTransport())
            ->on('/serp',    new HttpResponse(200, $serp,    ['Ujb-credits' => '25']))
            ->on('/markdown', new HttpResponse(200, '{"markdown":"listing page"}', ['Ujb-credits' => '10']))
            ->on('/scrape',  new HttpResponse(200, $scrapeA, ['Ujb-credits' => '2']));

        $meter = new CostMeter();
        $uj = new UjeebuProvider($http, $meter, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);

        // max_credits = 60: what is left after Row A's enrich (23) does not cover Row B's at its worst (25).
        $config = JobConfig::fromArray([
            'objective' => 'Find clinics',
            'schema' => [
                ['name' => 'name',    'type' => 'string', 'required' => true,  'priority' => 'high'],
                ['name' => 'phone',   'type' => 'phone',  'required' => true,  'priority' => 'high', 'role' => 'contact'],
                ['name' => 'address', 'type' => 'string', 'required' => false, 'priority' => 'med'],
                ['name' => 'url',     'type' => 'string', 'required' => false, 'priority' => 'low'],
            ],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 60, 'max_iterations' => 1, 'target_rows' => 0],
        ]);

        $orch = new CampaignOrchestrator(
            new Discoverer($uj, $this->reader($uj, $extract)),
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'haiku'),
            new RowEnricher($uj),
            new CampaignEvaluator(new FakeLlm(), 'sonnet'),
            $sink = new InMemoryRowSink(),
            new ArrayRunRecorder(),
            $meter,
            $config,
        );

        $plan = Plan::fromArray([
            'discovery_mode' => 'search',
            'steps' => [['tool' => 'serp.search', 'params' => ['search' => 'clinic directory'], 'purpose' => 'find']],
            'seed_queries' => ['clinic directory'],
            'estimated_credits' => 100,
        ]);

        $summary = $orch->run($plan, 'clinics');

        // Run completes without crashing (guard fires cleanly).
        $this->assertSame('max_iterations', $summary->stopReason,
            'run stops on max_iterations, not on a crash or unexpected stop reason');

        // Only the primary identity (name) is needed to store a row: Row A was enriched and has its
        // phone; Row B's enrichment was skipped by the budget guard and is stored incomplete.
        $this->assertSame(2, $summary->totalRows, 'Row A (enriched) and Row B (incomplete) are both stored');

        // Row A: enrich fired → phone populated.
        $rowAKey = null;
        foreach ($sink->rows as $key => $row) {
            if (($row->data['name'] ?? '') === 'Row A') { $rowAKey = $key; break; }
        }
        $this->assertNotNull($rowAKey, 'Row A must be in the sink');
        $this->assertSame('+15125550001', $sink->rows[$rowAKey]->data['phone'] ?? null,
            'Row A was enriched: phone extracted from the scrape');

        // Row B: enrich skipped (budget guard) → stored without its wanted phone, shown as incomplete.
        $rowB = null;
        foreach ($sink->rows as $row) {
            if (($row->data['name'] ?? '') === 'Row B') { $rowB = $row; break; }
        }
        $this->assertNotNull($rowB, 'Row B is stored');
        $this->assertArrayNotHasKey('phone', $rowB->data);
        $this->assertContains('phone', $rowB->missingFields, 'Row B is incomplete: its phone is still wanted');

        // Total credits: 25 (serp) + 10 (extract) + 2 (one scrape) = 37 exactly.
        $this->assertSame(37, $summary->totalCredits,
            'only one enrich scrape was billed — the second was blocked by the budget guard');
    }
}
