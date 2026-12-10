<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, TimeLimit, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/**
 * The Details side sheet on the workbook (GET /datasets/{id}/details/{tab}) and the Setup posts
 * behind it (settings, schema, plan edit, delete). Also holds the still-valid assertions of the
 * retired DatasetPlanActionsTest, DatasetSettingsTest and DatasetRowsTest.
 */
class DetailsSheetTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** A dataset with an approved plan and, optionally, a stored search state. */
    private function seed(?array $search = null): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1,
            ['queries' => ['dentists casablanca'], 'seeds' => ['https://dabadoc.com/dentistes']], PlanStatus::Draft, [],
            ['verdict' => 'caution', 'reason' => 'Looks like competitive/comparison research.', 'signals' => ['competitive_research']], ['perCycle' => 120], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        if ($search !== null) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        }
        return $ds->id;
    }

    /** @param bool $rev saved as a pass saves a row, with the next row rev (a look for duplicates sees the rows changed) */
    private function addRow(string $dsId, int $cycle, array $fields, string $host = 'clinic.example', bool $rev = false): string
    {
        $id = RunService::newRowId();
        $row = new DatasetRow($id, $dsId, $cycle, $fields, ['host' => $host, 'url' => 'https://' . $host . '/'], [], 80, 'pending', null, $id);
        $repo = new FileRowRepository($this->tmpDir . '/rows');
        $rev ? $repo->saveWithNextRev($row) : $repo->save($row);
        return $id;
    }

    private function addRun(string $dsId, int $cycle, ?string $searchId, RunStatus $status = RunStatus::Complete, array $summary = []): Run
    {
        if ($searchId !== null) { $summary['search_id'] = $searchId; }
        $live = in_array($status, [RunStatus::Running, RunStatus::Queued], true);
        $run = new Run(bin2hex(random_bytes(8)), $dsId, 'plan', $cycle, $status,
            $live ? gmdate('Y-m-d\TH:i:s\Z') : sprintf('2026-11-%02dT10:00:00Z', $cycle),
            $live ? null : sprintf('2026-11-%02dT10:04:00Z', $cycle), $summary, null);
        (new FileRunRepository($this->tmpDir . '/runs'))->save($run);
        return $run;
    }

    private function addEvent(string $runId, int $seq, string $message, string $type = 'progress', RunStage $stage = RunStage::Discover): void
    {
        (new FileRunEventRepository($this->tmpDir . '/events'))->append(new RunEvent(
            bin2hex(random_bytes(8)), $runId, $seq, gmdate('Y-m-d\TH:i:s\Z'), $stage, $type, $message, 1.5, ['rows' => 3],
        ));
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            return $method === 'GET' ? $this->get($path) : $this->post($path, $body);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    }

    private function tab(string $id, string $tab): \Taphra\Testing\TestResponse
    {
        return $this->htmx('GET', '/datasets/' . $id . '/details/' . $tab);
    }

    private function budget(string $id): array
    {
        return $this->svc->getDataset($id)->budget;
    }

    // ── the sheet ────────────────────────────────────────────────────────────

    public function test_workbook_has_the_views_sheet_with_its_tabs(): void
    {
        $id = $this->seed(['status' => 'done']);
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();

        // Spec 6.4: the views open over the table, closed at first; no Log among them (a run's Log opens in its block).
        $this->assertMatchesRegularExpression('#<aside class="sheet" id="details" aria-label="Search views" data-base="[^"]+" hidden>#', $body);
        $this->assertStringNotContainsString('class="scrim"', $body);
        $labels = [];
        preg_match_all('#<button role="tab"[^>]*data-tab="([a-z]+)"[^>]*>([^<]+)</button>#', $body, $m, PREG_SET_ORDER);
        foreach ($m as $t) { $labels[$t[1]] = $t[2]; }
        $this->assertSame(['plan' => 'Plan', 'sources' => 'Sources', 'columns' => 'Columns', 'runs' => 'Runs', 'setup' => 'Setup', 'activity' => 'Activity'], $labels);
        // Plan from the plan card's own address (spec 6.1); the others from their details address.
        $this->assertStringContainsString('hx-get="/datasets/' . $id . '/plan-card"', $body);
        foreach (['sources', 'columns', 'runs', 'setup', 'activity'] as $tab) {
            $this->assertStringContainsString('hx-get="/datasets/' . $id . '/details/' . $tab . '"', $body);
        }
    }

    public function test_activity_shows_engine_notices_in_plain_words(): void
    {
        $id = $this->seed(['status' => 'running']);
        $state = SearchState::fromArray($this->svc->getDataset($id)->search);
        $run = $this->addRun($id, 1, $state->id, RunStatus::Running);
        $this->addEvent($run->id, 0, 'Ujeebu rate limit: waiting 60s', 'notice', RunStage::Search);
        $this->addEvent($run->id, 1, 'Reading greenplate.example from the page HTML: its text view hides contact details.', 'notice', RunStage::Search);

        $body = $this->tab($id, 'activity')->assertOk()->getBody();
        $this->assertStringContainsString('Paused for 60s: Ujeebu is limiting requests', $body);
        $this->assertStringNotContainsString('rate limit: waiting', $body);
        $this->assertStringContainsString('greenplate.example: reading its full pages to find contact details', $body);
        $this->assertStringNotContainsString('page HTML', $body);
        $this->assertStringContainsString('class="note"', $body);
    }

    public function test_each_tab_renders(): void
    {
        $id = $this->seed(['status' => 'running']);
        $state = SearchState::fromArray($this->svc->getDataset($id)->search);
        $run = $this->addRun($id, 1, $state->id, RunStatus::Running);
        $this->addEvent($run->id, 0, 'Reading clinic websites');
        $this->addRow($id, 1, ['name' => 'Dr Amal', 'phone' => '+212'], 'dabadoc.com');

        $this->tab($id, 'activity')->assertOk()->assertSee('Worked on the search')->assertDontSee('Reading clinic websites')->assertSee('competitor research')->assertDontSee('<html');
        $this->tab($id, 'sources')->assertOk()->assertSee('dabadoc.com')->assertSee('filling in');
        $this->tab($id, 'runs')->assertOk()->assertSee('Run 1')->assertSee('?pass=' . $run->id);
        $this->tab($id, 'columns')->assertOk()->assertSee('id="setup-columns"')->assertSee('Save columns')->assertSee('Unique');
        $this->tab($id, 'setup')->assertOk()
            ->assertSee('What')->assertSee('Limits')->assertSee('Behaviour')->assertDontSee('id="setup-columns"')
            ->assertSee('dentists casablanca')->assertSee('https://dabadoc.com/dentistes')
            ->assertSee('name="budget[credits]"')->assertDontSee('Max runs')->assertDontSee('budget[ask_minutes]')->assertSee('Delete search');
        $this->tab($id, 'log')->assertOk()->assertSee('Reading clinic websites')->assertSee('discover');
    }

    public function test_unknown_tab_404(): void
    {
        $id = $this->seed();
        $this->tab($id, 'bogus')->assertNotFound();
        $this->tab('deadbeefdeadbeef', 'activity')->assertNotFound();
        $this->tab('bad.id', 'activity')->assertNotFound();
    }

    public function test_tab_without_htmx_redirects_to_the_open_sheet(): void
    {
        $id = $this->seed();
        $this->get('/datasets/' . $id . '/details/runs')->assertRedirect('/datasets/' . $id . '#details=runs');
    }

    public function test_activity_says_a_page_that_failed_in_plain_words_and_the_log_keeps_the_raw_line(): void
    {
        $id = $this->seed(['status' => 'running']);
        $state = SearchState::fromArray($this->svc->getDataset($id)->search);
        $run = $this->addRun($id, 1, $state->id, RunStatus::Running);
        $raw = 'discover failed for buyandsell.gc.ca: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched","success":false}';
        $this->addEvent($run->id, 0, $raw, 'error');
        $this->addEvent($run->id, 1, 'something broke', 'error');

        $body = $this->tab($id, 'activity')->assertOk()->getBody();
        $this->assertStringContainsString('Could not read buyandsell.gc.ca. The search went on without it.', $body);
        $this->assertStringContainsString('A page could not be read. The search went on without it.', $body);
        $this->assertStringNotContainsString('HTTP 400', $body);
        $this->assertStringNotContainsString('{&quot;error', $body);
        // Self-hosted keeps the raw line in the run's Log, opened from its block in the command center.
        $this->assertStringContainsString('HTTP 400', $this->htmx('GET', '/datasets/' . $id . '/details/log?run=' . $run->id)->assertOk()->getBody());
        $this->assertStringContainsString('data-cc-log="' . $run->id . '"', $this->get('/datasets/' . $id)->assertOk()->getBody());
    }

    public function test_what_happened_shows_the_latest_lines_and_folds_the_rest_under_show_all(): void
    {
        $id = $this->seed(['status' => 'running']);
        $state = SearchState::fromArray($this->svc->getDataset($id)->search);
        $run = $this->addRun($id, 1, $state->id, RunStatus::Running);
        for ($i = 0; $i < 30; $i++) { $this->addEvent($run->id, $i, 'discovering https://site' . $i . '.example/list?page=1, page 1 (0 found)'); }
        $body = $this->tab($id, 'activity')->assertOk()->getBody();
        $this->assertStringContainsString('<details class="morelines">', $body);
        $this->assertStringContainsString('<summary>Show all 30 lines</summary>', $body);
        $folded = substr($body, strpos($body, '<details class="morelines">'), strpos($body, '</details>') - strpos($body, '<details class="morelines">'));
        $this->assertSame(5, substr_count($folded, 'Read site'), 'the 5 oldest fold, the latest 25 show');
        $this->assertStringContainsString('Read site29.example: nothing new', $body);
        $this->assertStringNotContainsString('?page=1', $body);
    }

    public function test_the_log_loads_when_opened_hides_keys_and_folds_a_long_answer(): void
    {
        $id = $this->seed(['status' => 'running']);
        $state = SearchState::fromArray($this->svc->getDataset($id)->search);
        $run = $this->addRun($id, 1, $state->id, RunStatus::Running);
        $answer = 'discover failed for shop.example: Ujeebu /scrape returned HTTP 400: {"error":"The URL could not be fetched","url":"https://shop.example/catalogue/page-2","status":400,"success":false,"hint":"Try a higher proxy tier for this site"}';
        $this->addEvent($run->id, 0, 'search: logmarker-3c9 clinics');
        $this->addEvent($run->id, 1, $answer, 'error');
        $this->addEvent($run->id, 2, 'HTTP GET failed for https://api.scraperapi.com?api_key=9f8e7d6c5b4a3928&url=x: timed out writing /home/me/scourjet/storage/x for ops@clinic.example', 'error');

        // A run's Log loads when its block's "Show the log" opens it (spec 6.4): the page has the button, and of a running
        // run its newest lines, made safe as the Log makes them: no key.
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('data-cc-log="' . $run->id . '"', $page);
        $this->assertStringContainsString('api_key=[secret hidden]&amp;url=x', $page);
        $this->assertStringNotContainsString('9f8e7d6c5b4a3928', $page);
        $this->assertStringContainsString('search: logmarker-3c9 clinics', $this->htmx('GET', '/datasets/' . $id . '/details/log?run=' . $run->id)->assertOk()->getBody());

        $log = $this->tab($id, 'log')->assertOk()->getBody();
        $this->assertStringContainsString('search: logmarker-3c9 clinics', $log);
        $this->assertStringContainsString('3 lines, newest at the bottom', $log);
        // The long answer: its start, Show more, and the JSON formatted for when it opens; the whole line to copy.
        $this->assertMatchesRegularExpression('#<li class="err long" data-key="[^"]+" data-seq="1" data-copy="[^"]*' . preg_quote(htmlspecialchars('"hint":"Try a higher proxy tier for this site"} credits=+1.5', ENT_QUOTES), '#') . '">#', $log);
        $this->assertStringContainsString('aria-expanded="false" data-log-more>Show more</button>', $log);
        $this->assertStringContainsString('<pre class="ljson">{' . "\n" . '  &quot;error&quot;: &quot;The URL could not be fetched&quot;,', $log);
        $this->assertStringContainsString('aria-label="Copy this line"', $log);
        $this->assertStringContainsString('data-log-copy>Copy log</button>', $log);
        // Self-hosted: keys hidden; the person's own server details stay.
        $this->assertStringContainsString('api_key=[secret hidden]&amp;url=x', $log);
        $this->assertStringNotContainsString('9f8e7d6c5b4a3928', $log);
        $this->assertStringContainsString('/home/me/scourjet/storage/x for ops@clinic.example', $log);
        $this->assertStringContainsString('Keys and tokens are hidden.', $log);
    }

    public function test_activity_shows_the_reviewer_insights(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->addRun($id, 1, null, RunStatus::Complete, ['review' => ['insights' => ['Most rows came from one directory.'], 'notes' => '',
            'suggested_queries' => ['orthodontiste casablanca'], 'suggested_seeds' => ['https://annuaire.example/dentistes']]]);

        $this->tab($id, 'activity')->assertOk()->assertSee('Most rows came from one directory.')
             ->assertSee('orthodontiste casablanca')->assertSee('https://annuaire.example/dentistes');
    }

    // ── Runs ─────────────────────────────────────────────────────────────────

    public function test_runs_tab_groups_passes_under_search(): void
    {
        $id = $this->seed(['status' => 'done']);
        $legacy = $this->addRun($id, 1, null);
        $a1 = $this->addRun($id, 2, 'searchA', RunStatus::Complete, ['newRows' => 12, 'credits' => 40.0, 'stopReason' => 'complete']);
        $a2 = $this->addRun($id, 3, 'searchA', RunStatus::Complete, ['newRows' => 7, 'credits' => 30.0]);
        $b1 = $this->addRun($id, 4, 'searchB', RunStatus::Halted, ['newRows' => 3, 'credits' => 9.0, 'stopReason' => 'deadline']);
        // Each run's rows as the table has them: run 2 kept its 12, run 3 stored 7 and one more held past the row limit (a lead).
        for ($i = 0; $i < 12; $i++) { $this->addRow($id, 2, ['name' => "Clinic A$i"]); }
        for ($i = 0; $i < 7; $i++) { $this->addRow($id, 3, ['name' => "Clinic B$i"]); }
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow('held1', $id, 3, ['name' => 'Clinic held'], [], [], 50, 'cut',
            \App\Lib\Harvester\Service\RelevanceCuts::HELD, 'held1', notes: [\App\Lib\Harvester\Service\RelevanceCuts::HELD_NOTE => ['cut' => true]]));

        $body = $this->tab($id, 'runs')->assertOk()->getBody();

        // Newest start first, its runs beneath, each by its own number (its cycle) across the search.
        $posB = strpos($body, '?pass=' . $b1->id);
        $posA2 = strpos($body, '?pass=' . $a2->id);
        $posA1 = strpos($body, '?pass=' . $a1->id);
        $posL = strpos($body, '?pass=' . $legacy->id);
        $this->assertNotFalse($posB);
        $this->assertTrue($posB < $posA2 && $posA2 < $posA1 && $posA1 < $posL, 'newest first, grouped by search');
        $this->assertSame(3, substr_count($body, 'class="run-group"'));
        $this->assertMatchesRegularExpression('#Run 3.*\+7.*30 credits#s', substr($body, $posA2 - 400, 800));
        $this->assertStringContainsString('+12', $body);
        $this->assertStringContainsString('4 min', $body);
        $this->assertStringContainsString('Hit the time limit', $body);
    }

    public function test_pass_filter_shows_only_that_passes_rows(): void
    {
        $id = $this->seed(['status' => 'done']);
        $r1 = $this->addRun($id, 1, 's1');
        $r2 = $this->addRun($id, 2, 's1');
        $this->addRow($id, 1, ['name' => 'First pass clinic']);
        $this->addRow($id, 2, ['name' => 'Second pass clinic']);

        $this->get('/datasets/' . $id . '?pass=' . $r2->id)->assertOk()
            ->assertSee('Second pass clinic')->assertDontSee('First pass clinic')
            ->assertSee('data-pass="' . $r2->id . '"')
            ->assertSee('Show all rows');
        $this->get('/datasets/' . $id . '?pass=' . $r1->id)->assertOk()
            ->assertSee('First pass clinic')->assertDontSee('Second pass clinic');
        // An unknown or foreign pass id shows everything.
        $this->get('/datasets/' . $id . '?pass=deadbeefdeadbeef')->assertOk()
            ->assertSee('First pass clinic')->assertSee('Second pass clinic');
    }

    // ── Sources ──────────────────────────────────────────────────────────────

    public function test_sources_tab_tells_a_site_that_refused_us_from_one_that_gave_nothing(): void
    {
        $id = $this->seed(['status' => 'done']);
        // The operator's first live search: five "blocked/empty" hosts, a provider error for one only.
        $this->addRun($id, 1, null, RunStatus::Complete, ['retrospective' => ['source_diagnostics' => [
            'blocked' => ['www.capterra.com', 'www.reddit.com', 'quran.com', 'assemblies-tools.usg.com', 'www.zoom.com'], 'thin' => [],
            'last_errors' => ['www.capterra.com' => ['stage' => 'discover', 'error' => 'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}']],
        ]]]);
        $this->addRow($id, 1, ['name' => 'Dr Amal'], 'dabadoc.com');

        $body = $this->tab($id, 'sources')->assertOk()->getBody();

        $this->assertMatchesRegularExpression('#www\.capterra\.com</b>\s*<small dir="auto">Couldn&\#039;t read it\. Last error: the site answered 403</small>.*?>blocked<#s', $body);
        $this->assertMatchesRegularExpression('#quran\.com</b>\s*<small dir="auto">Read, but it gave nothing usable\.</small>.*?>empty<#s', $body);
        $this->assertStringNotContainsString('&quot;error&quot;', $body, 'no provider JSON');
        $this->assertSame(4, substr_count($body, 'Read, but it gave nothing usable.'), 'reddit, quran, the assemblies tool and zoom');
        $this->assertStringNotContainsString('likely blocks automated visits', $body);
        $this->assertStringContainsString('Dropped from the next run', $body);
        $this->assertMatchesRegularExpression('#dabadoc\.com.*1 row.*working#s', $body);
    }

    public function test_sources_tab_uses_frontier_cursors(): void
    {
        $id = $this->seed(['status' => 'done']);
        $searchId = (string) $this->svc->getDataset($id)->search['id'];
        // The latest pass's diagnostics call dabadoc thin; the frontier knows better.
        $this->addRun($id, 1, $searchId, RunStatus::Complete, ['retrospective' => ['source_diagnostics' => ['blocked' => [], 'thin' => ['dabadoc.com']]]]);
        $this->addRow($id, 1, ['name' => 'Dr Amal'], 'dabadoc.com');
        $store = $this->svc->frontierStore($id, $searchId);
        $f = $store->load();
        $a = new Cursor(Cursor::SEED_URL, 'https://dabadoc.com/dentistes', 'dabadoc.com');
        $a->pagesRead = 4; $a->newEntities = 9; $a->merged = 2; $a->credits = 21.0; $a->lastYield = 1.0;
        $b = new Cursor(Cursor::LISTING, 'https://dabadoc.com/dentistes?city=rabat', 'dabadoc.com');
        $b->pagesRead = 1; $b->newEntities = 1; $b->credits = 5.0; $b->close(Cursor::EXHAUSTED);
        $c = new Cursor(Cursor::SEED_URL, 'https://annuaire.example/', 'annuaire.example');
        $c->pagesRead = 2; $c->credits = 8.0; $c->close(Cursor::EXHAUSTED);
        $d = new Cursor(Cursor::SEED_URL, 'https://walled.example/', 'walled.example');
        foreach ([1, 2, 3] as $_) { $d->failed('HTTP 403 Forbidden'); }
        $q = new Cursor(Cursor::SERP_QUERY, 'dentists casablanca');
        $q->pagesRead = 1; $q->credits = 1.0;
        foreach ([$a, $b, $c, $d, $q] as $cur) { $f->add($cur); }
        $store->save($f);

        $sources = $this->svc->sourcesFor($id);
        $byHost = array_column($sources, null, 'host');
        $this->assertSame(['dabadoc.com', 'annuaire.example', 'walled.example'], array_column($sources, 'host'), 'hosts only, most rows first');
        $this->assertSame(['open', 1, 5, 10, 2, 26.0], [$byHost['dabadoc.com']['state'], $byHost['dabadoc.com']['rows'],
            $byHost['dabadoc.com']['pages'], $byHost['dabadoc.com']['new'], $byHost['dabadoc.com']['merged'], $byHost['dabadoc.com']['credits']]);
        $this->assertSame('used up', $byHost['annuaire.example']['state']);
        $this->assertSame('blocked', $byHost['walled.example']['state']);
        $this->assertSame("Couldn't read it. Last error: HTTP 403 Forbidden", $byHost['walled.example']['reason']);

        $body = $this->tab($id, 'sources')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#dabadoc\.com</b>\s*<small>5 pages · 10 new · 2 merged · 26 credits</small>.*1 row.*>open<#s', $body);
        $this->assertMatchesRegularExpression('#annuaire\.example</b>\s*<small>2 pages · 0 new · 0 merged · 8 credits</small>.*>used up<#s', $body);
        $this->assertMatchesRegularExpression('#walled\.example.*Last error: HTTP 403 Forbidden.*>blocked<#s', $body);
        $this->assertStringNotContainsString('Pages were found but no rows came through', $body);
    }

    public function test_activity_opens_with_the_summary_of_a_finished_search(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_time', 'summary' => [
            'entities' => 40, 'fields' => ['name' => ['filled' => 40, 'total' => 40], 'phone' => ['filled' => 25, 'total' => 40]],
            'sources' => [['host' => 'a.example', 'state' => 'open', 'pages' => 3, 'new' => 30, 'merged' => 1, 'credits' => 9.0],
                ['host' => 'b.example', 'state' => 'exhausted', 'pages' => 2, 'new' => 10, 'merged' => 0, 'credits' => 4.0]],
            'open_sources' => 1,
            'next' => ['1 source was still adding entities when the time limit hit', '38% of rows have no Phone', 'Find more continues from where this search stopped'],
        ]]);

        $body = $this->tab($id, 'activity')->assertOk()->getBody();

        $this->assertStringContainsString('<h3 id="act-summary">Summary</h3>', $body);
        $this->assertStringContainsString('<b>40</b> entities found from 2 sources, 1 still open.', $body);
        $this->assertMatchesRegularExpression('#<dt>Phone</dt>\s*<dd>25 of 40 \(62%\)</dd>#', $body);
        $this->assertStringContainsString('<li>1 source was still adding entities when the time limit hit.</li>', $body);
        $this->assertStringContainsString('<li>38% of rows have no Phone.</li>', $body);
        $this->assertLessThan(strpos($body, 'act-review'), strpos($body, 'act-summary'), 'the summary comes first');

        // A running search shows no summary.
        $running = $this->seed(['status' => 'running', 'summary' => ['entities' => 1]]);
        $this->tab($running, 'activity')->assertOk()->assertDontSee('act-summary');
    }

    // ── Setup: limits and settings ───────────────────────────────────────────

    public function test_setup_saves_limits_including_ask_threshold(): void
    {
        $id = $this->seed(['status' => 'running']);
        $this->addRun($id, 1, 'x', RunStatus::Running);   // saving is allowed while a pass runs

        // A limit saved while a pass runs never asks how to apply it (ApplyChangeTest): it saves as From the next pass does.
        $this->htmx('POST', '/datasets/' . $id . '/settings', ['budget' => ['max_rows' => '250']])->assertOk()->assertDontSee('Apply this change');
        $this->assertSame(250, $this->budget($id)['max_rows'] ?? null, 'saved with no question');
        $this->htmx('POST', '/datasets/' . $id . '/settings', ['apply' => 'next', 'budget' => [
            'max_rows' => '250', 'credits' => '2000', 'max_credits_monthly' => '5000', 'max_cycles' => '6',
            'llm_budget_monthly_usd' => '12.5', 'ask_minutes' => '10',
            'time_limit' => '45', 'time_unit' => 'min', 'plateau_tolerance_pct' => '40', 'cache_ttl_days' => '3',
        ]])->assertOk()->assertSee('Limits')->assertSee('value="250"')->assertSee('Limits each time it starts')
            ->assertSee('Reuse saved pages for')->assertSee('type="text" name="budget[cache_ttl_days]" value="3" inputmode="numeric"');

        $b = $this->budget($id);
        $this->assertSame(250, $b['max_rows']);
        $this->assertSame(2000, $b['max_credits']);
        $this->assertSame(5000, $b['max_credits_monthly']);
        // No count of runs and no time checkpoint: an old form's fields are ignored. The Credits field is the budget it asks at.
        $this->assertNotSame(6, $b['max_cycles'] ?? null);
        $this->assertNotSame(600, $b['ask_seconds'] ?? null);
        $this->assertSame(12.5, (float) $b['llm_budget_monthly_usd']);
        $this->assertSame(2000, $b['ask_credits']);
        $this->assertSame(2700, $b['max_seconds']);
        $this->assertSame(40, $b['plateau_tolerance_pct']);
        $this->assertSame(3, $b['cache_ttl_days']);

        // From the next pass: the search running now takes them for its next decision.
        $this->assertSame(250, SearchState::fromArray($this->svc->getDataset($id)->search)->limits['max_rows']);
    }

    public function test_setup_time_limit_is_the_runs_in_minutes_or_hours_at_most_72_hours_and_untouched_sets_nothing(): void
    {
        $id = $this->seed();
        // A search that set none: the default, 20 minutes, one field (the old Max time is gone).
        $pane = $this->tab($id, 'setup')->assertOk()->getBody();
        $this->assertStringContainsString('<label class="lrow-l" for="lim-time">Time</label>', $pane);
        $this->assertStringContainsString('name="budget[time_limit]" min="1" max="4320" step="1" value="20"', $pane);
        $this->assertStringContainsString('<option value="min" selected>min</option><option value="h">h</option>', $pane);
        $this->assertStringNotContainsString('Max time', $pane);
        $this->assertStringNotContainsString('budget[max_minutes]', $pane);
        $this->assertStringContainsString('<dt>Time</dt><dd>stops after <span class="n">20 min</span></dd>', $pane);

        // Saved untouched: still nothing set (it keeps following the default).
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['max_rows' => '300', 'time_limit' => '20', 'time_unit' => 'min']])->assertRedirect();
        $this->assertFalse(TimeLimit::isSet($this->budget($id)));
        $this->assertSame(300, $this->budget($id)['max_rows']);

        // In hours, shown in hours; past 72 hours, 72 hours.
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['time_limit' => '4', 'time_unit' => 'h']])->assertRedirect();
        $this->assertSame([14400, true], [$this->budget($id)['max_seconds'], $this->budget($id)[TimeLimit::SET_KEY]]);
        $pane = $this->tab($id, 'setup')->getBody();
        $this->assertStringContainsString('name="budget[time_limit]" min="1" max="4320" step="1" value="4"', $pane);
        $this->assertStringContainsString('<option value="min">min</option><option value="h" selected>h</option>', $pane);
        $this->assertStringContainsString('stops after <span class="n">4 h</span>', $pane);
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['time_limit' => '30', 'time_unit' => 'h']])->assertRedirect();
        $this->assertSame(108000, $this->budget($id)['max_seconds']);
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['time_limit' => '80', 'time_unit' => 'h']])->assertRedirect();
        $this->assertSame(259200, $this->budget($id)['max_seconds']);
        // Thirty minutes chosen stays thirty minutes (the old default, marked set).
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['time_limit' => '30', 'time_unit' => 'min']])->assertRedirect();
        $this->assertSame(1800, TimeLimit::ofBudget($this->budget($id)));
        // Not a whole number: nothing changes.
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['time_limit' => '0', 'time_unit' => 'min']])->assertRedirect();
        $this->assertSame(1800, TimeLimit::ofBudget($this->budget($id)));
        // The plan card says the same.
        $this->assertStringContainsString('Stops after 30 min', $this->htmx('GET', '/datasets/' . $id . '/plan-card')->getBody());
    }

    public function test_setup_keeps_the_credit_cap_at_least_ask_me_past_the_field_changed_winning(): void
    {
        $id = $this->seed();
        // Setup's one Credits field: the budget, where the search asks, and its cap with it.
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['credits' => '20000']])->assertRedirect();
        $this->assertSame([20000, 20000], [$this->budget($id)['max_credits'], $this->budget($id)['ask_credits']]);
        $this->assertStringContainsString('<dt>Credits</dt><dd>up to <span class="n">20,000</span>, then asks you</dd>', $this->tab($id, 'setup')->getBody());
        // "Ask me past" raised over the cap (as the home form and the API set it): the cap rises with it.
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['max_credits' => '3000', 'ask_credits' => '25000']])->assertRedirect();
        $this->assertSame([25000, 25000], [$this->budget($id)['max_credits'], $this->budget($id)['ask_credits']]);
        // The cap lowered under it: "Ask me past" comes down with it.
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['max_credits' => '500', 'ask_credits' => '25000']])->assertRedirect();
        $this->assertSame([500, 500], [$this->budget($id)['max_credits'], $this->budget($id)['ask_credits']]);
        // A budget saved before (cap 3,000 under 20,000) shows the cap the search keeps.
        $this->svc->patchDataset($id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['budget' => array_replace($d->budget, ['max_credits' => 3000, 'ask_credits' => 20000])]);
        $this->assertStringContainsString('<dt>Credits</dt><dd>up to <span class="n">20,000</span>, then asks you</dd>', $this->tab($id, 'setup')->getBody());
    }

    public function test_budget_patch_preserves_unknown_keys(): void
    {
        $id = $this->seed();
        $this->svc->updateDataset($id, ['budget' => array_replace($this->budget($id), ['future_key' => 'keep me', 'max_cycles' => 3])]);

        $this->post('/datasets/' . $id . '/settings', ['budget' => ['max_credits' => '500']])->assertRedirect();

        $b = $this->budget($id);
        $this->assertSame(500, $b['max_credits']);
        $this->assertSame('keep me', $b['future_key']);
        $this->assertSame(3, $b['max_cycles']);
    }

    public function test_settings_save_without_htmx_redirects_to_the_setup_tab(): void
    {
        $id = $this->seed();
        $this->post('/datasets/' . $id . '/settings', ['name' => 'Renamed'])
             ->assertRedirect('/datasets/' . $id . '#details=setup');
        $this->assertSame('Renamed', $this->svc->getDataset($id)->name);
    }

    /** Three rows, two of them one entity whose shared phone came after both were saved: [the dataset, its first, its second]. */
    private function duplicatesSeed(): array
    {
        $id = $this->seed(['status' => 'done']);
        $a = $this->addRow($id, 1, ['name' => 'Atelier Karim Benali', 'phone' => '+212 522 12 34 56'], 'dir-a.example', true);
        $b = $this->addRow($id, 1, ['name' => 'Karim Benali', 'phone' => '+212522123456'], 'dir-b.example', true);
        $this->addRow($id, 1, ['name' => 'Sara Haddad', 'phone' => '0522 99 99 99'], 'dir-b.example', true);
        return [$id, $a, $b];
    }

    /** The workbook's duplicates line as the page has it: [its opening tag, its text]. */
    private function dupesLine(string $body): array
    {
        $this->assertSame(1, preg_match('#(<p id="wb-dupes"[^>]*>)(.*?)</p>#s', $body, $m), 'the line is on the page');
        return [$m[1], trim(preg_replace('/\s+/', ' ', strip_tags($m[2])))];
    }

    public function test_setup_keeps_the_rule_and_no_find_duplicates_button(): void
    {
        [$id] = $this->duplicatesSeed();
        $this->tab($id, 'setup')->assertOk()->assertSee('id="ss-duplicates"')->assertSee('Treat the same name as one row')
            ->assertDontSee('Find duplicates')->assertDontSee('/duplicates"')->assertDontSee('id="dup-review"');
        // No review page: the address takes the merge's POST only (Taphra 1.0 answers another method 405, with Allow).
        $this->get('/datasets/' . $id . '/duplicates')->assertStatus(405)->assertHeader('Allow', 'POST');
    }

    public function test_the_duplicates_line_shows_what_the_look_after_a_pass_found_and_hides_with_none(): void
    {
        [$id] = $this->duplicatesSeed();
        // No look yet: no line.
        [$tag, $text] = $this->dupesLine($this->get('/datasets/' . $id)->assertOk()->getBody());
        $this->assertStringContainsString(' hidden', $tag);
        $this->assertSame('', $text);

        $this->svc->duplicateCheck()->afterPass($id);
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        [$tag, $text] = $this->dupesLine($body);
        $this->assertStringNotContainsString(' hidden', $tag);
        $this->assertStringContainsString('class="wb-marks wb-marks--undo wb-dupes"', $tag, 'drawn as the marks line is');
        $this->assertSame('1 row may be a duplicate · Review', $text);
        $this->assertMatchesRegularExpression('#<a class="textbtn wb-marks__undo" href="\#details=duplicates" data-details="duplicates">Review</a>#', $body);
        $this->assertLessThan(strpos($body, 'id="wb-dupes"'), strpos($body, 'id="wb-marks"'), 'under the marks line');
        $this->assertLessThan(strpos($body, 'id="wb-gridbox"'), strpos($body, 'id="wb-dupes"'), 'above the table');

        // Two pairs: the words count rows.
        $this->addRow($id, 1, ['name' => 'Sara Haddad', 'phone' => '0522 99 99 99'], 'dir-c.example', true);
        $this->svc->duplicateCheck()->afterPass($id);
        $this->assertSame('2 rows may be duplicates · Review', $this->dupesLine($this->get('/datasets/' . $id)->getBody())[1]);

        // A search with no duplicates at all: the line stays hidden after its look.
        $clean = $this->seed(['status' => 'done']);
        $this->addRow($clean, 1, ['name' => 'Clinique Atlas', 'phone' => '0522 10 10 10'], 'clinic.example', true);
        $this->addRow($clean, 1, ['name' => 'Cabinet Nour', 'phone' => '0522 20 20 20'], 'clinic.example', true);
        $this->svc->duplicateCheck()->afterPass($clean);
        [$tag, $text] = $this->dupesLine($this->get('/datasets/' . $clean)->getBody());
        $this->assertStringContainsString(' hidden', $tag);
        $this->assertSame('', $text);
    }

    public function test_review_opens_the_pairs_at_duplicates_then_merges_them(): void
    {
        [$id, $a, $b] = $this->duplicatesSeed();
        $this->svc->duplicateCheck()->afterPass($id);

        // Review: Setup with the pairs at Duplicates, a dry run (nothing changes), and the line again out of band.
        $r = $this->htmx('GET', '/datasets/' . $id . '/details/setup?review=duplicates')->assertOk()
            ->assertSee('id="ss-duplicates"')->assertSee('id="dup-review"')
            ->assertSee('1 pair of rows is one entity: 3 rows would become 2')
            ->assertSee('Atelier Karim Benali')->assertSee('dir-b.example')->assertSee('Matched on phone +212522123456')
            ->assertSee('Merge this pair')->assertSee('name="answer" value="dismiss"')
            ->assertSee('name="pairs[]" value="' . $a . ':' . $b . '"');
        $this->assertSame('1 row may be a duplicate · Review', $this->dupesLine($r->getBody())[1]);
        $this->assertStringContainsString('hx-swap-oob="true"', $this->dupesLine($r->getBody())[0]);
        $this->assertCount(3, $this->svc->rows($id));

        // The merge posts exactly its pairs; a stale pair is skipped; the line goes, and the grid is told to catch up.
        $this->htmx('POST', '/datasets/' . $id . '/duplicates', [])->assertOk()->assertSee('Merged 0 pairs of rows.')->assertHeaderMissing('HX-Trigger');
        $this->assertCount(3, $this->svc->rows($id), 'no pair posted, nothing merged');
        $r = $this->htmx('POST', '/datasets/' . $id . '/duplicates', ['pairs' => [$a . ':' . $b, $b . ':' . $a], 'answer' => 'merge'])->assertOk()
            ->assertSee('Merged 1 pair of rows.')->assertSee('1 pair changed since the preview and was left as it is.')
            ->assertHeader('HX-Trigger', 'sj:rows-changed');
        [$tag, $text] = $this->dupesLine($r->getBody());
        $this->assertStringContainsString(' hidden', $tag);
        $this->assertSame('', $text);
        $this->assertCount(2, $this->svc->rows($id));
        $this->assertSame($a, $this->svc->resolveRowId($id, $b));
        $this->assertSame([], \App\Lib\Harvester\Service\DuplicateCheck::of($this->svc->getDataset($id))['pairs']);
        $this->htmx('GET', '/datasets/' . $id . '/details/setup?review=duplicates')->assertOk()->assertSee('No duplicates found among the stored rows.');

        // Without JS, the merge answers with the open sheet.
        $this->post('/datasets/' . $id . '/duplicates')->assertRedirect('/datasets/' . $id . '#details=setup');
    }

    public function test_dismiss_keeps_the_pairs_apart_and_the_line_away(): void
    {
        [$id, $a, $b] = $this->duplicatesSeed();
        $this->svc->duplicateCheck()->afterPass($id);

        $r = $this->htmx('POST', '/datasets/' . $id . '/duplicates', ['pairs' => [$a . ':' . $b], 'answer' => 'dismiss'])->assertOk()
            ->assertSee('Dismissed 1 pair. Its rows stay apart and are not offered again.')->assertHeaderMissing('HX-Trigger');
        $this->assertStringContainsString(' hidden', $this->dupesLine($r->getBody())[0]);
        $this->assertCount(3, $this->svc->rows($id), 'nothing merged');

        // Not offered again: Review lists nothing, a later look finds nothing, the line stays away.
        $this->htmx('GET', '/datasets/' . $id . '/details/setup?review=duplicates')->assertOk()->assertSee('No duplicates found among the stored rows.');
        $this->addRow($id, 1, ['name' => 'Cabinet Nour', 'phone' => '0522 20 20 20'], 'clinic.example', true);
        $this->svc->duplicateCheck()->afterPass($id);
        $this->assertStringContainsString(' hidden', $this->dupesLine($this->get('/datasets/' . $id)->getBody())[0]);
    }

    public function test_review_offers_rows_at_one_street_address_one_pair_at_a_time(): void
    {
        // Two libraries at one full address (QA A-3): the rules keep two names apart; Review offers them, merged or kept apart.
        $id = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Public libraries in Delft', [
            ['name' => 'Library name', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'Street address', 'type' => 'string'],
        ], ['mode' => 'search', 'serp_location' => 'Delft, Netherlands'])->id;
        $this->svc->updateDataset($id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);
        $a = $this->addRow($id, 1, ['Library name' => 'Leeszaal Plein', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland'], 'maps.google.com', true);
        $b = $this->addRow($id, 1, ['Library name' => 'Plein Bibliotheek', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland'], 'maps.google.com', true);
        $this->addRow($id, 1, ['Library name' => 'Leeszaal Noord', 'Street address' => 'Noordweg 20, 2625 XA Delft, Nederland'], 'maps.google.com', true);
        $this->svc->duplicateCheck()->afterPass($id);
        $this->assertSame('1 row may be a duplicate · Review', $this->dupesLine($this->get('/datasets/' . $id)->getBody())[1]);

        $r = $this->htmx('GET', '/datasets/' . $id . '/details/setup?review=duplicates')->assertOk()
            ->assertSee('1 pair of rows may be one entity. Each stays two rows unless you merge it.')
            ->assertSee('Leeszaal Plein')->assertSee('Plein Bibliotheek')->assertSee('The same street address: ')
            ->assertSee('name="kind" value="likely"')->assertSee('name="pairs[]" value="' . $a . ':' . $b . '"')
            ->assertSee('>Keep apart</button>')->assertDontSee('No duplicates found among the stored rows.');
        $this->assertCount(3, $this->svc->rows($id), 'nothing merged by looking');

        $r = $this->htmx('POST', '/datasets/' . $id . '/duplicates', ['kind' => 'likely', 'pairs' => [$a . ':' . $b], 'answer' => 'merge'])->assertOk()
            ->assertSee('Merged 1 pair of rows.')->assertHeader('HX-Trigger', 'sj:rows-changed');
        $this->assertStringContainsString(' hidden', $this->dupesLine($r->getBody())[0]);
        $this->assertCount(2, $this->svc->rows($id));
    }

    public function test_settings_tab_redirects_to_details_setup(): void
    {
        $id = $this->seed();
        $this->get('/datasets/' . $id . '/settings')->assertRedirect('/datasets/' . $id . '#details=setup');
    }

    public function test_update_objective_persists_before_the_first_run(): void
    {
        $id = $this->seed();
        $this->post('/datasets/' . $id . '/settings', ['objective' => 'Find orthodontists only'])->assertRedirect();
        $this->assertSame('Find orthodontists only', $this->svc->getDataset($id)->objective);

        // Once the search has run, the objective is fixed.
        $this->addRun($id, 1, null);
        $this->post('/datasets/' . $id . '/settings', ['objective' => 'Something else'])->assertRedirect();
        $this->assertSame('Find orthodontists only', $this->svc->getDataset($id)->objective);
    }

    public function test_the_searchs_ai_cap_takes_dollars_and_cents(): void
    {
        // A self-hosted install's search cap stepped by $0.50: $0.35 could not be set.
        $id = $this->seed();
        $this->tab($id, 'setup')->assertOk()->assertSee('name="budget[llm_budget_monthly_usd]" min="0" step="0.01"');
        $this->post('/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['llm_budget_monthly_usd' => '0.35']])->assertRedirect();
        $this->assertSame(0.35, (float) $this->budget($id)['llm_budget_monthly_usd']);
        $this->tab($id, 'setup')->assertSee('AI up to $0.35')->assertSee('name="budget[llm_budget_monthly_usd]" min="0" step="0.01" value="0.35"');
        $r = $this->htmx('POST', '/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['llm_budget_monthly_usd' => '0.355']])->assertOk()
            ->assertSee('Give an amount in dollars, like 2 or 0.35. 0 means no cap.');
        $this->assertSame(0.35, (float) $this->budget($id)['llm_budget_monthly_usd'], 'refused: the cap kept');
    }

    public function test_limits_ask_past_and_cap_credits_only_where_credits_are_metered(): void
    {
        $id = $this->seed();
        // A self-hosted install on Serper and ScrapingBee, no Ujeebu (QA A-2): no credit is metered, so none is capped or asked past.
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['connections' => [
            'serper' => ['adapter' => 'serper', 'key' => 'serper-key-1234567'], 'scrapingbee' => ['adapter' => 'scrapingbee', 'key' => 'bee-key-1234567'],
        ]]);
        $body = $this->tab($id, 'setup')->assertOk()->getBody();
        $limits = substr($body, (int) strpos($body, 'id="ss-limits"'));
        $limits = substr($limits, 0, (int) strpos($limits, 'class="ssec"', 20) ?: strlen($limits));
        foreach (['budget[credits]', 'budget[max_credits]', 'budget[ask_credits]', 'budget[max_credits_monthly]', '<dt>Credits</dt>', 'credit cap', 'going past its credits'] as $none) {
            $this->assertStringNotContainsString($none, $limits, $none);
        }
        $this->assertStringContainsString('budget[max_rows]', $limits);
        $this->assertStringContainsString('budget[time_limit]', $limits);
        $this->assertStringContainsString('budget[llm_budget_monthly_usd]', $limits);
        // With a Ujeebu key: its credits are capped and asked past.
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->tab($id, 'setup')->assertOk()->assertSee('budget[credits]')->assertSee('<dt>Credits</dt>')->assertSee('asks you before going past its credits');
    }

    public function test_per_project_llm_cap_and_plateau_and_run_time_persist(): void
    {
        $id = $this->seed();
        $this->post('/datasets/' . $id . '/settings', ['budget' => [
            'llm_budget_monthly_usd' => '7.50', 'plateau_tolerance_pct' => '45', 'time_limit' => '2', 'time_unit' => 'h',
        ]])->assertRedirect();

        $b = $this->budget($id);
        $this->assertSame(7.5, (float) $b['llm_budget_monthly_usd']);
        $this->assertSame(45, (int) $b['plateau_tolerance_pct']);
        $this->assertSame(7200, (int) $b['max_seconds']);   // minutes or hours in the UI, seconds on the budget
        $this->assertArrayHasKey('max_credits', $b);
    }

    public function test_schedule_and_enrichment_persist_and_a_posted_delivery_changes_nothing(): void
    {
        // Delivery is not offered (nothing sends a run's rows yet): a post that carries it leaves the stored one as it was.
        $id = $this->seed();
        $stored = ['mode' => 'webhook', 'webhook_url' => 'https://api.acme.dev/old', 'format' => 'csv'];
        $this->svc->updateDataset($id, ['delivery' => $stored]);
        $before = $this->svc->getDataset($id)->sources;

        $this->post('/datasets/' . $id . '/settings', [
            'schedule' => ['enabled' => '1', 'frequency' => 'daily', 'time' => '06:00', 'skip_no_drift' => '1'],
            'delivery' => ['mode' => 'webhook', 'webhook_url' => 'https://api.acme.dev/hook', 'format' => 'jsonl'],
            'enrich'   => 'off',
        ])->assertRedirect();

        $ds = $this->svc->getDataset($id)->toArray();
        $this->assertTrue($ds['schedule']['enabled']);
        $this->assertSame('daily', $ds['schedule']['frequency']);
        $this->assertSame('06:00', $ds['schedule']['time']);
        $this->assertFalse($ds['schedule']['skip_no_drift'], 'not offered, no repeat reads it: a posted one is not kept');
        $this->assertSame($stored, $ds['delivery'], 'the stored delivery is untouched');
        $this->post('/datasets/' . $id . '/settings', ['delivery' => ['mode' => 'none']])->assertRedirect();
        $this->assertSame($stored, $this->svc->getDataset($id)->delivery, 'turning it off is not possible either: nothing is written');
        $this->assertSame('off', $ds['sources']['enrich']);
        foreach ($before as $k => $v) {
            if ($k !== 'enrich') { $this->assertSame($v, $ds['sources'][$k], "source key $k should be preserved"); }
        }
    }

    public function test_settings_validation_errors_render_inline_and_save_nothing(): void
    {
        $id = $this->seed();
        $this->htmx('POST', '/datasets/' . $id . '/settings', ['name' => '   '])
             ->assertOk()->assertSee('Name cannot be empty.')->assertSee('class="msg err field" role="alert"');
        $this->htmx('POST', '/datasets/' . $id . '/settings', ['delivery' => ['mode' => 'webhook', 'webhook_url' => 'not a url']])
             ->assertOk()->assertDontSee('Enter a valid URL');
        $this->assertSame('none', $this->svc->getDataset($id)->delivery['mode'] ?? 'none');
        // Without HTMX an invalid save goes back with a notice.
        $this->post('/datasets/' . $id . '/settings', ['name' => ''])->assertRedirect('/datasets/' . $id . '?err=settings#details=setup');
    }

    public function test_delete_removes_dataset(): void
    {
        $id = $this->seed();
        $this->post('/datasets/' . $id . '/delete', [])->assertRedirect('/searches');
        $this->expectException(\RuntimeException::class);
        $this->svc->getDataset($id);
    }

    public function test_setup_posts_404_on_unknown_dataset(): void
    {
        $this->post('/datasets/deadbeefdeadbeef/settings', ['objective' => 'x'])->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/schema', ['schema' => [['name' => 'x']]])->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/delete', [])->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/plan/draft', [])->assertNotFound();
        $this->get('/datasets/deadbeefdeadbeef/dedup-preview?unique[]=name')->assertNotFound();
    }

    // ── Setup: columns ───────────────────────────────────────────────────────

    public function test_dedup_preview_counts_collisions(): void
    {
        $id = $this->seed();
        $this->addRow($id, 1, ['name' => 'Dr Amal', 'phone' => '+212 1']);
        $this->addRow($id, 1, ['name' => 'Dr Amal', 'phone' => '+212 2']);
        $this->addRow($id, 1, ['name' => 'Dr Nour', 'phone' => '+212 1']);

        $this->get('/datasets/' . $id . '/dedup-preview?unique[]=name')->assertOk()->assertSee('1 row would count as a duplicate');
        $this->get('/datasets/' . $id . '/dedup-preview?unique[]=name&unique[]=phone')->assertOk()->assertSee('No rows would count as duplicates');
        $this->get('/datasets/' . $id . '/dedup-preview')->assertOk()->assertSee('Tick Unique');

        // The Columns group shows the preview for the saved key.
        $this->svc->updateDataset($id, ['dedupKey' => ['phone']]);
        $this->tab($id, 'columns')->assertOk()->assertSee('1 row would count as a duplicate');
    }

    public function test_schema_save_sets_the_unique_key_and_applies_from_next_pass(): void
    {
        $id = $this->seed(['status' => 'running']);
        $schema = [
            ['name' => 'name',  'type' => 'string', 'role' => 'identity', 'unique' => '1'],
            ['name' => 'phone', 'type' => 'phone',  'role' => 'contact', 'unique' => '1', 'required' => '1'],
        ];
        $this->htmx('POST', '/datasets/' . $id . '/schema', ['schema' => $schema])
             ->assertOk()->assertSee('Applies from the next run')->assertSee('id="setup-columns"');
        $this->assertSame(['name+phone'], $this->svc->getDataset($id)->dedupKey);
        $this->assertTrue($this->svc->getDataset($id)->dedupKeyUserSet, 'a key the user ticks is their rule');
        $this->assertTrue($this->svc->getDataset($id)->schema[1]['required']);

        $schema[0]['unique'] = '';
        $this->post('/datasets/' . $id . '/schema', ['schema' => $schema])->assertRedirect('/datasets/' . $id . '#details=columns');
        $this->assertSame(['phone'], $this->svc->getDataset($id)->dedupKey);
        $this->assertTrue($this->svc->getDataset($id)->dedupKeyUserSet);
    }

    public function test_saving_columns_with_the_default_key_unchanged_keeps_it_a_default(): void
    {
        $id = $this->seed();
        $this->svc->updateDataset($id, ['dedupKey' => ['name'], 'dedupKeyUserSet' => false]);   // synthesized default
        $schema = [
            ['name' => 'name',  'type' => 'string', 'role' => 'identity', 'unique' => '1'],
            ['name' => 'phone', 'type' => 'phone',  'role' => 'contact'],
        ];
        $this->post('/datasets/' . $id . '/schema', ['schema' => $schema])->assertRedirect();
        $this->assertSame(['name'], $this->svc->getDataset($id)->dedupKey);
        $this->assertFalse($this->svc->getDataset($id)->dedupKeyUserSet, 'posting the default back unchanged is not a user rule');

        $schema[0]['unique'] = '';
        $this->post('/datasets/' . $id . '/schema', ['schema' => $schema])->assertRedirect();
        $this->assertFalse($this->svc->getDataset($id)->dedupKeyUserSet, 'no key, no user rule');
    }

    public function test_columns_after_first_pass_resolve_unique_by_index(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->addRun($id, 1, null);
        $this->svc->updateDataset($id, ['dedupKey' => ['phone']]);

        // After the first pass the name inputs are disabled, so no names are posted.
        $this->post('/datasets/' . $id . '/schema', ['schema' => [
            ['validation' => '', 'unique' => '1'],
            ['validation' => 'phone', 'validation_arg' => 'MA', 'unique' => '1'],
        ]])->assertRedirect();
        $this->assertSame(['name+phone'], $this->svc->getDataset($id)->dedupKey);
        $this->assertSame('phone:MA', $this->svc->getDataset($id)->schema[1]['validator']);

        // No boxes ticked clears the key (the engine then dedups on all fields).
        $this->post('/datasets/' . $id . '/schema', ['schema' => [['validation' => ''], ['validation' => '']]])->assertRedirect();
        $this->assertSame([], $this->svc->getDataset($id)->dedupKey);
    }

    // ── Setup: what (plan) ───────────────────────────────────────────────────

    public function test_editing_keywords_during_run_creates_next_plan_version(): void
    {
        $id = $this->seed(['status' => 'running']);
        $plan = $this->svc->approvedPlan($id);
        $this->addRun($id, 1, 'x', RunStatus::Running);

        $this->htmx('POST', '/plans/' . $plan->id . '/edit', ['queries' => "dentists casablanca\northodontists casablanca\n", 'seeds' => '', 'apply' => 'next'])
             ->assertOk()->assertSee('orthodontists casablanca')->assertSee('Applies from the next run');

        $next = $this->svc->approvedPlan($id);
        $this->assertNotSame($plan->id, $next->id);
        $this->assertSame(['dentists casablanca', 'orthodontists casablanca'], $next->body['queries']);
        $this->assertSame(['dentists casablanca'], (new FilePlanVersionRepository($this->tmpDir . '/plans'))->find($plan->id)->body['queries']);
    }

    /** An approved plan with drafted engine steps, as PlannerPlanDrafter builds it. */
    private function seedDraftedPlan(): array
    {
        $id = $this->seed();
        $body = [
            'queries' => ['dentists casablanca'],
            'seeds'   => ['https://dabadoc.com/dentistes', 'https://old.example/list'],
            'sources' => [
                ['tool' => 'serp.search', 'params' => ['q' => 'dentists'], 'purpose' => 'find dentists'],
                ['tool' => 'scrape.css', 'params' => ['url' => 'https://dabadoc.com/dentistes'], 'purpose' => 'directory'],
                ['tool' => 'scrape.css', 'params' => ['url' => 'https://old.example/list'], 'purpose' => 'old list'],
            ],
            'field_rules'     => [['when' => 'missing:phone', 'tool' => 'scrape.css']],
            'stop_conditions' => ['max_pages' => 5],
        ];
        $plan = $this->svc->editPlan($this->svc->approvedPlan($id)->id, $body);
        return [$id, $plan];
    }

    public function test_keyword_edit_keeps_steps_rules_and_stop_conditions(): void
    {
        [$id, $plan] = $this->seedDraftedPlan();

        $this->post('/plans/' . $plan->id . '/edit', [
            'queries' => "dentists casablanca
orthodontists
",
            'seeds'   => "https://dabadoc.com/dentistes
https://old.example/list
",
        ])->assertRedirect('/datasets/' . $id . '#details=setup');

        $body = $this->svc->approvedPlan($id)->body;
        $this->assertSame(['dentists casablanca', 'orthodontists'], $body['queries']);
        $this->assertCount(3, $body['sources']);
        $this->assertSame('serp.search', $body['sources'][0]['tool']);
        $this->assertSame([['when' => 'missing:phone', 'tool' => 'scrape.css']], $body['field_rules']);
        $this->assertSame(['max_pages' => 5], $body['stop_conditions']);
    }

    public function test_seed_url_edits_sync_the_scrape_steps(): void
    {
        [$id, $plan] = $this->seedDraftedPlan();

        $this->post('/plans/' . $plan->id . '/edit', [
            'queries' => "dentists casablanca
",
            'seeds'   => "https://dabadoc.com/dentistes
https://new.example/annuaire
",
        ])->assertRedirect();

        $body = $this->svc->approvedPlan($id)->body;
        $urls = array_map(static fn($s) => $s['params']['url'] ?? null,
            array_values(array_filter($body['sources'], static fn($s) => ($s['tool'] ?? '') === 'scrape.css')));
        $this->assertSame(['https://dabadoc.com/dentistes', 'https://new.example/annuaire'], $urls);
        $this->assertSame('directory', $body['sources'][1]['purpose'], 'kept steps stay intact');
        $this->assertSame('serp.search', $body['sources'][0]['tool']);
        $this->assertSame(['https://dabadoc.com/dentistes', 'https://new.example/annuaire'], $body['seeds']);
    }

    public function test_empty_plan_edit_keeps_setup_and_says_why(): void
    {
        $id = $this->seed();
        $plan = $this->svc->approvedPlan($id);

        $this->htmx('POST', '/plans/' . $plan->id . '/edit', ['queries' => '', 'seeds' => ''])
             ->assertOk()->assertSee('Add at least one keyword or seed URL')
             ->assertSee('<section class="sgc editing" id="sgc-plan"')->assertSee('id="sgc-plan-f" method="post"');   // the Plan form stays open with the error
        $this->post('/plans/' . $plan->id . '/edit', ['queries' => '', 'seeds' => ''])
             ->assertRedirect('/datasets/' . $id . '#details=setup');
        $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
    }

    public function test_edit_plan_updates_queries_and_redirects(): void
    {
        $id = $this->seed();
        $plan = $this->svc->approvedPlan($id);

        $this->post('/plans/' . $plan->id . '/edit', ['queries' => "only one query\n", 'seeds' => ''])
             ->assertRedirect('/datasets/' . $id . '#details=setup');

        $this->assertSame(['only one query'], $this->svc->getPlan($id)->body['queries']);
    }

    public function test_edit_plan_keeps_enrich_and_unique_fields(): void
    {
        $id = $this->seed();
        $plan = $this->svc->approvedPlan($id);
        $before = $this->svc->getDataset($id)->sources;

        $this->post('/plans/' . $plan->id . '/edit', [
            'queries' => "q\n", 'seeds' => '', 'enrich' => 'off',
            'schema' => [
                ['name' => 'name',  'type' => 'string', 'role' => 'identity'],
                ['name' => 'phone', 'type' => 'phone',  'role' => 'contact', 'unique' => '1'],
            ],
        ])->assertRedirect();

        $ds = $this->svc->getDataset($id);
        $this->assertSame('off', $ds->sources['enrich']);
        foreach ($before as $k => $v) {
            if ($k !== 'enrich') { $this->assertSame($v, $ds->sources[$k], "source key $k should be preserved"); }
        }
        $this->assertSame(['phone'], $ds->dedupKey);
    }

    public function test_edit_superseded_plan_redirects_gracefully(): void
    {
        $id = $this->seed();
        $old = $this->svc->approvedPlan($id);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 2, 1, ['queries' => ['v2']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);   // the old version is now Superseded

        $this->post('/plans/' . $old->id . '/edit', ['queries' => "new query\n", 'seeds' => ''])
             ->assertRedirect('/datasets/' . $id . '#details=setup');
        $this->htmx('POST', '/plans/' . $old->id . '/edit', ['queries' => "new query\n", 'seeds' => ''])
             ->assertOk()->assertSee('changed while you were editing')->assertSee('v2');
        $this->assertSame(['v2'], $this->svc->approvedPlan($id)->body['queries']);
    }

    // ── plan draft / approve / review (moved from DatasetPlanActionsTest) ─────

    /** A FakeLlm-backed service with one queued plan draft. */
    private function seedWithLlm(): string
    {
        $llm = new FakeLlm();
        $llm->pushExtract([
            'discovery_mode'    => 'search',
            'steps'             => [['tool' => 'serp.search', 'params' => [], 'purpose' => 'find dentists']],
            'seed_queries'      => ['dentists Casablanca', 'cabinet dentaire Casablanca'],
            'escalation_ladder' => [],
            'stop_conditions'   => [],
            'estimated_credits' => 100,
        ]);
        $this->svc = $this->llmService($llm);
        return $this->svc->createDataset(WorkspaceContext::default(), 'dentists-lisbon', 'Find dentists in Casablanca')->id;
    }

    /** An LLM-backed service whose passes are only recorded (never spawned or executed). */
    private function llmService(FakeLlm $llm): RunService
    {
        $dispatcher = new class implements \App\Lib\Harvester\Service\RunDispatcher {
            public function dispatch(string $runId): void {}
        };
        $exec = new class implements \App\Lib\Harvester\Service\RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, $llm, $exec, $dispatcher);
        RunServiceProvider::set($svc);
        return $svc;
    }

    public function test_draft_without_llm_redirects_not_500(): void
    {
        $id = $this->svc->createDataset(WorkspaceContext::default(), 'dentists-lisbon', 'Find dentists')->id;
        $this->post('/datasets/' . $id . '/plan/draft', [])->assertRedirect('/datasets/' . $id . '?err=draft');
    }

    public function test_draft_creates_plan_shown_in_setup(): void
    {
        $id = $this->seedWithLlm();
        $this->post('/datasets/' . $id . '/plan/draft', [])->assertRedirect('/datasets/' . $id);
        $this->tab($id, 'setup')->assertOk()->assertSee('dentists Casablanca');
    }

    public function test_approve_marks_plan_approved(): void
    {
        $id = $this->seedWithLlm();
        $this->post('/datasets/' . $id . '/plan/draft', [])->assertRedirect();
        $plan = $this->svc->getPlan($id);

        // Approve & run: approves the plan, starts the run and lands on the workbook.
        $this->post('/plans/' . $plan->id . '/approve', [])->assertRedirect('/datasets/' . $id);
        $this->assertCount(1, $this->svc->runs($id));
        $this->assertSame('approved', $this->svc->getPlan($id)->status->value);
    }

    public function test_approve_and_run_after_planning_failed_starts_a_search(): void
    {
        $id = $this->seedWithLlm();
        $failed = \App\Lib\Harvester\Domain\SearchState::fresh([])->with(['status' => 'stopped', 'error' => 'planning_failed', 'stopReason' => 'planning_failed']);
        $this->svc->updateDataset($id, ['search' => $failed->toArray()]);
        $this->post('/datasets/' . $id . '/plan/draft', [])->assertRedirect();
        $plan = $this->svc->getPlan($id);

        $this->post('/plans/' . $plan->id . '/approve', [])->assertRedirect('/datasets/' . $id);

        $state = \App\Lib\Harvester\Domain\SearchState::fromArray($this->svc->getDataset($id)->search);
        $this->assertSame('running', $state->status, 'the pass runs inside the search state machine');
        $this->assertNotSame($failed->id, $state->id);
        $runs = $this->svc->runs($id);
        $this->assertCount(1, $runs);
        $this->assertSame($state->id, $runs[0]->summary['search_id']);
    }

    public function test_approve_and_run_on_a_done_search_finds_more(): void
    {
        $id = $this->seedWithLlm();
        $done = \App\Lib\Harvester\Domain\SearchState::fresh(['max_passes' => 4])->with(['status' => 'done', 'stopReason' => 'max_passes']);
        $this->svc->updateDataset($id, ['search' => $done->toArray()]);
        $this->post('/datasets/' . $id . '/plan/draft', [])->assertRedirect();

        $this->post('/plans/' . $this->svc->getPlan($id)->id . '/approve', [])->assertRedirect('/datasets/' . $id);

        $state = \App\Lib\Harvester\Domain\SearchState::fromArray($this->svc->getDataset($id)->search);
        $this->assertSame('running', $state->status);
        $this->assertSame(4, $state->limits['max_passes'], 'find more keeps the previous limits');
        $this->assertSame($state->id, $this->svc->runs($id)[0]->summary['search_id']);
    }

    public function test_approve_via_htmx_returns_the_setup_pane(): void
    {
        $id = $this->seedWithLlm();
        $this->post('/datasets/' . $id . '/plan/draft', [])->assertRedirect();
        $plan = $this->svc->getPlan($id);

        $this->htmx('POST', '/plans/' . $plan->id . '/approve')->assertOk()
             ->assertSee('dentists Casablanca')->assertSee('Limits')->assertDontSee('<html');
        $this->assertSame('approved', $this->svc->getPlan($id)->status->value);
    }

    public function test_review_without_llm_answers_in_the_activity_pane(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->htmx('POST', '/datasets/' . $id . '/review')->assertOk()->assertSee('Couldn&#039;t get a review')->assertDontSee('&amp;#039;');
    }

    public function test_workbook_notice_is_escaped_once(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->get('/datasets/' . $id . '?err=search')->assertOk()
             ->assertSee('That didn&#039;t work.')->assertDontSee('&amp;#039;');
    }

    // ── retired routes ───────────────────────────────────────────────────────

    public function test_old_tabs_redirect_and_removed_routes_are_gone(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->addRow($id, 1, ['name' => 'Dr Ben Ali']);

        $this->get('/datasets/' . $id . '/data')->assertRedirect('/datasets/' . $id);
        $this->get('/datasets/' . $id . '/run')->assertRedirect('/datasets/' . $id);
        $this->get('/datasets/' . $id)->assertOk()->assertSee('Dr Ben Ali')->assertSee('id="wb-rows"');
        $this->get('/datasets/' . $id . '/run/rows')->assertNotFound();
        $this->post('/datasets/' . $id . '/feedback', ['guidance' => 'x'])->assertNotFound();
    }
}
