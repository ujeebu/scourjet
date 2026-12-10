<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, DatasetStatus, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/**
 * The workbook page (/datasets/{id}): header, toolbar state, grid and the state-dependent
 * strip, all rendered from server state so a reload restores everything.
 */
class WorkbookPageTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    /** A dataset with a name/phone/website schema and, optionally, a search state patch. */
    private function seed(?array $search = null, string $objective = 'Dentists in Casablanca with phone and website'): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), $objective, [
            ['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'phone', 'type' => 'string'],
            ['name' => 'website', 'type' => 'string'],
        ]);
        if ($search !== null) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        }
        return $ds->id;
    }

    /** The search's earlier runs, as the engine leaves them: cycles 1 to $n, finished (the screen numbers a run by its cycle). */
    private function pastRuns(string $id, int $n): void
    {
        $sid = (string) ($this->svc->getDataset($id)->search['id'] ?? '');
        for ($c = 1; $c <= $n; $c++) {
            (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $id, 'pv', $c, RunStatus::Complete,
                gmdate('Y-m-d\\TH:i:s\\Z', 1795000000 + $c * 600), gmdate('Y-m-d\\TH:i:s\\Z', 1795000000 + $c * 600 + 300), ['search_id' => $sid], 'complete'));
        }
    }

    private function addRow(string $dsId, array $fields, string $reviewState = 'pending', string $url = 'https://clinic.example/contact'): string
    {
        $id = bin2hex(random_bytes(8));
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, $fields,
            ['host' => (string) parse_url($url, PHP_URL_HOST), 'url' => $url], [], 80, $reviewState, null, $id,
        ));
        return $id;
    }

    public function test_workbook_renders_rows_and_header_from_schema(): void
    {
        $id = $this->seed(['status' => 'running']);
        $rowId = $this->addRow($id, ['name' => 'Dr Amal', 'phone' => '+212522000001', 'website' => '']);

        $body = $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('Dentists in Casablanca with phone and website')   // prompt heading
            ->assertSee('id="wb-state"')
            ->assertSee('id="wb-rows"')
            ->assertSee('id="wb-count"')
            ->assertSee('id="wb-activity"')
            ->assertSee('id="wb-strip"')
            ->assertSee('<aside class="cc" id="cc" aria-label="Command center"')   // the command center (spec 6.4)
            ->assertSee('id="cmp-text"')
            ->assertSee('id="details"')
            ->assertSee('Export')
            ->assertSee('Results')
            ->assertSee('Cut')
            ->assertSee('data-row-id="' . $rowId . '"')
            ->assertSee('data-source-url="https://clinic.example/contact"')
            ->assertSee('data-source-host="clinic.example"')
            ->assertSee('data-complete="0"')
            ->assertSee('Dr Amal')
            ->assertSee('+212522000001')
            ->getBody();

        // Names row comes from the schema; column letters above it.
        $this->assertMatchesRegularExpression('#<tr class="names">.*Name.*Phone.*Website.*Source#s', $body);
        $this->assertMatchesRegularExpression('#<th[^>]*>A</th>\s*<th[^>]*>B</th>\s*<th[^>]*>C</th>#', $body);
        // A missing value is an empty grey-dot cell (no em dash).
        $this->assertMatchesRegularExpression('#<td class="miss" aria-label="missing"></td>#u', $body);
        // The live client is wired with the stream cursors.
        $this->assertStringContainsString('data-stream="/datasets/' . $id . '/stream"', $body);
        $this->assertStringContainsString('data-rows-after="1"', $body);
        $this->assertStringContainsString('/js/workbook.js', $body);
        // Running: the sweep line class and placeholder rows.
        $this->assertMatchesRegularExpression('#class="wb running#', $body);
        $this->assertStringContainsString('class="ghost"', $body);
        $this->assertStringContainsString('Pause', $body);
    }

    public function test_planning_state_shows_planning_pill_and_working_line(): void
    {
        $id = $this->seed(['status' => 'planning']);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('>Planning</span>')
            ->assertSee('Reading your request');
    }

    public function test_planning_shows_the_current_step_and_a_four_step_line(): void
    {
        $id = $this->seed(['status' => 'planning', 'planner' => ['token' => 't', 'pid' => 1, 'at' => time(), 'stage' => 'drafting_plan', 'stage_at' => time()]]);
        $body = $this->get('/datasets/' . $id)->assertOk()->assertSee('Planning the first run')->getBody();
        $this->assertStringContainsString('aria-label="Step 3 of 4: Planning the first run"', $body);
        $this->assertSame(2, substr_count($body, '<i class="done"'));
        $this->assertSame(1, substr_count($body, '<i class="now"'));
        $this->assertSame(4, preg_match_all('#<i class="[a-z]*"></i>#', $body));
    }

    public function test_the_leads_not_yet_confirmed_show_as_one_count_with_their_names(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->svc->updateDataset($id, ['stats' => ['leads' => ['count' => 2, 'items' => [
            ['name' => 'Alpha Money', 'host' => 'roundup.example'], ['name' => 'Beta Cash', 'host' => 'roundup.example']]]]]);

        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('2 leads not confirmed yet.')
            ->assertSee('Alpha Money');
    }

    public function test_running_workbook_has_no_planning_line(): void
    {
        $id = $this->seed(['status' => 'running']);
        $this->get('/datasets/' . $id)->assertOk()->assertDontSee('class="steps"');
    }

    private function planWithFeasibility(string $id, array $feasibility): void
    {
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save(new PlanVersion(
            bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['notion alternatives']], PlanStatus::Approved, [],
            $feasibility, [], null, null,
        ));
    }

    public function test_feasibility_note_shows_under_heading_before_first_pass(): void
    {
        $id = $this->seed(['status' => 'running', 'passes' => 0], 'Competitors of Notion along with pricing');
        $this->planWithFeasibility($id, ['verdict' => 'caution', 'reason' => 'x', 'signals' => ['competitive_research']]);

        $this->get('/datasets/' . $id)->assertOk()->assertSee('class="msg warn act feas" id="wb-feas" role="alert"')->assertSee('competitor research');

        // Once pass 1 has ended the note is gone (Activity keeps the full warning).
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['passes' => 1])->toArray()]);
        $this->get('/datasets/' . $id)->assertOk()->assertDontSee('class="msg warn act feas"');
    }

    public function test_feasibility_note_keys_on_the_competitive_signal_not_the_verdict(): void
    {
        // A 'warn' verdict (thin supply too) that also flags competitor research shows the note.
        $warn = $this->seed(['status' => 'running'], 'Competitors of Notion');
        $this->planWithFeasibility($warn, ['verdict' => 'warn', 'reason' => 'x', 'signals' => ['competitive_research']]);
        $this->get('/datasets/' . $warn)->assertOk()->assertSee('class="msg warn act feas" id="wb-feas" role="alert"');

        // A caution for some other cause gets no competitor copy.
        $other = $this->seed(['status' => 'running'], 'Dentists in Casablanca');
        $this->planWithFeasibility($other, ['verdict' => 'caution', 'reason' => 'Few sources', 'signals' => []]);
        $this->get('/datasets/' . $other)->assertOk()->assertDontSee('class="msg warn act feas"');

        // Plans assessed before `signals` existed are recognised by the estimator's reason text.
        $old = $this->seed(['status' => 'running'], 'Notion alternatives');
        $this->planWithFeasibility($old, ['verdict' => 'caution',
            'reason' => 'This reads as competitive/comparison research. Its richest sources are bot-walled.']);
        $this->get('/datasets/' . $old)->assertOk()->assertSee('class="msg warn act feas" id="wb-feas" role="alert"');
    }

    public function test_error_code_from_an_old_tab_redirect_shows_as_a_notice(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->get('/datasets/' . $id . '/run?err=llm_budget')->assertRedirect('/datasets/' . $id . '?err=llm_budget');
        $this->get('/datasets/' . $id . '?err=llm_budget')->assertOk()
            ->assertSee('class="msg err" role="alert"')
            ->assertSee('Monthly LLM budget reached, so new runs are paused.');
        $this->get('/datasets/' . $id . '?err=bogus')->assertOk()->assertDontSee('class="msg err"');
    }

    public function test_a_pending_decision_says_what_finishing_takes_beyond_this_pass(): void
    {
        $id = $this->seed([
            'status'  => 'waiting',
            'pending' => ['step' => 'Find more', 'est_credits' => 3000.0, 'est_seconds' => 1500, 'crosses' => 'credits',
                'to_finish' => ['credits' => 4949.0, 'seconds' => 4296, 'pages' => 387, 'llm_usd' => 0.55, 'passes' => 2, 'within_limits' => false]],
        ]);

        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('3,000 credits')
            ->assertSee('<b>Waiting for your OK to find more</b>')
            ->assertSee('<dt>Run 1:</dt> <dd>about 3,000 credits, AI cost not estimated, 25 min</dd>')
            ->assertSee('<dt>Credits:</dt> <dd>0 spent, about 3,000 with run 1, 2,000 past this search&#039;s 1,000-credit limit</dd>')
            ->assertSee('<dt>To finish:</dt> <dd>about 4,949 credits and $0.55 of AI more over 2 runs, 72 min, more than this search&#039;s limits allow</dd>');
    }

    public function test_a_pass_waiting_because_the_balance_could_not_be_read_says_so(): void
    {
        // Review N1: an unknown balance is never "out of credits"; the card says why the pass waits for the OK.
        $id = $this->seed([
            'status'  => 'waiting',
            'passes'  => 1,
            'credits' => 300.0,
            'pending' => ['step' => 'Pass 2', 'est_credits' => 400.0, 'est_seconds' => 600, 'crosses' => 'balance'],
        ]);
        $this->pastRuns($id, 1);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('<dt>Run 2:</dt> <dd>about 400 credits, AI cost not estimated, 10 min</dd>')
            ->assertSee('<dt>Balance:</dt> <dd>could not be read just now</dd>')
            ->assertDontSee('past this search')
            ->assertSee('Go ahead');
    }

    public function test_reopened_search_renders_pending_decision_from_server_state(): void
    {
        $id = $this->seed([
            'status'  => 'waiting',
            'passes'  => 2,
            'credits' => 900.0,
            'pending' => ['step' => 'Pass 3', 'est_credits' => 1200.0, 'est_seconds' => 600, 'crosses' => 'credits'],
        ]);
        $this->addRow($id, ['name' => 'Dr Amal', 'phone' => '1', 'website' => 'a.ma']);
        $this->pastRuns($id, 2);

        $body = $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('>Needs you</span>')
            ->assertSee('class="strip decide"')
            ->assertSee('<b>Waiting for your OK to start run 3</b>')
            ->assertSee('<dt>Run 3:</dt> <dd>about 1,200 credits, AI cost not estimated, 10 min</dd>')
            ->assertSee('<dt>Credits:</dt> <dd>900 spent, about 2,100 with run 3, 1,100 past this search&#039;s 1,000-credit limit</dd>')
            ->assertSee('1,200 credits')
            ->assertSee('10 min')
            ->assertSee('1,000-credit limit')
            ->assertSee('Finish here')
            ->assertSee('Go ahead')
            ->assertSee('/datasets/' . $id . '/search/approve')
            ->assertSee('/datasets/' . $id . '/search/finish')
            ->getBody();
        $this->assertStringNotContainsString('class="wb running', $body);
    }

    public function test_done_state_shows_stop_reason_copy(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_rows', 'rows' => 2]);
        $this->addRow($id, ['name' => 'Dr Amal', 'phone' => '1', 'website' => 'a.ma']);
        $this->addRow($id, ['name' => 'Dr Badr', 'phone' => '', 'website' => '']);

        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('>Done</span>')
            ->assertSee('class="strip done"')
            ->assertSee('Reached your row limit')
            ->assertSee('1 complete')
            ->assertSee('Find more')
            ->assertSee('Repeat weekly')
            ->assertSee('Export CSV')
            ->assertSee('/datasets/' . $id . '/search/find-more')
            ->assertSee('/datasets/' . $id . '/search/repeat-weekly');
    }

    public function test_done_strip_shows_summary(): void
    {
        $summary = ['entities' => 2, 'fields' => [
            'name' => ['filled' => 2, 'total' => 2], 'phone' => ['filled' => 1, 'total' => 2], 'website' => ['filled' => 0, 'total' => 2],
        ], 'sources' => [], 'open_sources' => 0, 'next' => ['100% of rows have no Website']];
        $id = $this->seed(['status' => 'done', 'stopReason' => 'exhausted', 'rows' => 2, 'summary' => $summary]);
        $this->addRow($id, ['name' => 'Dr Amal', 'phone' => '1', 'website' => '']);
        $this->addRow($id, ['name' => 'Dr Badr', 'phone' => '', 'website' => '']);

        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();

        $strip = substr($body, strpos($body, 'class="strip done"'));
        $strip = substr($strip, 0, strpos($strip, '</div>'));
        $this->assertStringContainsString('<b>2 rows</b> found, 0 complete.', $strip);
        $this->assertStringContainsString('Least filled: Website 0%, Phone 50%.', $strip, 'the two weakest fields, weakest first');
        $this->assertStringContainsString('<a class="btn ghost" href="#details=activity">See summary</a>', $strip);

        // A search that ended before summaries existed has no summary link.
        $old = $this->seed(['status' => 'done', 'stopReason' => 'exhausted', 'rows' => 1]);
        $this->addRow($old, ['name' => 'Dr Amal', 'phone' => '1', 'website' => '']);
        $this->get('/datasets/' . $old)->assertOk()->assertSee('class="strip done"')->assertDontSee('See summary')->assertDontSee('Least filled');
    }

    public function test_stopped_out_of_credits_links_to_credits(): void
    {
        $id = $this->seed(['status' => 'stopped', 'stopReason' => 'out_of_credits']);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('>Stopped</span>')
            ->assertSee('class="strip stop"')
            ->assertSee('out of credits')
            ->assertSee('href="/credits"')
            ->assertSee('/datasets/' . $id . '/search/retry');
    }

    public function test_every_limit_stop_offers_retry_beside_its_link(): void
    {
        $cases = [
            'monthly_cap'        => 'href="#details=setup"',
            'llm_budget'         => 'href="/settings"',
            'llm_budget_project' => 'href="#details=setup"',
        ];
        foreach ($cases as $reason => $link) {
            $id = $this->seed(['status' => 'stopped', 'stopReason' => $reason]);
            $this->get('/datasets/' . $id)->assertOk()
                ->assertSee('class="strip stop"')
                ->assertSee($link)
                ->assertSee('/datasets/' . $id . '/search/retry');
        }
    }

    public function test_planning_offers_stop_not_pause(): void
    {
        $id = $this->seed(['status' => 'planning']);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('/datasets/' . $id . '/search/stop')
            ->assertDontSee('/datasets/' . $id . '/search/pause');
    }

    public function test_stopped_worker_died_offers_retry(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'worker_died']);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('The search stopped before it finished this run')
            ->assertSee('/datasets/' . $id . '/search/retry')
            ->assertSee('Retry');
    }

    public function test_stopped_on_an_internal_error_says_which_site_in_red_with_retry(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'worker_error', 'errorDetail' => 'tenders.example']);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('An internal error stopped the search while it was reading tenders.example')
            ->assertSee('/datasets/' . $id . '/search/retry')
            ->assertSee('Retry');
    }

    public function test_stopped_out_of_memory_says_which_site_in_red_with_retry(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'out_of_memory', 'errorDetail' => 'video.example']);
        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('Ran out of memory reading video.example')
            ->assertSee('st err')
            ->assertSee('/datasets/' . $id . '/search/retry')
            ->assertSee('Retry');
    }

    public function test_zero_results_done_shows_refine_and_sources(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'exhausted', 'rows' => 0]);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save(new PlanVersion(
            bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['dentists casablanca', 'dentiste maarif'], 'seeds' => ['https://dabadoc.com']],
            PlanStatus::Approved, [], [], [], null, null,
        ));

        $this->get('/datasets/' . $id)->assertOk()
            ->assertSee('Refine search')
            ->assertSee('See sources')
            ->assertSee('dentists casablanca')
            ->assertSee('The sources we found are used up')
            ->assertDontSee('<table class="grid"')
            ->assertDontSee('class="strip done"');
    }

    public function test_grid_escapes_html_and_keeps_utf8(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_rows']);
        $long = str_repeat('Very long clinic name ', 40);
        $this->addRow($id, [
            'name'    => '<script>alert(1)</script>',
            'phone'   => '"><img src=x onerror=alert(2)>',
            'website' => 'الدار البيضاء',
        ], 'pending', 'https://x.example/"><b>');
        $this->addRow($id, ['name' => $long, 'phone' => '', 'website' => '']);

        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringNotContainsString('<img src=x', $body);
        $this->assertStringNotContainsString('"><b>', $body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        $this->assertStringContainsString('الدار البيضاء', $body);
        $this->assertStringContainsString('dir="auto"', $body);
        $this->assertStringContainsString(htmlspecialchars(trim($long), ENT_QUOTES), $body);
    }

    public function test_every_row_is_on_the_page_and_an_old_cut_link_opens_the_cut_view(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_rows']);
        $kept = $this->addRow($id, ['name' => 'Dr Kept', 'phone' => '1', 'website' => 'a'], 'kept');
        $gone = $this->addRow($id, ['name' => 'Dr Gone', 'phone' => '1', 'website' => 'a'], 'cut');

        // Found first: the cut row is on the page, hidden from its first paint (the row views, wb-filters.js).
        $body = $this->get('/datasets/' . $id)->assertOk()->assertSee('Dr Kept')->assertSee('Dr Gone')->assertSee('class="kept"')->assertSee('data-view="found"')->getBody();
        $this->assertMatchesRegularExpression('#<tr id="r-' . $gone . '"[^>]* class="cut" hidden>#', $body);
        $this->assertMatchesRegularExpression('#<tr id="r-' . $kept . '"[^>]* class="kept">#', $body);
        // ?sheet=cut: the Cut view, every row on the page, the cut one with class cut.
        $cut = $this->get('/datasets/' . $id . '?sheet=cut')->assertOk()->assertSee('data-view="cut"')->assertSee('Dr Gone')->assertSee('Dr Kept')->getBody();
        $this->assertMatchesRegularExpression('#<tr id="r-' . $gone . '"[^>]* class="cut">#', $cut);
        $this->assertMatchesRegularExpression('#<tr id="r-' . $kept . '"[^>]* class="kept" hidden>#', $cut);
        $this->assertMatchesRegularExpression('#<button type="button" role="radio" aria-checked="true" tabindex="0" data-view="cut">#', $cut);
    }

    public function test_legacy_dataset_without_search_renders_as_done_without_strip(): void
    {
        $legacy = new Dataset('legacy1', 'default', 'Old dentists', 'dentists-lisbon', 'Old dentists objective',
            [['name' => 'name', 'type' => 'string']], [], [], [], [], [], DatasetStatus::Complete,
            ['rows' => 1, 'avgQuality' => 0, 'credits' => 120]);
        (new FileDatasetRepository($this->tmpDir . '/datasets'))->save($legacy);
        $this->addRow('legacy1', ['name' => 'Dr Old']);

        $this->get('/datasets/legacy1')->assertOk()
            ->assertSee('Old dentists objective')
            ->assertSee('>Done</span>')
            ->assertSee('Dr Old')
            ->assertSee('120')
            ->assertDontSee('class="strip')
            ->assertDontSee('data-active="1"');
    }

    public function test_legacy_dataset_with_running_run_reads_as_running(): void
    {
        $legacy = new Dataset('legacy2', 'default', 'Old run', 'dentists-lisbon', 'Old run objective',
            [['name' => 'name', 'type' => 'string']], [], [], [], [], [], DatasetStatus::Running, ['rows' => 0]);
        (new FileDatasetRepository($this->tmpDir . '/datasets'))->save($legacy);
        (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run('run1', 'legacy2', 'pv', 1, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z'), null, [], null));

        $this->get('/datasets/legacy2')->assertOk()->assertSee('>Running</span>')->assertSee('data-active="1"');
    }

    public function test_rows_from_a_started_run_show_in_the_workbook(): void
    {
        // What a run collected shows in the workbook, in arrival order.
        $exec = new class implements \App\Lib\Harvester\Service\RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(\App\Lib\Harvester\Domain\RunStage::Extract, 'done', 'reading clinic websites', 1.5, []);
                $onRow(['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma']);
                $onRow(['name' => 'Dr B', 'phone' => '+212522000002'], ['host' => 'b.ma', 'url' => 'https://b.ma']);
                return ['credits' => 1.0];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, false);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Find dentists in Casablanca',
            [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);

        $svc->startRun($ds->id);
        $body = $this->get('/datasets/' . $ds->id)->assertOk()->assertSee('Dr A')->assertSee('Dr B')->assertSee('a.ma')->getBody();
        // Arrival order: Dr A is row 2, Dr B row 3.
        // (After the row number, the Cut view's "Why it was cut" cell, empty on a row that was not cut.)
        $this->assertMatchesRegularExpression('#<td class="rh">2</td>\s*<td class="why"[^>]*></td>\s*<td[^>]*>Dr A</td>.*<td class="rh">3</td>\s*<td class="why"[^>]*></td>\s*<td[^>]*>Dr B</td>#s', $body);
    }

    public function test_old_tab_routes_redirect_to_workbook(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->get('/datasets/' . $id . '/data')->assertRedirect('/datasets/' . $id);
        $this->get('/datasets/' . $id . '/run')->assertRedirect('/datasets/' . $id);
        $this->get('/datasets/' . $id . '/settings')->assertRedirect('/datasets/' . $id . '#details=setup');
    }

    public function test_unknown_dataset_404(): void
    {
        $this->get('/datasets/deadbeefdeadbeef')->assertNotFound();
        $this->get('/datasets/deadbeefdeadbeef/stream')->assertNotFound();
    }

    public function test_malformed_dataset_id_404(): void
    {
        $this->get('/datasets/..%2F..%2Fetc')->assertNotFound();
        $this->get('/datasets/bad.id/stream')->assertNotFound();
    }

    public function test_sources_column_and_cell_bar_sources(): void
    {
        $id = $this->seed(['status' => 'running']);
        $a = ['host' => 'dir-one.example', 'url' => 'https://dir-one.example/list', 'at' => '2026-11-12T10:00:00Z'];
        $b = ['host' => 'dir-two.example', 'url' => 'https://dir-two.example/p/2', 'at' => '2026-11-12T10:05:00Z'];
        $rowId = bin2hex(random_bytes(8));
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $rowId, $id, 1, ['name' => 'Dr Amal', 'phone' => '+212522000001', 'website' => ''],
            ['host' => 'dir-one.example', 'url' => 'https://dir-one.example/list'], [], 80, 'pending', null, $rowId,
            fieldSources: [
                'name'  => [['value' => 'Dr Amal'] + $a, ['value' => 'Amal'] + $b],          // a conflicting value stays recorded
                'phone' => [['value' => '+212522000001'] + $a, ['value' => '+212522000001'] + $b],
            ],
            sources: [$a, $b],
            rev: 2,
        ));
        $old = $this->addRow($id, ['name' => 'Dr Old', 'phone' => '', 'website' => '']);   // saved before sources existed

        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // The Sources count column sits after the schema columns, before Source; it has a
        // hide-only menu and no rename form.
        $this->assertMatchesRegularExpression('#<tr class="names">.*Website.*<th class="nsrc">.*<span class="hdn">Sources</span>.*Source</th>#s', $body);
        $this->assertStringContainsString('<input type="hidden" name="col" value="sources">', $body);
        $this->assertMatchesRegularExpression('#<th[^>]*>A</th>\s*<th[^>]*>B</th>\s*<th[^>]*>C</th>\s*<th class="nsrc">D</th>\s*<th class="src">E</th>#', $body);
        $this->assertMatchesRegularExpression('#id="r-' . $rowId . '".*?<td class="nsrc">2</td>#s', $body);
        $this->assertMatchesRegularExpression('#id="r-' . $old . '".*?<td class="nsrc">1</td>#s', $body, 'an old row counts its first sighting');
        // The page carries the rev cursor (no counter yet: the highest rev on the rows).
        $this->assertStringContainsString('data-rev-after="2"', $body);

        // The cell bar's sources: per shown cell, the [host, url] pairs behind its current value.
        $ds = $this->svc->getDataset($id);
        $row = (new FileRowRepository($this->tmpDir . '/rows'))->find($rowId);
        $g = \App\Lib\Harvester\Service\Workbook::gridRow($row, \App\Lib\Harvester\Service\Workbook::columns($ds));
        $this->assertSame(2, $g['sources']);
        // Two pages of one listing host are one source.
        $c = ['host' => 'dir-one.example', 'url' => 'https://dir-one.example/list?page=2', 'at' => '2026-11-12T10:09:00Z'];
        $this->assertSame(1, \App\Lib\Harvester\Service\Workbook::gridRow($row->with(['sources' => [$a, $c]]), \App\Lib\Harvester\Service\Workbook::columns($ds))['sources']);
        $this->assertSame(2, \App\Lib\Harvester\Service\Workbook::gridRow($row->with(['sources' => [$a, $c, $b]]), \App\Lib\Harvester\Service\Workbook::columns($ds))['sources']);
        $this->assertSame([
            [['dir-one.example', 'https://dir-one.example/list']],                                      // name: only the matching value
            [['dir-one.example', 'https://dir-one.example/list'], ['dir-two.example', 'https://dir-two.example/p/2']],
            [],                                                                                          // website: empty
            [['dir-one.example', 'https://dir-one.example/list'], ['dir-two.example', 'https://dir-two.example/p/2']],   // Sources cell
        ], $g['cell_sources']);
        // On the page, a cell whose only source is the row's own is written [] (the cell bar reads [] as the row's source), and
        // the empty ones at the end are left out: a large table carried each row's own source once per cell. A row whose every
        // cell is so carries no list at all.
        $own = [$g['source_host'], $g['source_url']];
        $this->assertSame(['dir-one.example', 'https://dir-one.example/list'], $own);
        $this->assertStringContainsString('data-cell-sources="' . htmlspecialchars(json_encode([[], $g['cell_sources'][1], [], $g['cell_sources'][3]], JSON_UNESCAPED_SLASHES), ENT_QUOTES) . '"', $body);
        $this->assertDoesNotMatchRegularExpression('#<tr id="r-' . $old . '"[^>]*data-cell-sources#', $body, 'an old row: every cell from its own source');
        // workbook.js words it "host1, host2 (N sources)", N counting distinct hosts like the
        // Sources column: the pairs it reads for two pages of one host name that host twice.
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/js/workbook.js');
        $this->assertStringContainsString("hosts.join(', ') + (hosts.length > 1 ? ' (' + hosts.length + ' sources)' : '')", $js);
        $this->assertStringNotContainsString('srcs.length + \' sources', $js);
        $twoPages = \App\Lib\Harvester\Service\Workbook::gridRow($row->with(['sources' => [$a, $c]]), \App\Lib\Harvester\Service\Workbook::columns($ds));
        $bar = end($twoPages['cell_sources']);
        $this->assertSame(['dir-one.example'], array_values(array_unique(array_column($bar, 0))), 'one host behind both pages');
        $this->assertSame(1, $twoPages['sources']);
        $this->assertStringContainsString("f.kind === 'row_updates'", $js);
        $this->assertStringContainsString("'&rev_after=' + cursor.rev", $js);

        // Hideable like other columns: hidden, it leaves the header and the rows, and the
        // column menus offer it back. Exports never include it.
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { $this->post('/datasets/' . $id . '/schema', ['column_menu' => 'hide', 'col' => 'sources'])->assertOk(); }
        finally { unset($_SERVER['HTTP_HX_REQUEST']); }
        $this->assertTrue($this->svc->getDataset($id)->output['sources_hidden']);
        $this->assertSame([], (array) ($this->svc->getDataset($id)->output['hidden_columns'] ?? []));
        $hidden = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringNotContainsString('class="nsrc"', $hidden);
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { $pane = $this->get('/datasets/' . $id . '/details/columns')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
        $this->assertStringContainsString('Show Sources', $pane, 'the Columns pane offers it back (spec item 21)');
        $this->assertSame(['name', 'phone', 'website', 'source_host', 'source_url'], $this->svc->exportTable($id)['header']);
    }
}
