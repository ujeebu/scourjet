<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileRowRepository, FileRunRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter, SearchStream};

/**
 * The workbook's actions: search controls (POST /datasets/{id}/search/{action}), row marks
 * (POST /datasets/{id}/rows/mark) and steering (POST /datasets/{id}/steer). Also holds the
 * still-valid assertions of the retired DatasetFeedbackTest (steering persisted, 404s).
 */
class SearchControlsTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;   // a saved note's words follow the parked switches (SearchCopy::noteSaved): as committed here

    private RunService $svc;
    /** @var RunDispatcher&object{dispatched: list<string>} */
    private RunDispatcher $dispatcher;

    private string $errorLog;
    private string|false $prevErrorLog = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        // Logged failures go to a file the tests can read, not to the test output.
        $this->errorLog = $this->tmpDir . '/php-error.log';
        $this->prevErrorLog = ini_set('error_log', $this->errorLog);
        $this->svc = $this->service();
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        if ($this->prevErrorLog !== false) { ini_set('error_log', $this->prevErrorLog); }
        $this->restoreSwitches();
        parent::tearDown();
    }

    /** Passes are dispatched (recorded), never executed, so a started pass stays queued. */
    private function service(?\App\Lib\Harvester\Llm\Llm $llm = null, ?SearchStarter $starter = null): RunService
    {
        $this->dispatcher = new class implements RunDispatcher {
            public array $dispatched = [];
            public function dispatch(string $runId): void { $this->dispatched[] = $runId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        return RunServiceFactory::fileBacked($this->tmpDir, $llm, $exec, $this->dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $starter);
    }

    /** A dataset with an approved plan and, optionally, a stored search state. */
    private function seed(?array $search = null): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'phone', 'type' => 'string'],
        ]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        if ($search !== null) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        }
        return $ds->id;
    }

    private function addRow(string $dsId, string $name, string $reviewState = 'pending'): string
    {
        $id = RunService::newRowId();   // increasing, so rows sort in the order they were added
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, ['name' => $name, 'phone' => '+212522000001'],
            ['host' => 'clinic.example', 'url' => 'https://clinic.example/'], [], 80, $reviewState, null, $id,
        ));
        return $id;
    }

    private function state(string $id): SearchState
    {
        return SearchState::fromArray($this->svc->getDataset($id)->search);
    }

    private function reviewState(string $rowId): string
    {
        return (new FileRowRepository($this->tmpDir . '/rows'))->find($rowId)->reviewState;
    }

    /** POST as HTMX does (HX-Request: true). */
    private function htmx(string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            return $this->post($path, $body);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    }

    // ── Search controls ───────────────────────────────────────────────────────

    public function test_unknown_action_is_404(): void
    {
        $id = $this->seed(['status' => 'running']);
        $this->post('/datasets/' . $id . '/search/bogus')->assertNotFound();
        $this->post('/datasets/' . $id . '/search/..')->assertNotFound();
        $this->assertSame('running', $this->state($id)->status);
    }

    public function test_actions_on_an_unknown_dataset_are_404(): void
    {
        $this->post('/datasets/deadbeefdeadbeef/search/pause')->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/rows/mark', ['ids' => ['abc'], 'mark' => 'cut'])->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/cells/mark', ['row' => 'abc', 'column' => 'phone', 'code' => 'wrong_value'])->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/steer', ['guidance' => 'skip chains'])->assertNotFound();
        $this->post('/datasets/bad.id/steer', ['guidance' => 'x'])->assertNotFound();
        $this->post('/datasets/deadbeefdeadbeef/adjustments/undo')->assertNotFound();
    }

    public function test_pause_returns_paused_state_partial(): void
    {
        $id = $this->seed();
        $this->svc->searchLoop()->begin($id);
        $this->assertSame('running', $this->state($id)->status);

        $body = $this->htmx('/datasets/' . $id . '/search/pause')->assertOk()->getBody();

        $this->assertSame('paused', $this->state($id)->status);
        // The swap target comes first, the other regions ride along out of band.
        $this->assertMatchesRegularExpression('#^\s*<div id="wb-state"#', $body);
        $this->assertStringContainsString('>Paused</span>', $body);
        $this->assertMatchesRegularExpression('#<span id="wb-ctl"[^>]*hx-swap-oob="true"#', $body);
        // Paused shows Resume and Stop.
        $this->assertStringContainsString('/datasets/' . $id . '/search/resume', $body);
        $this->assertStringContainsString('/datasets/' . $id . '/search/stop', $body);
        $this->assertStringNotContainsString('<html', $body);
    }

    public function test_running_shows_stop_beside_pause_with_a_confirm_that_says_what_it_does(): void
    {
        $id = $this->seed(['status' => 'running']);
        $this->addRow($id, 'Clinic Atlas');
        $this->addRow($id, 'Clinic Anfa');
        $this->addRow($id, 'Clinic Cut', 'cut');
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // Pause, then Stop as its own button (a danger outline), in the header's control; no "more" menu while it runs.
        $this->assertMatchesRegularExpression('#<span id="wb-ctl" class="wb-ctl">.*/search/pause".*<button class="btn ghost sm" type="submit" data-busy="Pausing…">Pause</button></form>'
            . '<form class="inline" method="post" action="/datasets/' . $id . '/search/stop" hx-post="/datasets/' . $id . '/search/stop" hx-target="\#wb-state" hx-swap="outerHTML"'
            . ' data-confirm="The 2 rows found so far are kept\. It won&\#039;t run again until you press Find more\."'
            . ' data-confirm-title="Stop this search\?" data-confirm-ok="Stop" data-confirm-cancel="Keep running" data-confirm-variant="danger">'
            . '<button class="btn sm stop" type="submit" data-busy="Stopping…">Stop</button></form></span>#s', $body);
        $this->assertStringNotContainsString('<details class="ctl-more">', $body, 'Stop is not in a menu too');

        // Paused: Resume and the same Stop.
        $this->svc->updateDataset($id, ['search' => $this->state($id)->with(['status' => 'paused'])->toArray()]);
        $paused = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#>Resume</button></form><form class="inline" method="post" action="/datasets/' . $id . '/search/stop"[^>]*data-confirm-cancel="Keep running"#', $paused);

        // A search that repeats on a schedule runs again then: the confirm says so.
        $this->svc->updateDataset($id, ['schedule' => ['enabled' => true, 'frequency' => 'weekly', 'time' => '09:00']]);
        $this->assertStringContainsString('data-confirm="The 2 rows found so far are kept. It runs again at its next scheduled time (weekly at 09:00 UTC), or when you press Find more."',
            $this->get('/datasets/' . $id)->getBody());
    }

    public function test_stops_confirm_counts_the_rows_kept(): void
    {
        $this->assertSame("Nothing has been found yet. It won't run again until you press Find more.", \App\Lib\Harvester\Service\SearchCopy::stopConfirm(0, null));
        $this->assertSame("The 1 row found so far is kept. It won't run again until you press Find more.", \App\Lib\Harvester\Service\SearchCopy::stopConfirm(1, null));
        $this->assertSame('The 1,204 rows found so far are kept. It runs again at its next scheduled time (daily at 06:00 UTC), or when you press Find more.',
            \App\Lib\Harvester\Service\SearchCopy::stopConfirm(1204, ['frequency' => 'daily', 'time' => '06:00']));
    }

    public function test_stop_ends_the_search_as_done(): void
    {
        $id = $this->seed(['status' => 'paused']);
        $this->post('/datasets/' . $id . '/search/stop')->assertRedirect('/datasets/' . $id);
        $this->assertSame('done', $this->state($id)->status);
        $this->assertSame('stopped_by_user', $this->state($id)->stopReason);
        $this->get('/datasets/' . $id)->assertOk()->assertSee('Stopped by you');
    }

    public function test_a_plan_cancelled_before_its_first_run_says_what_planning_spent(): void
    {
        // A self-hosted install's bookstores in Montréal: cancelled at the plan, the card said "nothing was read or spent"
        // beside the $0.02 of AI planning had used (QA A-7).
        $id = $this->seed(['status' => 'waiting']);
        (new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost'))->record(new \App\Lib\Harvester\Domain\CostEntry(
            'plan1', $id, '', 'LLM', \App\Lib\Harvester\Service\BudgetLedger::PLANNING_OP, 20.0, gmdate('Y-m-d\TH:i:s\Z')));
        $this->post('/datasets/' . $id . '/search/stop')->assertRedirect('/datasets/' . $id);
        $this->assertSame(['done', 'stopped_by_user', 0], [$this->state($id)->status, $this->state($id)->stopReason, $this->state($id)->passes]);
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('Cancelled before it ran', $body);
        $this->assertStringContainsString('Stopped by you before the first run. Planning used $0.02 of AI; nothing else was read or spent. Find more starts it from the same plan.', $body);
        $this->assertStringNotContainsString('so nothing was read or spent', $body);
    }

    public function test_approve_continues_search(): void
    {
        $id = $this->seed([
            'status' => 'waiting', 'passes' => 2, 'credits' => 900.0,
            'pending' => ['step' => 'Pass 3', 'est_credits' => 450.0, 'est_seconds' => 60, 'crosses' => 'credits'],
        ]);

        $body = $this->htmx('/datasets/' . $id . '/search/approve')->assertOk()->getBody();

        $s = $this->state($id);
        $this->assertSame('running', $s->status);
        $this->assertNull($s->pending);
        $this->assertCount(1, $this->dispatcher->dispatched, 'Go ahead starts exactly one pass');
        $this->assertStringContainsString('>Running</span>', $body);
        $this->assertStringNotContainsString('class="strip"', $body);

        // A double click is a no-op: no second pass.
        $this->htmx('/datasets/' . $id . '/search/approve')->assertOk();
        $this->assertCount(1, $this->dispatcher->dispatched);
    }

    /**
     * At its credit limit the strip offers a New limit (a figure past what it spent, or No limit), so the search is not asked
     * at every run (Simo, 2026-12-10). Go ahead with it saves it on the search and its Setup; a figure not above what it spent
     * starts nothing and says why.
     */
    public function test_at_its_credit_limit_a_new_limit_or_none_can_be_given(): void
    {
        $id = $this->seed([
            'status' => 'waiting', 'passes' => 2, 'credits' => 900.0, 'limits' => ['ask_credits' => 1000, 'max_credits' => 1000] + SearchState::defaultLimits(),
            'pending' => ['step' => 'Pass 3', 'est_credits' => 450.0, 'est_seconds' => 60, 'crosses' => 'credits'],
        ]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<summary class="textbtn">New limit</summary>#', $page);
        $this->assertMatchesRegularExpression('#name="credits" value="2,000" inputmode="numeric" autocomplete="off" data-min="901"#', $page, 'past what it spent; twice the limit offered');
        $this->assertStringContainsString('name="no_limit" value="1"> No limit', $page);

        $this->htmx('/datasets/' . $id . '/search/approve', ['new_limit' => '1', 'credits' => '900'])->assertOk();
        $this->assertSame('waiting', $this->state($id)->status, 'not above what it spent: nothing starts');
        $this->assertCount(0, $this->dispatcher->dispatched);

        $this->htmx('/datasets/' . $id . '/search/approve', ['new_limit' => '1', 'credits' => '5,000'])->assertOk();
        $s = $this->state($id);
        $this->assertSame(['running', 5000, 5000], [$s->status, (int) $s->limits['ask_credits'], (int) $s->limits['max_credits']]);
        $this->assertSame([5000, 5000], [(int) $this->svc->getDataset($id)->budget['ask_credits'], (int) $this->svc->getDataset($id)->budget['max_credits']]);
        $this->assertCount(1, $this->dispatcher->dispatched);
    }

    public function test_at_its_credit_limit_no_limit_lifts_it_for_good(): void
    {
        $id = $this->seed([
            'status' => 'waiting', 'passes' => 2, 'credits' => 900.0,
            'pending' => ['step' => 'Pass 3', 'est_credits' => 450.0, 'est_seconds' => 60, 'crosses' => 'credits'],
        ]);
        $this->htmx('/datasets/' . $id . '/search/approve', ['new_limit' => '1', 'credits' => '10', 'no_limit' => '1'])->assertOk();
        $s = $this->state($id);
        $this->assertSame('running', $s->status);
        $this->assertFalse(SearchState::creditsLimited($s->limits));
        $this->assertTrue($this->svc->getDataset($id)->budget[SearchState::NO_CREDIT_LIMIT]);
        $this->assertCount(1, $this->dispatcher->dispatched);
    }

    public function test_finish_marks_done(): void
    {
        $id = $this->seed([
            'status' => 'waiting',
            'pending' => ['step' => 'Pass 2', 'est_credits' => 1200.0, 'est_seconds' => 60, 'crosses' => 'credits'],
        ]);
        $this->addRow($id, 'Dr Amal');

        $body = $this->htmx('/datasets/' . $id . '/search/finish')->assertOk()->getBody();

        $this->assertSame('done', $this->state($id)->status);
        $this->assertSame('finished_by_user', $this->state($id)->stopReason);
        $this->assertStringContainsString('>Done</span>', $body);
        $this->assertStringContainsString('class="strip done"', $body);
        $this->assertStringContainsString('Finished by you', $body);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public function test_find_more_starts_new_search(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_rows']);
        $before = $this->state($id)->id;

        $this->post('/datasets/' . $id . '/search/find-more')->assertRedirect('/datasets/' . $id);

        // The person's start: the plan-ready card first, nothing dispatched until Proceed.
        $ready = $this->state($id);
        $this->assertNotSame($before, $ready->id, 'Find more starts a fresh search');
        $this->assertSame(['waiting', true, 'Find more'], [$ready->status, (bool) ($ready->pending['review'] ?? false), $ready->pending['step'] ?? null]);
        $this->assertCount(0, $this->dispatcher->dispatched);
        $this->post('/datasets/' . $id . '/search/approve')->assertRedirect('/datasets/' . $id);

        $s = $this->state($id);
        $this->assertSame($ready->id, $s->id);
        $this->assertSame('running', $s->status);
        $this->assertCount(1, $this->dispatcher->dispatched);
        $run = $this->svc->getRun($this->dispatcher->dispatched[0]);
        $this->assertSame($s->id, $run->summary['search_id'] ?? null);
    }

    public function test_retry_requeues_planning(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'planning_failed', 'stopReason' => 'planning_failed']);
        $starter = new class implements SearchStarter {
            public array $dispatched = [];
            public function dispatch(string $datasetId): void { $this->dispatched[] = $datasetId; }
        };
        RunServiceProvider::set($this->svc = $this->service(null, $starter));

        $body = $this->htmx('/datasets/' . $id . '/search/retry')->assertOk()->getBody();

        $this->assertSame('planning', $this->state($id)->status);
        $this->assertSame([$id], $starter->dispatched);
        $this->assertSame([], $this->dispatcher->dispatched, 'planning comes before any pass');
        $this->assertStringContainsString('>Planning</span>', $body);
    }

    public function test_retry_resumes_a_search_whose_pass_worker_died(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'worker_died', 'passes' => 1]);

        $this->post('/datasets/' . $id . '/search/retry')->assertRedirect('/datasets/' . $id);
        $this->assertSame(['waiting', 'Pass 2'], [$this->state($id)->status, $this->state($id)->pending['step'] ?? null], 'Retry shows the card first');
        $this->assertNull($this->state($id)->error);
        $this->assertCount(0, $this->dispatcher->dispatched);
        $this->post('/datasets/' . $id . '/search/approve')->assertRedirect('/datasets/' . $id);

        $this->assertSame('running', $this->state($id)->status);
        $this->assertCount(1, $this->dispatcher->dispatched);
    }

    /**
     * The run Retry names beside its estimate is the run it starts (Task 5c review 6b): the next cycle of the dataset, after
     * every run of it, an earlier search's too.
     */
    public function test_retry_starts_the_run_its_estimate_names(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'worker_died', 'passes' => 1]);
        $runs = new FileRunRepository($this->tmpDir . '/runs');
        $state = $this->state($id);
        // Runs 1 and 2 were an earlier search's (before Find more); run 3, this search's, stopped when its worker died.
        foreach ([1, 2] as $c) { $runs->save(new Run('older' . $c, $id, 'plan', $c, RunStatus::Complete, '2026-11-0' . $c . 'T10:00:00Z', '2026-11-0' . $c . 'T10:05:00Z', ['search_id' => 'earlier', 'credits' => 10.0], 'complete')); }
        $runs->save(new Run('cut3', $id, 'plan', 3, RunStatus::Failed, '2026-11-03T10:00:00Z', '2026-11-03T10:05:00Z', ['search_id' => $state->id, 'credits' => 60.0], 'worker_died'));
        $this->svc->updateDataset($id, ['search' => $state->with(['passLog' => ['cut3' => ['rows' => 4, 'credits' => 60.0, 'seconds' => 300, 'pages' => 30]]])->toArray()]);

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<dt>Retry:</dt> <dd>run 4, about [\d,]+ credits#', $page);
        $this->assertStringContainsString('<b>Run 3</b> <span>stopped · ', $page);

        $this->post('/datasets/' . $id . '/search/retry')->assertRedirect('/datasets/' . $id);
        $this->assertStringContainsString('Run 4 is expected to take', $this->get('/datasets/' . $id)->assertOk()->getBody(), 'the card names it too');
        $this->post('/datasets/' . $id . '/search/approve')->assertRedirect('/datasets/' . $id);
        $this->assertCount(1, $this->dispatcher->dispatched);
        $this->assertSame(4, $this->svc->getRun($this->dispatcher->dispatched[0])->cycle, 'the run Retry named');
    }

    public function test_retry_resumes_a_search_stopped_out_of_credits(): void
    {
        $id = $this->seed(['status' => 'stopped', 'stopReason' => 'out_of_credits', 'passes' => 1]);

        $this->post('/datasets/' . $id . '/search/retry')->assertRedirect('/datasets/' . $id);
        $this->assertSame('waiting', $this->state($id)->status);
        $this->post('/datasets/' . $id . '/search/approve')->assertRedirect('/datasets/' . $id);

        $this->assertSame('running', $this->state($id)->status);
        $this->assertNull($this->state($id)->stopReason);
        $this->assertCount(1, $this->dispatcher->dispatched);
    }

    public function test_deleting_a_running_search_stops_its_pass_first(): void
    {
        $id = $this->seed();
        $this->svc->searchLoop()->begin($id);
        $run = $this->svc->runs($id)[0];
        $this->assertSame(\App\Lib\Harvester\Domain\RunStatus::Queued, $run->status);

        $this->post('/datasets/' . $id . '/delete')->assertRedirect('/searches');

        // The pass was cancelled first: its stop flag is set and stays (a worker outliving its kill sees it); then the run went
        // with the search, as every file of it does.
        $this->assertTrue((new FileCancellationStore($this->tmpDir . '/cancel'))->isCancelled($run->id));
        $this->assertFileDoesNotExist($this->tmpDir . '/runs/' . $run->id . '.json');
        $this->assertSame([], $this->svc->runs($id));
        $this->assertFalse($this->svc->datasetExists($id));
    }

    public function test_repeat_weekly_sets_weekly_schedule(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_rows']);
        $this->addRow($id, 'Dr Amal');
        $this->svc->updateDataset($id, ['schedule' => ['enabled' => false, 'frequency' => 'daily', 'hour' => 7]]);

        $body = $this->htmx('/datasets/' . $id . '/search/repeat-weekly')->assertOk()->getBody();

        $schedule = $this->svc->getDataset($id)->schedule;
        $this->assertTrue($schedule['enabled']);
        $this->assertSame('weekly', $schedule['frequency']);
        $this->assertSame(7, $schedule['hour'], 'other schedule keys are kept');
        $this->assertSame('done', $this->state($id)->status, 'the search itself is untouched');
        $this->assertStringContainsString('Repeats weekly', $body);
        $this->assertStringNotContainsString('/search/repeat-weekly', $body);
    }

    // ── Row marks ─────────────────────────────────────────────────────────────

    public function test_mark_cut_updates_the_row_in_place_and_the_cut_view_holds_it(): void
    {
        $id = $this->seed(['status' => 'running']);
        $cut = $this->addRow($id, 'Dr Gone');
        $stay = $this->addRow($id, 'Dr Stay');

        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$cut], 'mark' => 'cut'])->assertOk()->getBody();

        $this->assertSame('cut', $this->reviewState($cut));
        $this->assertSame([$cut], array_map(fn($r) => $r->id, $this->svc->rows($id, ['reviewState' => 'cut'])));
        $this->assertSame([$stay], array_map(fn($r) => $r->id, $this->svc->rows($id)));
        // The row is replaced in place as a cut row (the row views hide it on Found), and the Cut count and counts update.
        // Each <tr> sits in a <template>: after the leading <div> regions the HTML parser would
        // drop a bare <tr>, and htmx would never swap it (found in the real-browser pass).
        $this->assertMatchesRegularExpression('#<template><tr id="r-' . $cut . '" hx-swap-oob="true"[^>]* class="cut">#', $body);
        $this->assertStringNotContainsString('hx-swap-oob="delete"', $body);
        $this->assertMatchesRegularExpression('#<span id="wb-cut-n"[^>]*hx-swap-oob="true"[^>]*>1</span>#', $body);
        $this->assertStringContainsString('data-count="1"', $body);

        // ?sheet=cut opens on the Cut view, with every row on the page: the cut one with class cut.
        $page = $this->get('/datasets/' . $id . '?sheet=cut')->assertOk()->assertSee('data-view="cut"')->assertSee('Dr Gone')->assertSee('Dr Stay')
            ->assertSee('data-row-id="' . $cut . '"')->getBody();
        $this->assertMatchesRegularExpression('#<tr id="r-' . $cut . '"[^>]* class="cut">#', $page);

        // Restoring it from the Cut view puts it back in place, no longer cut.
        $back = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$cut], 'mark' => 'clear'])->assertOk()->getBody();
        $this->assertSame('pending', $this->reviewState($cut));
        $this->assertMatchesRegularExpression('#<template><tr id="r-' . $cut . '" hx-swap-oob="true"[^>]*>#', $back);
        $this->assertDoesNotMatchRegularExpression('#<tr id="r-' . $cut . '"[^>]* class="cut"#', $back);
        // Without HTMX the mark goes back to the search itself, the Cut view's old sheet field or not.
        $this->post('/datasets/' . $id . '/rows/mark', ['ids' => [$cut], 'mark' => 'cut', 'sheet' => 'cut'])->assertRedirect('/datasets/' . $id);
    }

    public function test_stream_cursor_stays_consistent_after_a_cut(): void
    {
        $id = $this->seed(['status' => 'running']);
        $a = $this->addRow($id, 'Dr A');
        $this->addRow($id, 'Dr B');
        $cursor = count((new \App\Lib\Harvester\Service\Workbook($this->svc))->rows($id));   // what the page hands the client

        $this->post('/datasets/' . $id . '/rows/mark', ['ids' => [$a], 'mark' => 'cut'])->assertRedirect('/datasets/' . $id);
        $c = $this->addRow($id, 'Dr C');

        $frames = array_map(fn($f) => json_decode($f, true),
            iterator_to_array(SearchStream::frames($this->svc, $id, $cursor, -1, null, fn() => '', 1, 0), false));
        $kinds = array_column($frames, 'kind');
        $this->assertNotContains('reload', $kinds, 'a cut never shrinks the row list');
        $rows = array_merge(...array_map(fn($f) => $f['rows'], array_filter($frames, fn($f) => $f['kind'] === 'rows')));
        $this->assertSame([$c], array_column($rows, 'id'), 'only the new row streams; the cut one is not resent');
        $state = array_values(array_filter($frames, fn($f) => $f['kind'] === 'state'))[0];
        $this->assertSame(2, $state['count'], 'the cut row no longer counts');
    }

    public function test_bulk_keep_marks_all_ids(): void
    {
        $id = $this->seed(['status' => 'done']);
        $r1 = $this->addRow($id, 'Dr One');
        $r2 = $this->addRow($id, 'Dr Two');
        $r3 = $this->addRow($id, 'Dr Three');

        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r1, $r2], 'mark' => 'keep', 'sheet' => 'results'])->assertOk()->getBody();

        $this->assertSame('kept', $this->reviewState($r1));
        $this->assertSame('kept', $this->reviewState($r2));
        $this->assertSame('pending', $this->reviewState($r3));
        foreach ([$r1, $r2] as $r) {
            $this->assertMatchesRegularExpression('#<template>\s*<tr id="r-' . $r . '"[^>]*hx-swap-oob="true"[^>]*class="kept".*?</tr>\s*</template>#s', $body);
        }
        $this->assertStringNotContainsString('r-' . $r3, $body);

        // Toggling Keep again clears the mark.
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r1], 'mark' => 'clear'])->assertOk();
        $this->assertSame('pending', $this->reviewState($r1));
        $this->assertSame('kept', $this->reviewState($r2));
    }

    public function test_mark_ignores_ids_from_other_datasets(): void
    {
        $mine = $this->seed(['status' => 'done']);
        $other = $this->seed(['status' => 'done']);
        $own = $this->addRow($mine, 'Dr Mine');
        $foreign = $this->addRow($other, 'Dr Other');

        $body = $this->htmx('/datasets/' . $mine . '/rows/mark', ['ids' => [$foreign, $own, '*', '../x'], 'mark' => 'cut'])->assertOk()->getBody();

        $this->assertSame('pending', $this->reviewState($foreign));
        $this->assertSame('cut', $this->reviewState($own));
        $this->assertStringNotContainsString($foreign, $body);
    }

    public function test_mark_with_an_unknown_mark_changes_nothing(): void
    {
        $id = $this->seed(['status' => 'done']);
        $r = $this->addRow($id, 'Dr Amal');
        $this->post('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'delete'])->assertRedirect('/datasets/' . $id);
        $this->assertSame('pending', $this->reviewState($r));
    }

    public function test_workbook_has_select_mode_and_bulk_actions(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->addRow($id, 'Dr Amal');
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // Select is a toggle in the sheet's corner, above the row numbers: an icon named "Select rows" (operator, 2026-11-29).
        $this->assertMatchesRegularExpression('#<tr class="letters"[^>]*><th class="rh corner"><span class="sr-only">Row</span><button class="selmode" type="button" data-select-mode aria-pressed="false" aria-label="Select rows" title="Select rows"><svg [^>]*aria-hidden="true">#', $body);
        $this->assertSame(1, substr_count($body, 'data-select-mode'), 'one toggle: none left in the toolbar');
        $this->assertMatchesRegularExpression('#<form[^>]*id="wb-bulk"[^>]*hx-post="/datasets/' . $id . '/rows/mark"#', $body);
        // Found: Cut selected; Restore selected (mark=restore) waits for the Cut view. No Keep selected.
        $this->assertSame(['restore' => true, 'cut' => false], $this->bulkHidden($body));
        $this->assertStringNotContainsString('Keep selected', $body);
        $this->assertStringNotContainsString('value="keep"', $body);
        // The Cut view (the old ?sheet=cut link): Restore selected only (a restore asks no reason).
        $this->assertSame(['restore' => false, 'cut' => true], $this->bulkHidden($this->get('/datasets/' . $id . '?sheet=cut')->assertOk()->getBody()));
    }

    /** The bulk bar's Restore selected and Cut selected, each hidden or not as the page opens. @return array<string, bool> */
    private function bulkHidden(string $page): array
    {
        $this->assertSame(1, preg_match('#<form[^>]*id="wb-bulk".*?</form>#s', $page, $form), 'the bulk bar is on the page');
        $this->assertSame(2, preg_match_all('#<button[^>]*name="mark"#', $form[0]), 'two bulk marks: ' . $form[0]);
        $hidden = static fn(string $tag): bool => (bool) preg_match('#\shidden(\s|>|$)#', $tag);
        $this->assertSame(1, preg_match('#<button[^>]*value="restore"[^>]*>Restore selected</button>#', $form[0], $restore));
        $this->assertSame(1, preg_match('#<button[^>]*value="cut"[^>]*>Cut selected</button>#', $form[0], $cut));
        return ['restore' => $hidden(strstr($restore[0], '>', true) . '>'), 'cut' => $hidden(strstr($cut[0], '>', true) . '>')];
    }

    public function test_a_row_shows_cut_a_cut_row_restore_and_no_row_shows_keep(): void
    {
        $id = $this->seed(['status' => 'done']);
        $pending = $this->addRow($id, 'Dr Pending');
        $cut = $this->addRow($id, 'Dr Cut', 'cut');
        $kept = $this->addRow($id, 'Dr Kept', 'kept');
        // A row a check left unconfirmed (RowChecks: its address names several places): partly confirmed; Confirm vouches for it.
        $check = $this->addRow($id, 'Dr Check');
        (new FileRowRepository($this->tmpDir . '/rows'))->modify($id, $check, static fn(DatasetRow $r): DatasetRow => $r->with(['fieldSources' => ['name' => [
            ['value' => 'Dr Check', 'host' => 'clinic.example', 'url' => 'https://clinic.example/', 'flags' => [\App\Lib\Harvester\Entity\PlaceList::FLAG]]]]]));

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame([['Cut', 'cut']], $this->rowMarks($page, $pending));
        $this->assertSame([['Restore', 'restore']], $this->rowMarks($page, $cut), 'a cut row: Restore in place of Cut');
        $this->assertSame([['Cut', 'cut']], $this->rowMarks($page, $kept), 'a row the person restored looks like any row');
        $this->assertSame([['Confirm', 'restore'], ['Cut', 'cut']], $this->rowMarks($page, $check));
        $this->assertStringNotContainsString('aria-label="Keep"', $page);
        $this->assertStringNotContainsString('"mark":"keep"', html_entity_decode($page, ENT_QUOTES));
        $this->assertStringNotContainsString('"mark":"clear"', html_entity_decode($page, ENT_QUOTES));
        // The row views: Found, Confirmed, Partly confirmed and Cut. Found has every row in the table, the ones the person
        // restored too; Confirmed those with nothing left unconfirmed (a row the person restored is: they vouched for it).
        $this->assertStringNotContainsString('data-view="kept"', $page);
        $this->assertStringNotContainsString('Kept by you', $page);
        $this->assertSame(1, preg_match('#data-view="found"[^>]*>Found <span class="n" data-view-n="found">3</span>#', $page), 'the pending row, the kept one and the partly confirmed one');
        $this->assertSame(1, preg_match('#data-view="confirmed"[^>]*>Confirmed <span class="n" data-view-n="confirmed">2</span>#', $page));
        $this->assertSame(1, preg_match('#data-view="partly"[^>]*><span class="lv-dot" aria-hidden="true"></span><span>Partly<span class="wb-tabs__long"> confirmed</span></span> <span class="n" data-view-n="partly">1</span>#', $page));

        // A mark's answer has the row again, out of band, with the same buttons.
        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$pending], 'mark' => 'cut'])->assertOk()->getBody();
        $this->assertSame([['Restore', 'restore']], $this->rowMarks($body, $pending));
        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$pending], 'mark' => 'restore'])->assertOk()->getBody();
        $this->assertSame([['Cut', 'cut']], $this->rowMarks($body, $pending));
        $this->assertMatchesRegularExpression('#<tr id="r-' . $pending . '"[^>]*class="kept"#', $body, 'kept, as a kept row looks');
    }

    /** The mark buttons in a row's actions, each as [its name, the mark it posts]. @return list<array{0: string, 1: string}> */
    private function rowMarks(string $html, string $rowId): array
    {
        $this->assertSame(1, preg_match('#<tr id="r-' . $rowId . '".*?<td class="act"><span class="ra">(.*?)</span></td>#s', $html, $m), 'the row ' . $rowId);
        preg_match_all('#<button[^>]*aria-label="([^"]+)"[^>]*hx-vals=\'([^\']*)\'#', $m[1], $b, PREG_SET_ORDER);
        return array_map(static fn(array $x): array => [$x[1], (string) (json_decode(html_entity_decode($x[2], ENT_QUOTES), true)['mark'] ?? '')], $b);
    }

    public function test_restore_puts_cut_rows_back_kept_with_no_reason_and_says_how_many(): void
    {
        $id = $this->seed(['status' => 'done']);
        $a = $this->addRow($id, 'Dr A');
        $b = $this->addRow($id, 'Dr B');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'cut', 'reasons' => [$a => 'A chain'], 'codes' => [$a => 'wrong_entity']])->assertOk();

        // A reason or a code sent with it is not kept: a restore asks none, and the cut's goes with the cut.
        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a], 'mark' => 'restore', 'reasons' => [$a => 'typed anyway'], 'codes' => [$a => 'verified']])->assertOk()->getBody();
        $row = (new FileRowRepository($this->tmpDir . '/rows'))->find($a);
        $this->assertSame(['kept', null, null], [$row->reviewState, $row->reviewReason, $row->reviewCode]);
        $this->assertArrayNotHasKey('mark', $row->notes, 'no reason of the person\'s to check');
        $this->assertMatchesRegularExpression('#<p id="wb-marks"[^>]*><span>1 row restored</span><span aria-hidden="true"> · </span><button[^>]*>Undo</button></p>#', $body);

        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'restore'])->assertOk()->getBody();
        $this->assertSame(['kept', 'kept'], [$this->reviewState($a), $this->reviewState($b)]);
        $this->assertStringContainsString('<span>1 row restored</span>', $body, 'only the row it changed: the other was restored already');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'cut'])->assertOk();
        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'restore'])->assertOk()->getBody();
        $this->assertStringContainsString('<span>2 rows restored</span>', $body);
    }

    // ── Keep / cut reasons ────────────────────────────────────────────────────

    private function reviewReason(string $rowId): ?string
    {
        return (new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmpDir . '/rows'))->find($rowId)?->reviewReason;
    }

    public function test_mark_stores_the_reason_and_shows_it_on_the_row(): void
    {
        $id = $this->seed(['status' => 'running']);
        $r = $this->addRow($id, 'Dr Chain');

        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'keep', 'reasons' => [$r => '  Right city, right size  ']])->assertOk()->getBody();

        $this->assertSame('Right city, right size', $this->reviewReason($r));
        $this->assertStringContainsString('data-reason="Right city, right size"', $body);
        $this->assertStringContainsString('title="Why: Right city, right size"', $body);
        // The page itself carries it too, for the cell bar.
        $this->get('/datasets/' . $id)->assertOk()->assertSee('data-reason="Right city, right size"');
    }

    public function test_a_reason_with_markup_and_quotes_is_escaped_in_tooltip_cell_bar_and_stream(): void
    {
        $id = $this->seed(['status' => 'running']);
        $r = $this->addRow($id, 'Dr Chain');
        $evil = '<script>alert(1)</script> "quoted" \'single\'';
        $escaped = '&lt;script&gt;alert(1)&lt;/script&gt; &quot;quoted&quot; &#039;single&#039;';

        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'keep', 'reasons' => [$r => $evil]])->assertOk()->getBody();
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();

        foreach (['mark response' => $body, 'page' => $page] as $where => $html) {
            $this->assertStringNotContainsString('<script>alert(1)', $html, $where);
            $this->assertStringContainsString('title="Why: ' . $escaped . '"', $html, "$where: tooltip");
            $this->assertStringContainsString('data-reason="' . $escaped . '"', $html, "$where: cell bar data");
        }

        // The stream carries the text as JSON data (never HTML); the client writes it with
        // setAttribute / title / textContent only.
        $frames = array_map(fn($f) => json_decode($f, true),
            iterator_to_array(SearchStream::frames($this->svc, $id, 0, -1, null, fn() => '', 1, 0), false));
        $rows = array_merge(...array_map(fn($f) => $f['rows'], array_filter($frames, fn($f) => $f['kind'] === 'rows')));
        $this->assertSame($evil, $rows[0]['reason']);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/js/workbook.js');
        $this->assertDoesNotMatchRegularExpression('/innerHTML\s*[+]?=[^;\n]*reason/i', $js);
    }

    public function test_marking_another_row_waits_for_the_pending_reason_to_be_saved(): void
    {
        // No browser here: the guard that holds the new mark back until the reason POST is done must exist.
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/js/workbook.js');
        $this->assertStringContainsString('whyPost.then(', $js);
        $this->assertStringContainsString('replaying = b;', $js);
    }

    public function test_reason_survives_the_same_mark_and_resets_when_the_mark_changes(): void
    {
        $id = $this->seed(['status' => 'running']);
        $r = $this->addRow($id, 'Dr Chain');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'cut', 'reasons' => [$r => 'A chain']])->assertOk();

        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'cut'])->assertOk();
        $this->assertSame('A chain', $this->reviewReason($r), 'the same mark again keeps the reason');

        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'keep'])->assertOk();
        $this->assertNull($this->reviewReason($r), 'a different mark drops it');

        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'keep', 'reasons' => [$r => 'Fine']])->assertOk();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'clear'])->assertOk();
        $this->assertNull($this->reviewReason($r), 'clearing the mark clears the reason');
    }

    public function test_reason_is_trimmed_capped_and_blank_means_none(): void
    {
        $id = $this->seed(['status' => 'running']);
        $a = $this->addRow($id, 'Dr A');
        $b = $this->addRow($id, 'Dr B');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'keep', 'reasons' => [$a => str_repeat('x', 500), $b => '   ']])->assertOk();
        $this->assertSame(300, mb_strlen((string) $this->reviewReason($a)));
        $this->assertNull($this->reviewReason($b));
    }

    public function test_bulk_mark_shares_one_reason_and_a_per_row_reason_wins(): void
    {
        $id = $this->seed(['status' => 'running']);
        $a = $this->addRow($id, 'Dr A');
        $b = $this->addRow($id, 'Dr B');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'cut', 'reason' => 'Out of area', 'reasons' => [$b => 'Closed']])->assertOk();
        $this->assertSame('Out of area', $this->reviewReason($a));
        $this->assertSame('Closed', $this->reviewReason($b));
    }

    public function test_the_bulk_bar_has_no_reason_box_cut_selected_asks_in_the_picker(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->addRow($id, 'Dr Amal');
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame(1, preg_match('#<form[^>]*id="wb-bulk".*?</form>#s', $body, $form), 'the bulk bar is on the page');
        $this->assertStringContainsString('<input type="checkbox" id="wb-pick-all">', $form[0], 'Select all, the one box in the bar');
        $this->assertStringNotContainsString('<input', str_replace('<input type="checkbox" id="wb-pick-all">', '', $form[0]), "Cut selected asks why in the reason picker (workbook.js), as a row's Cut does");
        $this->assertStringContainsString('id="wb-why"', $body);
    }

    public function test_reasons_reach_the_interpreter_and_a_reason_change_is_reinterpreted(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('no chains'))->pushExtract($this->profile('no chains'));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $chain = $this->addRow($id, 'Dr Chain');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'cut', 'reasons' => [$chain => 'part of a franchise']])->assertOk();

        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);
        $this->assertStringContainsString('part of a franchise', $llm->lastUserMessage());

        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls, 'nothing changed');

        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'cut', 'reasons' => [$chain => 'too far away']])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(2, $llm->calls, 'a new reason is a change');
        $this->assertStringContainsString('too far away', $llm->lastUserMessage());
    }

    // ── Steering ──────────────────────────────────────────────────────────────

    public function test_steer_confirmation_says_next_pass_while_running(): void
    {
        // Operator feedback 2026-11-18 (spec 6.1): the answer says which run uses the note, and "Your notes" shows it waiting.
        $this->useService((new FakeLlm())->pushExtract($this->profile('skip chains'))->pushExtract($this->profile('skip chains')));
        $id = $this->seed(['status' => 'running']);
        $body = $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'skip chains'])->assertOk()->getBody();
        $this->assertStringStartsWith('<span class="msg ok bare" role="status" data-cmp-ok>Saved as a note. It affects which rows are kept, not where the search looks.</span>', trim($body));
        $this->assertMatchesRegularExpression('#<div id="wb-notes" class="notes" hx-swap-oob="true">.*<li class="waiting"><span class="nt" dir="auto">skip chains</span><span class="ns">Waiting for the next run</span></li>#s', $body);
    }

    public function test_steer_confirmation_says_next_run_when_idle(): void
    {
        $this->useService((new FakeLlm())->pushExtract($this->profile('skip chains'))->pushExtract($this->profile('skip chains')));
        $id = $this->seed(['status' => 'done']);
        $body = $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'skip chains'])->assertOk()->getBody();
        $this->assertStringStartsWith('<span class="msg ok bare" role="status" data-cmp-ok>Saved as a note. It affects which rows are kept, not where the search looks.</span>', trim($body));

        // Without JavaScript the form posts and comes back to the search.
        $this->post('/datasets/' . $id . '/steer', ['guidance' => 'skip chains'])->assertRedirect('/datasets/' . $id);
    }

    public function test_steer_saves_guidance_to_the_steering_profile(): void
    {
        // Moved from the retired DatasetFeedbackTest: steering guidance persists a SteeringProfile.
        $llm = (new FakeLlm())->pushExtract($this->profile('prefer direct practice sites'));
        $this->useService($llm);
        $id = $this->seed(['status' => 'running']);

        $this->htmx('/datasets/' . $id . '/steer', ['guidance' => '   '])->assertOk();
        $this->assertNull($this->steering()->find($id), 'empty guidance makes no service call');
        $this->assertCount(0, $llm->calls);

        $body = $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'prefer direct practice sites'])->assertOk()->getBody();
        $this->assertStringStartsWith('<span class="msg ok bare" role="status" data-cmp-ok>Saved as a note. It affects which rows are kept, not where the search looks.</span>', trim($body));
        $this->assertSame('prefer direct practice sites', $this->steering()->find($id)?->guidance);
        $this->assertStringContainsString('BLANKET GUIDANCE: prefer direct practice sites', $llm->lastUserMessage());
    }

    public function test_a_note_rule_on_a_column_the_search_lacks_is_left_out_and_said(): void
    {
        // The leads search 49adfae16af5bead: its note became rules on company_type and company_description, columns it never had.
        $llm = (new FakeLlm())->pushExtract($this->profile('exclude companies that sell scraping APIs',
            [['field' => 'company_type', 'equals' => 'API provider'], ['field' => 'company_description', 'contains' => 'scraping API'], ['field' => 'name', 'contains' => 'Scrape']]));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $body = html_entity_decode(trim(strip_tags($this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Not the companies selling scraping APIs: their buyers.'])->assertOk()->getBody())), ENT_QUOTES);
        $this->assertStringStartsWith("Saved as a note. It affects which rows are kept, not where the search looks. 2 rules of your note name columns this search doesn't have (company_type, company_description), "
            . 'so they were left out. The AI that judges rows still reads your note.', $body);
        $p = $this->steering()->find($id);
        $this->assertSame([['field' => 'name', 'contains' => 'Scrape']], $p?->excludeRules);
        $this->assertCount(2, $p->droppedRules);
        // The person's own words are kept as written, once, in the notes store ("Your notes"), and the judge reads them.
        $this->assertSame(['Not the companies selling scraping APIs: their buyers.'], array_column($this->svc->steeringNotes($id), 'text'));
        $this->assertSame(['Not the companies selling scraping APIs: their buyers.'], \App\Lib\Harvester\Steering\SteeringProfile::forPass($this->steering(), $id)->judgeContext()['notes']);
        $this->assertStringContainsString('COLUMNS (the only fields an exclude or re-extract rule may name; a rule on any other field checks nothing): name, phone', $llm->lastUserMessage());
    }

    /**
     * A search's stored steering as a search saved it before notes were kept, its note only in guidance (made up:
     * test/fixtures/steering/notes-in-guidance.json, the cafes that buy coffee wholesale, not their sellers).
     */
    private function leadsSteering(): \App\Lib\Harvester\Steering\SteeringProfile
    {
        return \App\Lib\Harvester\Steering\SteeringProfile::fromArray(json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/steering/notes-in-guidance.json'), true));
    }

    /** A row the kind check cut at a pass end: the engine's, never the person's. */
    private function engineCut(string $id, string $name): string
    {
        $repo = new FileRowRepository($this->tmpDir . '/rows');
        $row = $this->addRow($id, $name);
        $why = 'another kind of thing: an espresso machine seller, not a cafe';
        $repo->save($repo->find($row)->with(['reviewState' => 'cut', 'reviewReason' => $why, 'notes' => ['relevance' => ['cut' => true, 'reason' => $why]]]));
        return $row;
    }

    public function test_a_steering_learned_from_the_engines_cuts_is_read_again_once_keeping_the_persons_words(): void
    {
        $llm = new FakeLlm();
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $this->engineCut($id, 'Crema Supply Co');
        // The leads search's steering, as stored: its row examples and rules came from the engine's own cuts.
        $stored = $this->leadsSteering();
        $this->assertNotSame([], $stored->negatives);
        $this->steering()->save($id, $stored);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['marks_digest' => 'old'])]);
        $this->svc->startRun($id);
        $this->assertCount(0, $llm->calls, 'no mark of the person: no call');
        $p = $this->steering()->find($id);
        $this->assertSame($stored->guidance, $p->guidance, 'the person\'s note, held only in the guidance, is kept');
        $this->assertSame([], $p->excludeRules);
        $this->assertSame([], $p->negatives);
        $this->assertSame([], $p->positives);
        $this->assertSame('person', $this->svc->getDataset($id)->stats['marks_basis']);
        // Said once, Start over beside it; OK hides it for good.
        $state = (new \App\Lib\Harvester\Service\Workbook($this->svc))->snapshot($id)['state'];
        $this->assertStringContainsString('Start over clears its steering', $state['relearned']['note']);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#id="wb-relearned"[^>]*>.*?action="/datasets/' . $id . '/start-over"#s', $page);
        $this->htmx('/datasets/' . $id . '/notices/dismiss', ['key' => $state['relearned']['key']])->assertOk();
        $this->assertNull((new \App\Lib\Harvester\Service\Workbook($this->svc))->snapshot($id)['state']['relearned']);
        // Read once: the next pass with nothing new asks nothing.
        $this->svc->startRun($id);
        $this->assertCount(0, $llm->calls);
    }

    public function test_relearning_with_the_persons_marks_gives_the_interpreter_their_words_with_them(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('cafes that buy coffee', [['field' => 'name', 'contains' => 'Roastery']]));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $this->engineCut($id, 'Crema Supply Co');
        $stored = $this->leadsSteering();
        $this->steering()->save($id, $stored);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['marks_digest' => 'old'])]);
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$this->addRow($id, 'Ridge Roastery')], 'mark' => 'cut'])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);
        $sent = $llm->lastUserMessage();
        $this->assertStringContainsString('BLANKET GUIDANCE: ' . $stored->guidance, $sent, 'the person\'s words, as the guidance held them');
        $this->assertStringContainsString('Ridge Roastery', $sent);
        $this->assertStringNotContainsString('Crema Supply Co', $sent, 'the engine\'s cut is no mark, and its example is gone from the prior profile');
        $this->assertStringNotContainsString('Beanline Roasters', $sent);
        $this->assertSame([['field' => 'name', 'contains' => 'Roastery']], $this->steering()->find($id)->excludeRules);
    }

    public function test_a_rule_the_marks_reading_writes_on_a_missing_column_is_said(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('x', [['field' => 'company_type', 'equals' => 'chain']]));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$this->addRow($id, 'Dr Chain')], 'mark' => 'cut'])->assertOk();
        $this->svc->startRun($id);
        $this->assertSame([], $this->steering()->find($id)->excludeRules);
        $said = (string) ($this->svc->getDataset($id)->stats['steering_said']['note'] ?? '');
        $this->assertStringContainsString("1 rule of the reading of your marks names a column this search doesn't have (company_type)", $said);
    }

    public function test_with_relation_direction_a_note_reaches_the_next_passs_searches(): void
    {
        putenv('SJ_PARKED_ON=relation_direction');
        try {
            $llm = (new FakeLlm())->pushExtract($this->profile('buyers only'))
                ->pushExtract(['drop' => ['dentists casablanca', 'not in the plan'], 'add' => ['orthodontists casablanca', 'dentists casablanca'], 'why' => 'the note asks for orthodontists']);
            $this->useService($llm);
            $id = $this->seed(['status' => 'done']);
            $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Orthodontists only, not general dentists.'])->assertOk();
            $this->svc->startRun($id);
            $this->assertCount(2, $llm->calls, 'the note is read for the searches once, at the next pass');
            $this->assertStringContainsString('Orthodontists only, not general dentists.', $llm->lastUserMessage());
            $this->assertStringContainsString('"plan_searches": [', $llm->lastUserMessage());
            $this->assertSame(['orthodontists casablanca'], $this->svc->approvedPlan($id)->body['queries'], 'only searches the plan has are dropped, only new ones added');
            $this->assertSame(['orthodontists casablanca'], $this->svc->getDataset($id)->stats['note_searches']['added']);
            $this->svc->startRun($id);
            $this->assertCount(2, $llm->calls, 'the same note is not read again');
        } finally {
            putenv('SJ_PARKED_ON');
        }
    }

    public function test_a_note_never_drops_every_search_and_its_change_is_said_in_activity(): void
    {
        putenv('SJ_PARKED_ON=relation_direction');
        try {
            $llm = (new FakeLlm())->pushExtract($this->profile('x'))
                ->pushExtract(['drop' => ['dentists casablanca'], 'add' => [], 'why' => 'the note rules dentists out']);
            $this->useService($llm);
            $id = $this->seed(['status' => 'done']);
            $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'No dentists.'])->assertOk();
            $run = $this->svc->startRun($id);
            $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries'], 'the plan keeps its one search');
            $said = array_values(array_filter(array_map(static fn($e): string => (string) $e->message, $this->svc->runEvents($run->id)),
                static fn(string $m): bool => str_contains($m, 'Your note')));
            $this->assertSame(['Your note would have stopped every search, so they were all kept.'], $said);
        } finally {
            putenv('SJ_PARKED_ON');
        }
        $this->assertSame("Your note changed the searches: stopped 1 ('dentists casablanca'); added 1 ('orthodontists casablanca').",
            \App\Lib\Harvester\Service\ReviewWorkflow::noteSearchesSaid(['dentists casablanca'], ['orthodontists casablanca'], false, false));
    }

    public function test_with_strategy_approval_a_notes_searches_wait_for_the_person(): void
    {
        putenv('SJ_PARKED_ON=relation_direction,strategy_approval');
        try {
            $llm = (new FakeLlm())->pushExtract($this->profile('x'))
                ->pushExtract(['drop' => ['dentists casablanca'], 'add' => ['orthodontists casablanca'], 'why' => 'the note asks for orthodontists']);
            $this->useService($llm);
            $id = $this->seed(['status' => 'done']);
            $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Orthodontists only.'])->assertOk();
            $this->svc->startRun($id);
            $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries'], 'nothing applied');
            $this->assertSame(["Stop searching: 'dentists casablanca'", "Search also: 'orthodontists casablanca'"], array_column($this->svc->openProposals($id), 'label'));
        } finally {
            putenv('SJ_PARKED_ON');
        }
    }

    public function test_the_proposals_card_answers_through_its_route_and_never_stops_the_last_search(): void
    {
        $this->htmx('/datasets/' . $this->seed(['status' => 'done']) . '/proposals', ['accept' => ['all']])->assertStatus(404);
        putenv('SJ_PARKED_ON=relation_direction,strategy_approval');
        try {
            $llm = (new FakeLlm())->pushExtract($this->profile('x'))
                ->pushExtract(['drop' => ['dentists casablanca'], 'add' => ['orthodontists casablanca'], 'why' => 'the note asks for orthodontists']);
            $this->useService($llm);
            $id = $this->seed(['status' => 'done']);
            $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Orthodontists only.'])->assertOk();
            $this->svc->startRun($id);
            $open = $this->svc->openProposals($id);
            $byLabel = array_column($open, 'id', 'label');
            // The shape the card reads from the workbook state.
            $state = (new \App\Lib\Harvester\Service\Workbook($this->svc))->snapshot($id)['state'];
            $this->assertSame(array_column($open, 'id'), array_column($state['proposals'], 'id'));
            $this->assertSame(['id', 'kind', 'query', 'label', 'why', 'source', 'state', 'at'], array_keys($state['proposals'][0]));
            // Accepting the stop first: the plan keeps its one search.
            $this->htmx('/datasets/' . $id . '/proposals', ['accept' => [$byLabel["Stop searching: 'dentists casablanca'"]]])->assertOk();
            $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
            $this->htmx('/datasets/' . $id . '/proposals', ['accept' => ['all']])->assertOk();
            $this->assertSame(['dentists casablanca', 'orthodontists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
            $this->assertSame([], $this->svc->openProposals($id));
        } finally {
            putenv('SJ_PARKED_ON');
        }
    }

    public function test_the_proposals_card_on_the_page_posts_its_own_forms_to_the_real_route(): void
    {
        // The card in the feed against the engine's route, the switch on: what the page renders is what the route takes.
        // Each item's Apply posts its own id, Apply all posts "all", and the answer's regions take the answered item off
        // the card.
        putenv('SJ_PARKED_ON=relation_direction,strategy_approval');
        try {
            $llm = (new FakeLlm())->pushExtract($this->profile('x'))
                ->pushExtract(['drop' => ['dentists casablanca'], 'add' => ['orthodontists casablanca'], 'why' => 'the note asks for orthodontists']);
            $this->useService($llm);
            $id = $this->seed(['status' => 'done']);
            $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Orthodontists only.'])->assertOk();
            $this->svc->startRun($id);
            $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
            // The engine's proposals are "open" (the card took only pending ones before this test met the real route).
            $this->assertSame(1, preg_match('#<section id="wb-proposals" class="proposals cc-card" data-proposal-card aria-labelledby="wb-proposals-title">(.*?)</section>#s', $page, $card));
            $this->assertStringContainsString('<h3 class="cc-card-t" id="wb-proposals-title">Suggested for run 2</h3>', $card[1]);
            preg_match_all('#<li data-proposal="([0-9a-f]{12})">\s*<span class="pr-t"><span class="pr-l" dir="auto">([^<]+)</span>#', $card[1], $items, PREG_SET_ORDER);
            $labels = array_map(static fn(array $m): string => html_entity_decode($m[2], ENT_QUOTES), $items);
            $this->assertSame(["Stop searching: 'dentists casablanca'", "Search also: 'orthodontists casablanca'"], $labels);
            // The item's Apply form, as the page has it.
            $add = $items[1][1];
            $this->assertMatchesRegularExpression('#<form class="inline" method="post" action="/datasets/' . $id . '/proposals" hx-post="/datasets/' . $id
                . '/proposals" hx-target="\#wb-state" hx-swap="outerHTML"><input type="hidden" name="accept\[\]" value="' . $add . '">#', $card[1]);
            $this->assertStringContainsString('<input type="hidden" name="accept[]" value="all">', $card[1], 'Apply all, with two');
            $answer = $this->htmx('/datasets/' . $id . '/proposals', ['accept' => [$add]])->assertOk()->getBody();
            $this->assertSame(['dentists casablanca', 'orthodontists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
            $this->assertSame(1, preg_match('#<section id="wb-proposals" class="proposals cc-card" data-proposal-card hx-swap-oob="true" aria-labelledby="wb-proposals-title">(.*?)</section>#s', $answer, $after));
            $this->assertStringNotContainsString($add, $after[1], 'the answered item leaves the card');
            $this->assertStringContainsString('data-proposal="' . $items[0][1] . '"', $after[1]);
            $this->assertStringNotContainsString('value="all"', $after[1], 'one left: no Apply all');
        } finally {
            putenv('SJ_PARKED_ON');
        }
    }

    public function test_with_strategy_approval_marks_remove_a_rule_now_and_never_bring_back_one_on_a_missing_column(): void
    {
        putenv('SJ_PARKED_ON=strategy_approval');
        try {
            // The reading no longer calls for "Chain", writes the missing column's rule again, and asks for a new one.
            $llm = (new FakeLlm())->pushExtract($this->profile('x', [['field' => 'company_type', 'equals' => 'chain'], ['field' => 'name', 'contains' => 'Kids']]));
            $this->useService($llm);
            $id = $this->seed(['status' => 'done']);
            $this->steering()->save($id, \App\Lib\Harvester\Steering\SteeringProfile::fromArray(['exclude_rules' => [['field' => 'name', 'contains' => 'Chain'], ['field' => 'company_type', 'equals' => 'chain']]]));
            $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$this->addRow($id, 'Dr Kids')], 'mark' => 'cut'])->assertOk();
            $this->svc->startRun($id);
            $p = $this->steering()->find($id);
            $this->assertSame([], $p->excludeRules, 'the marks removed "Chain"; the missing column\'s rule is not back');
            $this->assertSame(['name'], array_values(array_unique(array_map(static fn(array $o): string => (string) ($o['rule']['field'] ?? ''), $this->svc->openProposals($id)))),
                'only the new rule on a column of the search waits for the person');
        } finally {
            putenv('SJ_PARKED_ON');
        }
    }

    public function test_without_relation_direction_a_note_is_not_read_for_the_searches(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('x'));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Orthodontists only.'])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);
        $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
    }

    public function test_the_engines_own_cuts_are_no_marks_and_make_no_call(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('x'));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $repo = new FileRowRepository($this->tmpDir . '/rows');
        // A row the row-kind check cut at a pass end, and one held over the row limit: the engine's, not the person's.
        $kind = $this->addRow($id, 'Dr Kind');
        $why = 'another kind of thing: website or status message, not dentist';
        $repo->save($repo->find($kind)->with(['reviewState' => 'cut', 'reviewReason' => $why,
            'notes' => ['relevance' => ['class' => 'out', 'cut' => true, 'code' => 'other_kind', 'reason' => $why]]]));
        $held = $this->addRow($id, 'Dr Held');
        $repo->save($repo->find($held)->with(['reviewState' => 'cut', 'reviewReason' => \App\Lib\Harvester\Service\RelevanceCuts::HELD,
            'notes' => [\App\Lib\Harvester\Service\RelevanceCuts::HELD_NOTE => ['cut' => true]]]));
        $this->svc->startRun($id);
        $this->assertCount(0, $llm->calls, 'the engine\'s own cuts teach the steering nothing');

        // The person cutting the same row with a reason of their own is a mark: read at the next pass, alone.
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$kind], 'mark' => 'cut', 'codes' => [$kind => 'wrong_entity']])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);
        $this->assertStringContainsString('Dr Kind', $llm->lastUserMessage());
        $this->assertStringNotContainsString('Dr Held', $llm->lastUserMessage());
    }

    public function test_steer_without_an_llm_says_steering_needs_one_not_try_again(): void
    {
        $id = $this->seed(['status' => 'running']);   // the default service has no LLM

        $body = $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'skip chains'])->assertOk()->getBody();

        // A retry can't help: say what is missing (self-hosted: the person's own AI settings).
        $this->assertSame('Steering needs an AI model. Check the LLM settings in Settings.', trim(strip_tags($body)));
        $this->assertStringContainsString('class="msg err bare" role="alert"', $body);
        $this->assertStringContainsString('SJ steer failed for ' . $id, (string) @file_get_contents($this->errorLog));
        $this->post('/datasets/' . $id . '/steer', ['guidance' => 'skip chains'])->assertRedirect('/datasets/' . $id . '?err=steer_unavailable');
        $this->get('/datasets/' . $id . '?err=steer_unavailable')->assertSee('Steering needs an AI model.');
    }

    public function test_steer_says_it_could_not_save_when_the_interpreter_fails(): void
    {
        $this->useService($this->failingLlm());
        $id = $this->seed(['status' => 'done']);

        $body = $this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'skip chains'])->assertOk()->getBody();

        $this->assertSame("Couldn't save that. Try again.", trim(strip_tags($body)));
        $this->assertStringContainsString('class="msg err bare" role="alert"', $body);
        $this->assertNull($this->steering()->find($id));
        $this->assertStringContainsString('provider down', (string) @file_get_contents($this->errorLog));
    }

    public function test_marks_make_no_llm_call_and_the_next_pass_interprets_them_once(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('no chains', [['field' => 'name', 'contains' => 'Chain']]));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $chain = $this->addRow($id, 'Dr Chain');
        $good = $this->addRow($id, 'Dr Good');
        $undo = $this->addRow($id, 'Dr Undo');

        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain, $undo], 'mark' => 'cut'])->assertOk();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$good], 'mark' => 'keep'])->assertOk();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$undo], 'mark' => 'clear'])->assertOk();
        $this->assertCount(0, $llm->calls, 'marks are saved with no LLM call');
        $this->assertSame('cut', $this->reviewState($chain));
        $this->assertNull($this->steering()->find($id));

        // The next pass boundary interprets the current marks, once.
        $run = $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);
        $sent = $llm->lastUserMessage();
        $this->assertStringContainsString('Dr Chain', $sent);
        $this->assertStringContainsString('Dr Good', $sent);
        $this->assertStringNotContainsString('Dr Undo', $sent, 'a cleared mark is not sent');
        $this->assertSame([['field' => 'name', 'contains' => 'Chain']], $this->steering()->find($id)?->excludeRules);
        $this->assertNotSame('', (string) ($this->svc->getDataset($id)->stats['marks_digest'] ?? ''));

        // Nothing changed since: the next pass makes no call.
        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);

        // A changed mark is interpreted at the pass after it.
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$good], 'mark' => 'clear'])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(2, $llm->calls);
    }

    public function test_a_marks_reason_code_reaches_the_steering_and_a_new_code_is_interpreted_again(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('x'))->pushExtract($this->profile('y'));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $far = $this->addRow($id, 'Dr Far');

        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$far], 'mark' => 'cut', 'codes' => [$far => 'outside_area']])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(1, $llm->calls);
        $this->assertStringContainsString('"reason":"Outside the area"', $llm->lastUserMessage());

        // Only the code changed: the steering hears it at the next pass.
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$far], 'mark' => 'cut', 'codes' => [$far => 'duplicate']])->assertOk();
        $this->svc->startRun($id);
        $this->assertCount(2, $llm->calls);
        $this->assertStringContainsString('"reason":"Duplicate"', $llm->lastUserMessage());
    }

    public function test_interpreter_failure_does_not_block_the_pass(): void
    {
        $this->useService($this->failingLlm());
        $id = $this->seed(['status' => 'done']);
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$this->addRow($id, 'Dr Chain')], 'mark' => 'cut'])->assertOk();

        $run = $this->svc->startRun($id);

        $this->assertSame([$run->id], $this->dispatcher->dispatched, 'the pass still starts');
        $this->assertArrayNotHasKey('marks_digest', $this->svc->getDataset($id)->stats, 'not recorded, so the next pass tries again');
        $this->assertStringContainsString('SJ marks interpretation failed for ' . $id, (string) @file_get_contents($this->errorLog));
    }

    public function test_marks_are_not_interpreted_once_the_llm_budget_is_spent(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->profile('x'));
        $this->useService($llm);
        $id = $this->seed(['status' => 'done']);
        $this->svc->updateDataset($id, ['budget' => ['llm_budget_monthly_usd' => 1]]);
        (new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost'))->record(
            new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $id, 'r0', 'LLM', 'extract', 1500.0, date('Y-m-d\TH:i:s\Z')));
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$this->addRow($id, 'Dr Chain')], 'mark' => 'cut'])->assertOk();

        $run = $this->svc->startRun($id);

        $this->assertCount(0, $llm->calls);
        $this->assertArrayNotHasKey('marks_digest', $this->svc->getDataset($id)->stats);
    }

    public function test_a_completed_pass_keeps_the_interpreted_marks(): void
    {
        // Passes run to completion here (inline executor), so finalize and stats refresh happen.
        $llm = (new FakeLlm())->pushExtract($this->profile('a'))->pushExtract($this->profile('b'));
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onRow(['name' => 'Dr New ' . bin2hex(random_bytes(3)), 'phone' => '1'], ['host' => 'n.ma', 'url' => 'https://n.ma/']);
                return ['credits' => 0.0];
            }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $llm, $exec, false, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
        $id = $this->seed();
        $row = $this->addRow($id, 'Dr Chain');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$row], 'mark' => 'cut'])->assertOk();

        $this->assertSame(RunStatus::Complete, $this->svc->startRun($id)->status);
        $this->assertSame(1, $this->interpreterCalls($llm));

        // Unchanged marks: the next completed pass makes no interpreter call.
        $this->assertSame(RunStatus::Complete, $this->svc->startRun($id)->status);
        $this->assertSame(1, $this->interpreterCalls($llm));

        // A changed mark: exactly one more.
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$row], 'mark' => 'keep'])->assertOk();
        $this->svc->startRun($id);
        $this->svc->startRun($id);
        $this->assertSame(2, $this->interpreterCalls($llm));
    }

    /** FeedbackInterpreter calls only (the cycle reviewer shares the fake LLM). */
    private function interpreterCalls(FakeLlm $llm): int
    {
        return count(array_filter($llm->calls, static fn(array $c): bool =>
            str_contains((string) ($c['messages'][0]['content'] ?? ''), 'You convert user feedback')));
    }

    private function useService(\App\Lib\Harvester\Llm\Llm $llm): void
    {
        $this->svc = $this->service($llm);
        RunServiceProvider::set($this->svc);
    }

    private function steering(): FileSteeringProfileRepository
    {
        return new FileSteeringProfileRepository($this->tmpDir . '/steering');
    }

    private function profile(string $guidance, array $exclude = []): array
    {
        return ['guidance' => $guidance, 'exclude_rules' => $exclude, 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
    }

    private function failingLlm(): \App\Lib\Harvester\Llm\Llm
    {
        return new class implements \App\Lib\Harvester\Llm\Llm {
            public function complete(array $messages, array $opts = []): string { throw new \RuntimeException('provider down'); }
            public function extract(array $schema, array $messages, array $opts = []): array { throw new \RuntimeException('provider down'); }
        };
    }

    public function test_reviewer_line_renders_with_why_link(): void
    {
        $id = $this->seed(['status' => 'done']);
        (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run('run1', $id, 'pv', 1, RunStatus::Complete,
            gmdate('Y-m-d\TH:i:s\Z'), gmdate('Y-m-d\TH:i:s\Z'), ['review' => [
                'insights' => ['Most new rows came from dabadoc. Google Maps added little.', 'Second insight.'],
                'suggested_queries' => [], 'suggested_seeds' => [], 'notes' => '',
            ]], null));

        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();

        // The reviewer's suggestion: a ScourJet message in the command center's feed after the run it reviewed (spec 6.4),
        // its first sentence; "Use this as a change" puts it in the prompt, "Why?" opens Activity.
        $this->assertMatchesRegularExpression('#<div class="cc-said cc-review"><span class="cc-who">ScourJet</span>\s*<div class="cc-bubble"><p dir="auto"><span class="cc-k">After run 1:</span> Most new rows came from dabadoc\.</p>\s*'
            . '<p class="cc-links"><button class="textbtn" type="button" data-cc-fill="Most new rows came from dabadoc\.">Use this as a change</button><a href="\#details=activity" data-details="activity">Why\?</a></p>#', $body);
        $this->assertStringNotContainsString('Second insight', $body);
        $this->assertLessThan(strpos($body, 'cc-review'), strpos($body, 'id="cc-run-run1"'), 'after the run it reviewed');
    }

    public function test_the_prompt_takes_a_change_and_names_no_kind_of_business(): void
    {
        // Spec 6.4: the Steer box and the composer are retired; the command center's prompt takes a change in words.
        $id = $this->seed(['status' => 'running']);
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();

        $this->assertStringNotContainsString('id="wb-steer-btn"', $body);
        $this->assertStringNotContainsString('id="wb-steer"', $body);
        $this->assertMatchesRegularExpression('#<form class="cc-form" id="cmp-form" method="post" action="/datasets/' . $id . '/assist" hx-post="/datasets/' . $id . '/assist" hx-target="\#cc-feed" hx-swap="beforeend" data-composer>.*<textarea id="cmp-text" name="text" rows="2" maxlength="2000"#s', $body);
        $this->assertStringContainsString('placeholder="Steer the search in your words"', $body);
        $this->assertStringContainsString('<p class="cc-hint" id="cmp-hint">Buttons are free. A change uses AI.</p>', $body);
        // No ideas that name a kind of business.
        $this->assertStringNotContainsString('franchises', $body);
    }

    public function test_empty_steer_submit_renders_the_error_style(): void
    {
        $id = $this->seed(['status' => 'running']);
        $body = $this->htmx('/datasets/' . $id . '/steer', ['guidance' => '  '])->assertOk()->getBody();
        $this->assertStringContainsString('class="msg err bare" role="alert">Write what to change first.<', $body);
    }

    public function test_workbook_error_notice_carries_the_error_class(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->get('/datasets/' . $id . '?err=steer')->assertOk()->assertSee('<p class="msg err" role="alert" tabindex="-1" data-focus-on-load>');
    }

    public function test_no_reviewer_line_without_a_review(): void
    {
        $id = $this->seed(['status' => 'running']);
        $this->get('/datasets/' . $id)->assertOk()->assertDontSee('class="reviewer"');
    }

    // ── The rules the self-check adjusted after run 1 (AdjustedRulesPageTest has the whole story) ──

    /** A search whose self-check after its first run added a search (as SelfCheck records it), run 1 not stored. */
    private function adjusted(): string
    {
        $id = $this->seed(['status' => 'running']);
        $plan = $this->svc->approvedPlan($id);
        $this->svc->editPlan($plan->id, ['queries' => ['dentists casablanca', 'clinic websites casablanca']]);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => $d->stats + ['self_check' => [
            'search_id' => $d->search['id'], 'pass' => 1, 'note' => 'Adjusted after pass 1: added 1 search (clinic websites casablanca).',
            'adjustments' => [['kind' => 'add_queries', 'queries' => ['clinic websites casablanca'], 'why' => 'website is weak']], 'undone' => false,
        ]]]);
        return $id;
    }

    public function test_the_adjustments_ask_for_nothing_on_the_page(): void
    {
        $id = $this->adjusted();
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringNotContainsString('id="wb-adjusted"', $body, 'no notice with Undo and OK');
        $this->assertStringNotContainsString('Adjusted after', $body);
        $this->assertStringNotContainsString('name="key" value="adjusted:', $body);
    }

    public function test_undo_takes_the_adjustments_back_and_says_so(): void
    {
        $id = $this->adjusted();
        $body = $this->htmx('/datasets/' . $id . '/adjustments/undo')->assertOk()->getBody();
        $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
        $this->assertTrue($this->svc->getDataset($id)->stats['self_check']['undone']);
        $this->assertStringContainsString('Undone: the search runs as planned from the next run.', $body, 'on the plan card it was pressed on');
        $this->assertStringNotContainsString('/adjustments/undo', $body);
    }

    public function test_no_steer_note_without_adjustments(): void
    {
        $id = $this->seed(['status' => 'running']);
        $this->get('/datasets/' . $id)->assertOk()->assertDontSee('Adjusted after pass')->assertDontSee('Rules adjusted');
    }
}
