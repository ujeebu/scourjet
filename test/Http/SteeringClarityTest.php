<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileRunEventRepository, FileRunRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Lib\Harvester\Steering\SteeringNotes;

/**
 * Operator feedback 2026-11-18 (spec 6.1), as the server renders it: the workbook names the run on screen ("Run 3"
 * beside the state); a saved note shows at once in "Your notes" with its status, which turns to "Used in run N";
 * Find more and the plan-ready card name the notes the next run uses; the Log groups its lines by run and the Runs
 * tab numbers each run as the toolbar does; and no user-facing text anywhere says "pass" (the engine's word).
 */
class SteeringClarityTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;   // a saved note's words follow the parked switches (SearchCopy::noteSaved): as committed here

    private RunService $svc;
    private FakeLlm $llm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $this->llm = new FakeLlm();
        // Passes are dispatched (recorded), never executed, so a started pass stays queued.
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $this->llm, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function seed(?array $search = null): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string'],
        ]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        if ($search !== null) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        }
        return $ds->id;
    }

    private function searchId(string $id): string
    {
        return (string) ($this->svc->getDataset($id)->search['id'] ?? '');
    }

    private function addRun(string $dsId, int $cycle, ?string $searchId, RunStatus $status = RunStatus::Complete): Run
    {
        $live = in_array($status, [RunStatus::Running, RunStatus::Queued], true);
        // A live run started a moment ago (an older one with no worker is reaped as dead when the page opens).
        $run = new Run(bin2hex(random_bytes(8)), $dsId, 'plan', $cycle, $status, $live ? gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() - 5) : sprintf('2026-11-%02dT10:00:00Z', $cycle),
            $live ? null : sprintf('2026-11-%02dT10:04:00Z', $cycle), $searchId !== null ? ['search_id' => $searchId] : [], null);
        (new FileRunRepository($this->tmpDir . '/runs'))->save($run);
        return $run;
    }

    private function addRow(string $dsId, string $name): void
    {
        $id = RunService::newRowId();
        (new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmpDir . '/rows'))->save(new \App\Lib\Harvester\Domain\DatasetRow(
            $id, $dsId, 1, ['name' => $name, 'phone' => '+212522000001'], ['host' => 'clinic.example', 'url' => 'https://clinic.example/'], [], 80, 'pending', null, $id));
    }

    private function addEvent(string $runId, int $seq, string $message, string $type = 'progress', RunStage $stage = RunStage::Discover): void
    {
        (new FileRunEventRepository($this->tmpDir . '/events'))->append(new RunEvent(
            bin2hex(random_bytes(8)), $runId, $seq, sprintf('2026-11-18T10:%02d:00Z', $seq), $stage, $type, $message, 0.0, []));
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $method === 'GET' ? $this->get($path) : $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function note(string $id, string $text): void
    {
        $this->llm->pushExtract(['guidance' => $text, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $this->htmx('POST', '/datasets/' . $id . '/steer', ['guidance' => $text])->assertOk();
    }

    /** What the toolbar says: the run on screen and the pill. */
    private function toolbar(string $html): string
    {
        $this->assertSame(1, preg_match('#<div id="wb-state"[^>]*>\s*(.*?)<span class="state">#s', $html, $m), 'the status line');
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($m[1])));
    }

    // ── 1. The run number ────────────────────────────────────────────────────

    public function test_the_toolbar_names_the_run_on_screen_through_a_searchs_life(): void
    {
        // Planning the first run: no run yet, the one it plans is run 1.
        $id = $this->seed(['status' => 'planning']);
        $this->assertSame('Run 1 Planning', $this->toolbar($this->get('/datasets/' . $id)->assertOk()->getBody()));

        // Run 2 running (its cycle), after run 1.
        $id = $this->seed(['status' => 'running', 'passes' => 1]);
        $sid = $this->searchId($id);
        $this->addRun($id, 1, $sid);
        $this->addRun($id, 2, $sid, RunStatus::Running);
        $this->assertSame('Run 2 Running', $this->toolbar($this->get('/datasets/' . $id)->assertOk()->getBody()));

        // Done after 3 runs; a Find more's runs go on counting (4, not 1 again): its plan-ready card waits for run 4.
        $id = $this->seed(['status' => 'done', 'passes' => 2]);
        $this->addRun($id, 1, 'an-earlier-start');
        $this->addRun($id, 2, $this->searchId($id));
        $this->addRun($id, 3, $this->searchId($id));
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame('Run 3 Done', $this->toolbar($page));
        $this->assertStringContainsString('id="wb-run">Run 3</span>', $page);

        $this->svc->updateDataset($id, ['search' => SearchState::fresh([])->with(['status' => 'waiting',
            'pending' => ['review' => true, 'step' => 'Find more', 'est_credits' => 120.0, 'est_seconds' => 300]])->toArray()]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame('Run 4 Plan ready', $this->toolbar($page));
        $this->assertStringContainsString('Run 4 is expected to take <b class="n">about 120 credits, AI cost not estimated</b>', $page, 'the plan-ready line names the run it starts');

        // Waiting for the OK to start the next run: the strip names it.
        $this->svc->updateDataset($id, ['search' => SearchState::fresh([])->with(['status' => 'waiting', 'passes' => 2,
            'pending' => ['step' => 'Pass 3', 'est_credits' => 400.0, 'est_seconds' => 600, 'crosses' => 'credits']])->toArray()]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame('Run 4 Needs you', $this->toolbar($page));
        $this->assertStringContainsString('<b>Waiting for your OK to start run 4</b>', $page);

        // Cancelled before its first run: no run to name.
        $id = $this->seed(['status' => 'done', 'stopReason' => 'stopped_by_user']);
        $this->assertSame('Done', $this->toolbar($this->get('/datasets/' . $id)->assertOk()->getBody()));
    }

    public function test_the_log_groups_its_lines_by_run_and_the_runs_tab_numbers_runs_as_the_toolbar_does(): void
    {
        $id = $this->seed(['status' => 'done', 'passes' => 2]);
        $sid = $this->searchId($id);
        $r1 = $this->addRun($id, 1, $sid);
        $r2 = $this->addRun($id, 2, $sid);
        $this->addEvent($r1->id, 0, 'search: dentists casablanca');
        $this->addEvent($r1->id, 1, 'page 1 of clinics.example: 3 new');
        $this->addEvent($r2->id, 0, SteeringNotes::startLine([['text' => 'Skip chains']]), 'notice', RunStage::Plan);
        $this->addEvent($r2->id, 1, 'search: orthodontists casablanca');

        $log = $this->htmx('GET', '/datasets/' . $id . '/details/log')->assertOk()->getBody();
        $this->assertStringContainsString('4 lines, newest at the bottom', $log, 'the run lines are not counted as lines');
        $p1 = strpos($log, '<li class="lsep" data-key="' . $r1->id . '" data-run="1" data-copy="Run 1"><span>Run 1</span> <small>started <time datetime="2026-11-18T10:00:00Z" data-local="hms">10:00:00</time></small></li>');
        $p2 = strpos($log, '<li class="lsep" data-key="' . $r2->id . '" data-run="2" data-copy="Run 2"><span>Run 2</span>');
        $this->assertNotFalse($p1);
        $this->assertNotFalse($p2);
        $this->assertTrue($p1 < strpos($log, 'dentists casablanca') && strpos($log, 'dentists casablanca') < $p2 && $p2 < strpos($log, 'Started with your note'),
            'each run\'s lines under its own line, oldest first');
        $this->assertStringContainsString('plan.notice</span>', $log);
        $this->assertStringContainsString('Started with your note: “Skip chains”', $log, "run 2's first line names the note it started with");

        $runs = $this->htmx('GET', '/datasets/' . $id . '/details/runs')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<h3>Runs 1 to 2 <small>started Nov 1</small></h3>#', $runs);
        $this->assertMatchesRegularExpression('#\?pass=' . $r2->id . '">\s*<span class="t">\s*<b>Run 2 · Nov 2</b>#', $runs);
        $this->assertMatchesRegularExpression('#\?pass=' . $r1->id . '">\s*<span class="t">\s*<b>Run 1 · Nov 1</b>#', $runs);
        $this->get('/datasets/' . $id . '?pass=' . $r2->id)->assertOk()->assertSee('Showing the rows run 2 added.');
    }

    // ── 2 and 3. Your notes, and Find more ───────────────────────────────────

    public function test_a_saved_note_shows_at_once_waiting_and_turns_used_by_the_run_that_starts_with_it(): void
    {
        $id = $this->seed(['status' => 'done', 'passes' => 3]);
        foreach ([1, 2, 3] as $c) { $this->addRun($id, $c, $this->searchId($id)); }
        $this->addRow($id, 'Clinic Atlas');
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringNotContainsString('Your notes', $page, 'no list before the first note');
        $this->assertMatchesRegularExpression('#<button class="btn ghost" type="submit" data-busy="Starting…">Find more</button>#', $page);
        $this->assertMatchesRegularExpression('#<button class="cc-send" type="submit" aria-label="Send"#', $page, 'the command center\'s prompt takes a note (spec 6.4)');

        // Save a note from the prompt: the reply says which run uses it, with its chip, and brings "Your notes" back with it, waiting.
        $this->llm->pushExtract(['guidance' => 'Only include rows with a website', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $answer = $this->htmx('POST', '/datasets/' . $id . '/assist', ['text' => 'Only include rows with a website'])->assertOk()->getBody();
        $this->assertStringStartsWith('<div class="cc-x" data-cc-kind="note" data-cmp-ok>', $answer);
        $this->assertStringContainsString('<p dir="auto">Saved as a note. It affects which rows are kept, not where the search looks.</p>', $answer);
        $this->assertMatchesRegularExpression('#<span class="cc-chip" data-note-id="[^"]+">Waiting for the next run</span>#', $answer);
        $this->assertMatchesRegularExpression('#<div id="wb-notes" class="notes" hx-swap-oob="true">\s*<p class="hint" id="wb-steer-note">The next run uses your notes from its start\.</p>\s*<h4 class="notes-h">Your notes</h4>#', $answer);
        $this->assertStringContainsString('<li class="waiting"><span class="nt" dir="auto">Only include rows with a website</span><span class="ns">Waiting for the next run</span></li>', $answer);
        // The same answer puts back the command center's Find more, naming the note: no reload needed.
        $this->assertMatchesRegularExpression('#<div id="wb-chips" class="cc-cmds"[^>]*hx-swap-oob="true">.*>Find more · uses your 1 new note</button>#s', $answer);

        // The page has it too, in the feed with its chip, and Find more names it.
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<span class="cc-chip" data-note-id="[^"]+">Waiting for the next run</span>#', $page);
        $this->assertMatchesRegularExpression('#>Find more · uses your 1 new note</button>#', $page);

        // A second note: two waiting.
        $this->note($id, 'Skip results outside the requested area');
        $this->assertMatchesRegularExpression('#Find more · uses your 2 new notes</button>#', $this->get('/datasets/' . $id)->getBody());

        // Run 4 starts with them (as RunCoordinator marks them): both say so, newest first, and Find more is plain again.
        $run = $this->addRun($id, 4, $this->searchId($id), RunStatus::Running);
        (new FileSteeringProfileRepository($this->tmpDir . '/steering'))->markNotesUsed($id, 4, $run->id);
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'running'])->toArray()]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame('Run 4 Running', $this->toolbar($page));
        $this->assertSame(1, preg_match('#<ul class="notes-l">(.*?)</ul>#s', $page, $m));
        $this->assertSame(['Skip results outside the requested area' => 'Used in run 4', 'Only include rows with a website' => 'Used in run 4'], $this->notesOf($m[1]));
        $this->assertMatchesRegularExpression('#<span class="cc-chip used" data-note-id="[^"]+">Used in run 4</span>#', $page, 'the feed\'s chip turns too');
        $this->assertStringNotContainsString('class="nbadge', $page);

        // A note saved while run 4 goes on waits for run 5, and says so.
        $this->llm->pushExtract(['guidance' => 'Prefer official sites', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $answer = $this->htmx('POST', '/datasets/' . $id . '/assist', ['text' => 'Prefer official sites', 'apply' => 'next'])->assertOk()->getBody();
        $this->assertStringContainsString('<p dir="auto">Saved as a note. It affects which rows are kept, not where the search looks. Run 5 uses it from its start.</p>', $answer);
        $this->assertStringContainsString('<p class="hint" id="wb-steer-note">Run 4 goes on as it is. Run 5 uses your notes from its start.</p>', $answer);
        $this->assertSame(1, preg_match('#<ul class="notes-l">(.*?)</ul>#s', $answer, $m));
        $this->assertSame('Waiting for the next run', $this->notesOf($m[1])['Prefer official sites']);

        // The stream's state frame carries the list too: a run starting turns it with no reload.
        $this->assertStringContainsString('id="wb-notes"', (string) $this->renderState($id));
    }

    public function test_the_plan_ready_card_and_the_zero_card_name_the_notes_the_next_run_uses(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'stopped_by_user']);
        $this->note($id, 'Only include rows with a website');
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<button class="btn primary" type="submit" data-busy="Starting…">Find more · uses your 1 new note</button>#', $page, 'the cancelled card offers it');

        $this->svc->updateDataset($id, ['search' => SearchState::fresh([])->with(['status' => 'waiting',
            'pending' => ['review' => true, 'step' => 'Find more', 'est_credits' => 90.0, 'est_seconds' => 240]])->toArray()]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('It uses your 1 new note.', $page, 'the plan-ready line names it');
        $card = $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
        $this->assertStringContainsString('<div class="pc-line" id="pc-notes"><dt>Your notes</dt><dd><span class="pc-v">Uses your 1 new note</span><a class="pc-adv" href="#steer" data-steer-open="notes">See them</a></dd></div>', $card, 'and so does the plan card');
    }

    /** @return array<string, string> note text => status, as the list shows them */
    private function notesOf(string $list): array
    {
        preg_match_all('#<span class="nt" dir="auto">([^<]*)</span><span class="ns">([^<]*)</span>#', $list, $m);
        return array_combine($m[1], $m[2]);
    }

    private function renderState(string $id): string
    {
        $wb = (new \App\Lib\Harvester\Service\Workbook($this->svc))->snapshot($id)['state'];
        $region = 'all';
        ob_start();
        include APP_VIEW_PATH . '/dataset/_state.tpl.php';
        return (string) ob_get_clean();
    }

    // ── 4. One word on screen ────────────────────────────────────────────────

    public function test_no_user_facing_text_says_pass(): void
    {
        $pages = [];
        // A search in every state the workbook shows, with the engine's own words in its notices.
        $states = [
            'running' => ['status' => 'running', 'passes' => 1],
            'waiting' => ['status' => 'waiting', 'passes' => 1, 'pending' => ['step' => 'Pass 2', 'est_credits' => 400.0, 'est_seconds' => 600, 'crosses' => 'credits',
                'to_finish' => ['credits' => 900.0, 'seconds' => 1800, 'passes' => 3, 'within_limits' => false]]],
            'ready' => ['status' => 'waiting', 'pending' => ['review' => true, 'step' => 'Pass 1', 'est_credits' => 90.0, 'est_seconds' => 240,
                'to_finish' => ['credits' => 300.0, 'seconds' => 900, 'passes' => 3, 'within_limits' => true]]],
            'planning' => ['status' => 'planning', 'planner' => ['stage' => 'drafting_plan']],
            'paused' => ['status' => 'paused', 'passes' => 1],
            'done' => ['status' => 'done', 'passes' => 2, 'stopReason' => 'max_passes'],
            'cancelled' => ['status' => 'done', 'stopReason' => 'stopped_by_user'],
            'died' => ['status' => 'stopped', 'error' => 'worker_died', 'passes' => 1],
            'ai cap' => ['status' => 'stopped', 'stopReason' => 'ai_cap', 'passes' => 1],
        ];
        foreach ($states as $name => $search) {
            $id = $this->seed($search);
            $sid = $this->searchId($id);
            $run = $this->addRun($id, 1, $sid, $search['status'] === 'running' ? RunStatus::Running : RunStatus::Complete);
            // Engine sentences as they reach the status line and Activity.
            $this->addEvent($run->id, 0, '3 leads not yet confirmed (entries a page only names): 2 new, 1 confirmed this pass', 'notice');
            $this->addEvent($run->id, 1, 'Ran out of time with 2 leads unconfirmed and 40 credits unspent; another pass continues them', 'notice');
            $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => $d->stats + ['self_check' => [
                'search_id' => $sid, 'pass' => 1, 'note' => 'Adjusted after pass 1: added 1 search (clinic websites casablanca).',
                'adjustments' => [['kind' => 'add_queries', 'queries' => ['clinic websites casablanca'], 'why' => 'website is weak']], 'undone' => false]]]);
            if ($search['status'] === 'planning') {
                // A planning search takes no note from its page (one change at a time: InFlight): saved the way the steering path saves it.
                $this->llm->pushExtract(['guidance' => 'Only include rows with a website', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
                $this->svc->saveSteering($id, $this->svc->steerProfile($id, 'Only include rows with a website'), 'Only include rows with a website');
            } else {
                $this->note($id, 'Only include rows with a website');
            }
            $pages[$name] = $this->get('/datasets/' . $id)->assertOk()->getBody();
            $pages[$name . ' plan'] = $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
            foreach (['activity', 'sources', 'runs', 'columns', 'setup'] as $tab) {
                $pages[$name . ' ' . $tab] = $this->htmx('GET', '/datasets/' . $id . '/details/' . $tab)->assertOk()->getBody();
            }
            $pages[$name . ' state frame'] = $this->renderState($id);
        }
        // The pass-filtered grid, Apply this change, Usage, Settings.
        $pages['one run\'s rows'] = $this->get('/datasets/' . $id . '?pass=' . $run->id)->assertOk()->getBody();
        $running = $this->seed(['status' => 'running', 'passes' => 0]);
        $this->addRun($running, 1, $this->searchId($running), RunStatus::Running);
        $pages['apply this change'] = $this->htmx('POST', '/datasets/' . $running . '/settings', ['budget' => ['max_rows' => '250']])->assertOk()->getBody();
        $pages['usage'] = $this->get('/usage')->assertOk()->getBody();
        $pages['home'] = $this->get('/')->assertOk()->getBody();
        $pages['searches'] = $this->get('/searches')->assertOk()->getBody();
        $pages['settings'] = $this->get('/settings')->assertOk()->getBody();

        foreach ($pages as $name => $html) {
            foreach (self::shownText($html) as $text) {
                $this->assertDoesNotMatchRegularExpression('/\bpass(es)?\b/i', $text, $name . ': "' . $text . '"');
            }
        }
        $this->assertStringContainsString('Rules adjusted after run 1', $pages['running plan'], 'the self-check\'s rules, numbered as the screen does');
        $this->assertStringContainsString('Rules adjusted after run 1', $pages['running setup']);
        $this->assertStringContainsString('1 more web search: clinic websites casablanca', $pages['running plan']);
        $this->assertStringContainsString('confirmed this run', $pages['running activity']);
        $this->assertStringContainsString('another run continues them', $pages['done activity']);
    }

    /**
     * The text a person meets on a page: its text nodes and the attributes read out or shown (aria-label, title,
     * placeholder, alt, a confirm's words), scripts and styles left out.
     *
     * @return list<string>
     */
    private static function shownText(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xp = new \DOMXPath($dom);
        $out = [];
        // The Log's own lines are the engine's, shown as it wrote them (spec 6.1, point 4): its frame, not its lines, is checked;
        // the same for its newest line in the phone's peek bar.
        foreach ($xp->query('//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::ol[@data-log]) and not(ancestor::*[@data-peek-line])]') as $t) {
            $s = trim((string) $t->nodeValue);
            if ($s !== '') { $out[] = $s; }
        }
        foreach ($xp->query('//@aria-label | //@title | //@placeholder | //@alt | //@data-confirm | //@data-confirm-title | //@data-busy | //@aria-description') as $a) {
            $s = trim((string) $a->nodeValue);
            if ($s !== '') { $out[] = $s; }
        }
        return $out;
    }
}
