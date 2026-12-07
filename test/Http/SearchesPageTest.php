<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

class SearchesPageTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    public function test_empty_state(): void
    {
        $this->get('/searches')->assertOk()->assertSee('No searches yet');
    }

    public function test_posted_columns_become_the_new_searchs_first_columns(): void
    {
        $this->post('/searches', ['prompt' => 'Coworking spaces in Lisbon', 'columns' => ['Space', '  Daily price ', 'space', '', str_repeat('x', 200)]])
            ->assertRedirect();

        $ds = $this->svc->datasets(WorkspaceContext::default())[0];
        $this->assertSame(['Space', 'Daily price', str_repeat('x', 80)], array_column($ds->schema, 'name'));
    }

    public function test_searches_filters_by_query(): void
    {
        $w = WorkspaceContext::default();
        $this->svc->createFromPrompt($w, 'Dentists in Casablanca');
        $this->svc->createFromPrompt($w, 'Argan oil brands');

        $this->get('/searches')->assertOk()->assertSee('Dentists in Casablanca')->assertSee('Argan oil brands');
        $this->get('/searches?q=argan')->assertOk()->assertSee('Argan oil brands')->assertDontSee('Dentists in Casablanca');
        $this->get('/searches?q=zzz')->assertOk()->assertSee('No searches match');
    }

    public function test_searches_shows_schedule_as_metadata_beside_state(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'OLED TV prices');
        $this->svc->updateDataset($ds->id, ['schedule' => ['enabled' => true, 'frequency' => 'weekly', 'time' => '09:00']]);

        $body = $this->get('/searches')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<span class="st[^"]*">[^<]+</span><span class="meta">Weekly · next Mon</span>#', $body);
    }

    public function test_unscheduled_search_has_no_schedule_metadata(): void
    {
        $this->svc->createFromPrompt(WorkspaceContext::default(), 'Plain search');
        $this->get('/searches')->assertOk()->assertDontSee('class="meta"');
    }

    public function test_row_has_name_then_pill_and_aligned_figure_columns(): void
    {
        $this->svc->createFromPrompt(WorkspaceContext::default(), 'Column layout search');
        $body = $this->get('/searches')->assertOk()->getBody();
        $this->assertStringContainsString('class="num n col-rows"', $body);
        $this->assertStringContainsString('class="num col-when', $body);
        $this->assertLessThan(strpos($body, 'col-rows'), strpos($body, 'class="st'));
        // What it spent goes under its name and state, in its page's words (a phrase, not a figure to align).
        $this->assertStringContainsString('<small class="t-spend" data-search-spend>Nothing spent yet</small>', $body);
        $this->assertLessThan(strpos($body, 'col-rows'), strpos($body, 't-spend'));
    }

    public function test_row_menu_posts_to_search_and_delete_routes(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Menu search');
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $this->get('/searches')->assertOk()
             ->assertSee('action="/datasets/' . $ds->id . '/search/pause"')
             ->assertSee('action="/datasets/' . $ds->id . '/search/stop"')
             ->assertSee('action="/datasets/' . $ds->id . '/delete"')
             ->assertSee('href="/datasets/' . $ds->id . '"');
    }

    public function test_planning_row_shows_its_step_and_polls_itself(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Planning search');
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with([
            'status' => 'planning', 'planner' => ['token' => 't', 'pid' => 1, 'at' => time(), 'stage' => 'choosing_sources', 'stage_at' => time()],
        ])->toArray()]);

        $body = $this->get('/searches')->assertOk()->assertSee('Choosing where to look')->getBody();
        $this->assertStringContainsString('hx-get="/searches/' . $ds->id . '/row"', $body);
        $this->assertStringContainsString('hx-trigger="every 5s"', $body);
        $this->assertStringContainsString('hx-swap="outerHTML"', $body);
        $this->assertStringContainsString('aria-label="Step 2 of 4: Choosing where to look"', $body);
    }

    public function test_only_active_rows_poll(): void
    {
        $run = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Running one');
        $this->svc->updateDataset($run->id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $done = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Done one');
        $this->svc->updateDataset($done->id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);

        $body = $this->get('/searches')->assertOk()->getBody();
        $this->assertStringContainsString('hx-get="/searches/' . $run->id . '/row"', $body);
        $this->assertStringNotContainsString('hx-get="/searches/' . $done->id . '/row"', $body);
        $this->assertSame(1, substr_count($body, 'hx-trigger="every 5s"'));
    }

    public function test_row_endpoint_returns_one_row_and_stops_polling_when_terminal(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Finishing search');
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $this->get('/searches/' . $ds->id . '/row')->assertOk()->assertSee('data-search-id="' . $ds->id . '"')->assertSee('hx-trigger="every 5s"');

        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);
        $body = $this->get('/searches/' . $ds->id . '/row')->assertOk()->assertSee('Done')->getBody();
        $this->assertStringNotContainsString('hx-get', $body);
        $this->assertStringNotContainsString('<html', $body);
    }

    public function test_an_active_row_holds_its_poll_while_its_menu_is_open(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Menu search');
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $menuId = 'menu-' . preg_replace('/[^a-z0-9]/i', '', $ds->id);

        $body = $this->get('/searches/' . $ds->id . '/row')->assertOk()->getBody();

        // No trigger filter: htmx would eval it, and the page's CSP refuses eval (the row never refreshed).
        $this->assertStringContainsString('hx-trigger="every 5s" data-poll-unless-open="#' . $menuId . '"', $body);
        $this->assertStringNotContainsString('hx-trigger="every 5s [', $body);
    }

    public function test_a_deleted_searchs_row_stops_polling_and_leaves_the_list(): void
    {
        // 286 is the status htmx reads as "stop polling"; the empty body replaces the row with nothing.
        $this->get('/searches/gone1234/row')->assertStatus(286)->assertBodyEmpty();
    }

    public function test_home_recent_row_shows_the_planning_step(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Home planning');
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->toArray()]);
        $this->get('/')->assertOk()->assertSee('Reading your request');
    }

    public function test_legacy_dataset_without_search_lists_as_done(): void
    {
        $legacy = new Dataset('legacy1', 'default', 'Old dentists', 'dentists-lisbon', 'Old', [], [], [], [], [], [],
            DatasetStatus::Complete, ['rows' => 37, 'avgQuality' => 0, 'credits' => 120]);
        (new \App\Lib\Harvester\Repository\File\FileDatasetRepository($this->tmpDir . '/datasets'))->save($legacy);

        $this->get('/searches')->assertOk()->assertSee('Old dentists')->assertSee('Done')->assertSee('37 rows');
        $this->get('/')->assertOk()->assertSee('Old dentists');
    }

    public function test_corrupt_dataset_file_does_not_break_listings(): void
    {
        $this->svc->createFromPrompt(WorkspaceContext::default(), 'Healthy search');
        file_put_contents($this->tmpDir . '/datasets/broken.json', '{"id": "broken", "work');

        $logged = ini_set('error_log', '/dev/null');
        try {
            $this->get('/searches')->assertOk()->assertSee('Healthy search');
            $this->get('/')->assertOk()->assertSee('Healthy search');
            $this->get('/searches/palette.json')->assertOk()->assertSee('Healthy search');
        } finally {
            ini_set('error_log', (string) $logged);
        }
    }

    public function test_malformed_search_state_lists_as_stopped(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Odd search');
        $this->svc->updateDataset($ds->id, ['search' => ['id' => 'x', 'status' => 'bogus']]);
        $this->svc->createFromPrompt(WorkspaceContext::default(), 'Fine search');

        $logged = ini_set('error_log', '/dev/null');
        try {
            $this->get('/searches')->assertOk()->assertSee('Odd search')->assertSee('Fine search')->assertSee('Stopped');
            $this->get('/searches/palette.json')->assertOk()->assertSee('Odd search');
        } finally {
            ini_set('error_log', (string) $logged);
        }
    }

    public function test_row_count_is_the_datasets_visible_rows_like_the_workbook(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Counted search');
        // This search's own tally says 9 (it counts per run and includes rows cut later) …
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done', 'rows' => 9])->toArray()]);
        // … but the dataset holds 3 rows from earlier runs too, one of them cut.
        $repo = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmpDir . '/rows');
        foreach (['a' => 'pending', 'b' => 'kept', 'c' => 'cut'] as $n => $st) {
            $repo->save(new \App\Lib\Harvester\Domain\DatasetRow('r' . $n, $ds->id, 1, ['name' => $n], [], [], 50, $st, null, $n));
        }

        $this->get('/searches')->assertOk()->assertSee('2 rows')->assertDontSee('9 rows');
        $data = json_decode($this->get('/searches/palette.json')->getBody(), true);
        $this->assertSame(2, $data[0]['rows']);
    }

    public function test_palette_json_lists_searches(): void
    {
        $this->svc->createFromPrompt(WorkspaceContext::default(), 'Dentists in Casablanca');
        $res = $this->get('/searches/palette.json')->assertOk();
        $data = json_decode($res->getBody(), true);
        $this->assertCount(1, $data);
        $this->assertSame(['id', 'name', 'state', 'rows'], array_keys($data[0]));
        $this->assertSame('Dentists in Casablanca', $data[0]['name']);
        $this->assertSame(0, $data[0]['rows']);
        $this->assertContains($data[0]['state'], ['Planning', 'Running', 'Stopped', 'Done']);
    }

    public function test_grid_escapes_html_and_keeps_utf8(): void
    {
        $name = '<script>x</script> الدار البيضاء';
        $this->svc->createFromPrompt(WorkspaceContext::default(), $name);

        $body = $this->get('/searches')->assertOk()->getBody();
        $this->assertStringNotContainsString('<script>x</script>', $body);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt; الدار البيضاء', $body);

        $json = $this->get('/searches/palette.json')->assertOk()->getBody();
        $this->assertStringContainsString('الدار البيضاء', $json);
        $this->assertSame($name, json_decode($json, true)[0]['name']);
    }

    public function test_list_reaps_a_stale_running_run(): void
    {
        $legacy = new Dataset('stalerun', 'default', 'Stuck run', 'dentists-lisbon', 'x', [], [], [], [], [], [],
            DatasetStatus::Running, ['rows' => 3, 'avgQuality' => 0, 'credits' => 0]);
        (new \App\Lib\Harvester\Repository\File\FileDatasetRepository($this->tmpDir . '/datasets'))->save($legacy);
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs'))->save(
            new Run('r1', 'stalerun', 'p1', 1, RunStatus::Running, gmdate('c', time() - 7200), null, [], null));

        $body = $this->get('/searches')->assertOk()->assertSee('Stuck run')->getBody();
        $this->assertStringNotContainsString('>Running</span>', $body, 'its pill is no longer Running');
        $this->assertStringContainsString('Running <span class="n">0</span>', $body, 'nor is it counted among the running');
    }

    public function test_list_reaps_a_stale_planning_search(): void
    {
        $ds = $this->svc->createFromPrompt(WorkspaceContext::default(), 'Stuck planning');
        $stale = SearchState::fresh([])->with(['planner' => ['token' => 'dead', 'pid' => 123, 'at' => time() - RunService::PLANNING_STALE_SEC - 1]]);
        $this->svc->updateDataset($ds->id, ['search' => $stale->toArray()]);

        $body = $this->get('/searches')->assertOk()->assertSee('Stuck planning')->getBody();
        $this->assertStringNotContainsString('Planning</span>', $body);
        $this->assertStringContainsString('Stopped', $body);
        $this->assertSame('Stopped', json_decode($this->get('/searches/palette.json')->getBody(), true)[0]['state']);
    }

    /** The spend a list row says ([data-search-spend]) of the search $id in $html; null without one. */
    private static function listed(string $html, string $id): ?string
    {
        if (!preg_match('#data-search-id="' . preg_quote($id, '#') . '".*?<small class="t-spend" data-search-spend>([^<]*)</small>#s', $html, $m)) { return null; }
        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** What Home's list says a search spent: its figure, then its second line (a hosted search's dollars, AI). */
    private static function homeListed(string $html, string $id): ?string
    {
        if (!preg_match('#data-search-id="' . preg_quote($id, '#') . '".*?<span class="sx-spent" data-search-spend>(.*?)</span>\s*<span class="sx-when">#s', $html, $m)) { return null; }
        return html_entity_decode(strip_tags($m[1]), ENT_QUOTES);
    }

    /** What the search's page says it spent, under the command center's top line. */
    private function header(string $id): string
    {
        preg_match('#<p class="cc-spend-now">([^<]*)</p>#', $this->get('/datasets/' . $id)->assertOk()->getBody(), $m);
        return html_entity_decode($m[1] ?? '', ENT_QUOTES);
    }

    /**
     * Every list of searches says each search's spend in its page's words (the one spend truth, SpendSummary), a running
     * search's "so far" from its live pass: the Searches page, a row's own refresh while it runs, and Home (checkpoint A,
     * walkthrough must-fix 1: the list said 570 credits where the page said 770 credits and $0.64 of AI so far).
     */
    public function test_every_list_says_each_searchs_spend_in_its_pages_words(): void
    {
        $done = \App\Test\Support\SearchStates::done($this->svc, $this->tmpDir);
        $running = \App\Test\Support\SearchStates::running($this->svc, $this->tmpDir);
        $planning = \App\Test\Support\SearchStates::planning($this->svc, $this->tmpDir, ['planningAi' => 0.02]);   // a re-plan going on
        // Run 1: 120 page credits, $0.04 of AI and the $0.05 of planning charged with it; run 2 so far 15 credits and $0.03.
        $want = [$done => 'Spent 300 credits and $0.12 of AI', $running => 'Spent 135 credits and $0.12 of AI so far',
            $planning => 'Spent $0.02 of AI on planning'];
        // Home says it in its column, "spent", in two lines: the figure, then the AI (mocks of 2026-12-07).
        $short = [$done => '300 credits, $0.12 of AI', $running => '135 credits so far, $0.12 of AI', $planning => '$0.02 of AI on planning'];
        foreach ($want as $id => $words) { $this->assertSame($words, $this->header($id), 'the page'); }

        $searches = $this->get('/searches')->assertOk()->getBody();
        $home = $this->get('/')->assertOk()->getBody();
        foreach ($want as $id => $words) {
            $this->assertSame($words, self::listed($searches, $id), 'Searches');
            $this->assertSame($short[$id], self::homeListed($home, $id), 'Home');
            $this->assertSame($words, self::listed($this->get('/searches/' . $id . '/row')->assertOk()->getBody(), $id), 'a row\'s own refresh');
            $this->assertSame($short[$id], self::homeListed($this->get('/searches/' . $id . '/row?on=home')->assertOk()->getBody(), $id), 'a Home row\'s own refresh');
        }
        $this->assertStringNotContainsString('col-credits', $searches, 'no second figure: the search state\'s page credits are gone');
    }

    /** A search whose spend can't be read is still listed, its spend unsaid and the reason logged (before, the list read no spend). */
    public function test_a_search_whose_spend_cant_be_read_is_still_listed(): void
    {
        $id = \App\Test\Support\SearchStates::done($this->svc, $this->tmpDir);
        $broken = new class implements \App\Lib\Harvester\Service\Spend\CostLines {
            public function lines(string $datasetId): array { throw new \RuntimeException('cost ledger unreadable'); }
            public function writeMark(string $datasetId, string $exceptRun = ''): ?string { return 'mark'; }
        };
        $held = new class implements \App\Lib\Harvester\Service\Spend\HeldDebits { public function held(): array { return []; } };
        $spend = new \App\Lib\Harvester\Service\Spend\DatasetSpend($this->svc, new \App\Lib\Harvester\Service\Spend\SpendLedger($broken, $held),
            new \App\Lib\Harvester\Service\Spend\SpendPricing(false, null));
        $log = $this->tmpDir . '/error.log';
        $previous = ini_set('error_log', $log);
        try {
            $rows = (new \App\Lib\Harvester\Service\SearchListing($this->svc, $spend))->all(WorkspaceContext::default());
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }
        $this->assertSame([[$id, '']], array_map(static fn(array $r): array => [$r['id'], $r['spend']], $rows));
        $this->assertStringContainsString('SJ search listing: the spend of ' . $id . ' cannot be read: RuntimeException: cost ledger unreadable', (string) @file_get_contents($log));
    }

    /** Home lists its six latest searches, each with what it spent (read for those six only: SearchListingSpendTest). */
    public function test_home_lists_six_searches_with_their_spend(): void
    {
        for ($i = 0; $i < 7; $i++) { \App\Test\Support\SearchStates::zero($this->svc, $this->tmpDir); }
        $home = $this->get('/')->assertOk()->getBody();
        $this->assertSame(\App\Controllers\HomeController::RECENT, substr_count($home, '<span class="sx-spent" data-search-spend>40 credits</span>'));
        $this->assertSame(7, substr_count($this->get('/searches')->assertOk()->getBody(), '<small class="t-spend" data-search-spend>Spent 40 credits</small>'), 'Searches: every one');
    }
}
