<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileRowRepository};
use App\Lib\Harvester\Service\{AssistLimits, Assistant, AssistantProvider, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};
use App\Test\Support\FakePolicyLlm;

/**
 * The command center's server side (spec 6.4): POST /datasets/{id}/assist answers with a typed reply (AssistReply), as
 * {words, reply} for JSON and rendered for the feed for HTMX.
 * - Before the first run a change plans the search again (plan_changed), after the content check; after it, a steering
 *   note (note, with its note's id); a refusal (refused: policy, limit, funds) changes nothing and keeps the words.
 * - A slash command: why it is not valid now, /help, free and never counted.
 * - The limits (5.2): the 31st message in an hour, the server's places; commands still answer.
 * - The engine's assistant (a stand-in here) only sees text that passed the limits and the content check, and its
 *   replies are the contract's (an answer, a proposal answered through its own route); a reply outside it is not shown.
 * - The buttons for each state are the operator's lists, each the header's own form; the feed comes again from GET /feed.
 * - The messages that used AI are kept (AssistLog) and the hint names their typical cost until the account's tenth.
 */
class CommandCenterTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;   // a saved note's words follow the parked switches (SearchCopy::noteSaved): as committed here

    private RunService $svc;
    private object $starter;
    private FakeLlm $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $this->starter = new class implements SearchStarter {
            public array $started = [];
            public function dispatch(string $datasetId): void { $this->started[] = $datasetId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->ai = new FakeLlm();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $this->ai, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $this->starter);
        RunServiceProvider::set($this->svc);
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm(['private_people' => ['home address']]), $this->tmpDir . '/policy'), false));
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        AssistantProvider::set(null);
        unset($_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_ACCEPT']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function dataset(int $rows = 0): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone_number', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca'], 'seeds' => [], 'entity_type' => 'dentist'],
            PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $repo = new FileRowRepository($this->tmpDir . '/rows');
        for ($i = 0; $i < $rows; $i++) {
            $rid = RunService::newRowId();
            $repo->save(new DatasetRow($rid, $ds->id, 1, ['name' => 'Clinic ' . $i], ['host' => 'c.example', 'url' => 'https://c.example/' . $i], [], 80, 'pending', null, $rid));
        }
        return $ds->id;
    }

    private function setState(string $id, array $state): void
    {
        $this->svc->updateDataset($id, ['search' => SearchState::fresh([])->with($state)->toArray()]);
    }

    /** @return array{words: string, reply: array} */
    private function ask(string $id, string $text, array $more = []): array
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        try { return json_decode($this->post('/datasets/' . $id . '/assist', ['text' => $text] + $more)->assertOk()->getBody(), true); } finally { unset($_SERVER['HTTP_ACCEPT']); }
    }

    private function feedHtml(string $id, string $text): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return html_entity_decode($this->post('/datasets/' . $id . '/assist', ['text' => $text])->assertOk()->getBody(), ENT_QUOTES); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function feed(string $id): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->get('/datasets/' . $id . '/feed')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    public function test_before_the_first_run_a_change_plans_the_search_again_after_the_content_check(): void
    {
        $id = $this->dataset();
        $this->svc->searchLoop()->begin($id, [], false, true);
        $objective = $this->svc->getDataset($id)->objective;

        $long = $this->ask($id, str_repeat('only clinics open on sundays ', 12))['reply'];
        $this->assertSame(['refused', 'limit'], [$long['kind'], $long['reason']]);
        $refused = $this->ask($id, 'only their home address')['reply'];
        $this->assertSame(['refused', 'policy'], [$refused['kind'], $refused['reason']]);
        $this->assertStringStartsWith("I can't help with that. It asks for", $refused['message']);
        $this->assertSame([$objective, []], [$this->svc->getDataset($id)->objective, $this->starter->started], 'nothing changed');

        $ok = $this->ask($id, 'only clinics in Maarif');
        $this->assertSame(['words' => 'only clinics in Maarif', 'reply' => ['kind' => 'plan_changed', 'changed_lines' => [],
            'text' => 'Planning again with your change. The plan shows what changed when it is ready.', 'cost' => '']], $ok);
        $this->assertStringContainsString('Only clinics in Maarif', $this->svc->getDataset($id)->objective);
        $this->assertSame(['planning', [$id]], [$this->svc->getDataset($id)->search['status'], $this->starter->started]);
        $this->assertArrayHasKey('plan_card_before', $this->svc->getDataset($id)->stats, 'the card marks what changed when it is ready');
    }

    public function test_after_the_first_run_a_change_is_a_note_and_a_refusal_keeps_the_words(): void
    {
        $id = $this->dataset();
        $this->setState($id, ['status' => 'done', 'passes' => 1]);
        $this->ai->pushExtract(['guidance' => 'Only include rows with a website', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $html = $this->feedHtml($id, 'Only include rows with a website');
        $note = $this->svc->steeringNotes($id)[0];
        $this->assertMatchesRegularExpression('#<div class="cc-x" data-cc-kind="note" data-cmp-ok>\s*<p class="cc-you" dir="auto"><span class="sr-only">You: </span>Only include rows with a website</p>#', $html);
        $this->assertStringContainsString('<p dir="auto">Saved as a note. It affects which rows are kept, not where the search looks.</p>', $html);
        $this->assertStringContainsString('<span class="cc-chip" data-note-id="' . $note['id'] . '">Waiting for the next run</span>', $html);
        $this->assertMatchesRegularExpression('#<div id="wb-chips" class="cc-cmds"[^>]*hx-swap-oob="true">#', $html, 'the buttons come with it (Find more names the note)');
        $this->assertStringContainsString('Find more · uses your 1 new note', $html);
        // Kept, with its typed reply: the feed shows it again after a reload.
        $kept = $this->svc->assistEvents($id);
        $this->assertSame(['Only include rows with a website', 'note'], [$kept[0]['metrics']['words'], $kept[0]['metrics']['reply']['kind']]);
        $this->assertStringContainsString('data-note-id="' . $note['id'] . '">Waiting for the next run', $this->get('/datasets/' . $id)->assertOk()->getBody());

        $refused = $this->feedHtml($id, 'and their home address');
        $this->assertStringContainsString('<div class="cc-x" data-cc-kind="refused">', $refused, 'no data-cmp-ok: the words stay in the prompt');
        $this->assertStringContainsString('<a href="/policy" target="_blank" rel="noopener">Read the usage policy</a>', $refused);
        $this->assertCount(1, $this->svc->steeringNotes($id), 'refused: nothing saved');
        $this->assertSame(['refused', 'limit'], [$this->ask($id, str_repeat('a', 2001))['reply']['kind'], $this->ask($id, str_repeat('a', 2001))['reply']['reason']]);
        $this->assertSame('command', $this->ask($id, '   ')['reply']['kind']);
    }

    public function test_the_feed_keeps_every_run_and_message_until_start_over(): void
    {
        // Find more begins a new start of the search: the feed still has the runs before it and what was said.
        $id = $this->dataset();
        $pv = $this->svc->approvedPlan($id);
        $old = SearchState::fresh([])->with(['status' => 'done', 'passes' => 1]);
        $this->svc->updateDataset($id, ['search' => $old->toArray()]);
        $runs = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs');
        $runs->save(new \App\Lib\Harvester\Domain\Run(bin2hex(random_bytes(8)), $id, $pv->id, 1, \App\Lib\Harvester\Domain\RunStatus::Complete,
            '2026-11-01T10:00:00Z', '2026-11-01T10:04:00Z', ['search_id' => $old->id, 'credits' => 40], 'complete'));
        $this->ai->pushExtract(['guidance' => 'Only include rows with a website', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $this->assertSame('note', $this->ask($id, 'Only include rows with a website')['reply']['kind']);
        $new = SearchState::fresh([])->with(['status' => 'running', 'passes' => 1]);
        $this->svc->updateDataset($id, ['search' => $new->toArray()]);
        $runs->save(new \App\Lib\Harvester\Domain\Run(bin2hex(random_bytes(8)), $id, $pv->id, 2, \App\Lib\Harvester\Domain\RunStatus::Running,
            gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now()), null, ['search_id' => $new->id], null));
        $page = $this->feed($id);
        $this->assertSame(2, preg_match_all('#<section class="cc-run#', $page), 'run 1 too, from the start before Find more');
        $this->assertStringContainsString('<b>Run 1</b> <span>done · 0 rows, 0 complete · <span data-cc-run-spend>40 credits</span></span>', $page, 'no cost line: its summary\'s credits');
        $this->assertStringContainsString('<span class="sr-only">You: </span>Only include rows with a website</p>', $page, 'the message, with its reply');

        // Start over deletes the history: the runs and the messages with them.
        $this->svc->updateDataset($id, ['search' => $old->toArray()]);
        foreach ($runs->forDataset($id) as $r) { $runs->save($r->with(['status' => \App\Lib\Harvester\Domain\RunStatus::Complete])); }
        $this->svc->startOver($id);
        $this->assertSame([], $this->svc->assistEvents($id));
        $page = $this->feed($id);
        $this->assertStringNotContainsString('cc-run', $page);
        $this->assertStringNotContainsString('Only include rows with a website', $page);
    }

    /**
     * A run the search stopped in is "stopped", never "done", with its own cost (walkthrough should-fix 4): the newest run
     * of a search that stopped before it finished it (the worker died: "The search stopped before it finished this run"),
     * a run whose worker failed, and a run that ended on its stop (its own stop reason), whatever its record's status.
     */
    public function test_a_cut_off_run_says_stopped_with_its_own_cost(): void
    {
        $runs = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs');
        $run = function (string $id, string $searchId, int $cycle, \App\Lib\Harvester\Domain\RunStatus $status, array $summary, ?string $halt) use ($runs): void {
            $runs->save(new \App\Lib\Harvester\Domain\Run(bin2hex(random_bytes(8)), $id, $this->svc->approvedPlan($id)->id, $cycle, $status,
                '2026-11-0' . $cycle . 'T10:00:00Z', '2026-11-0' . $cycle . 'T10:04:00Z', ['search_id' => $searchId] + $summary, $halt));
        };
        $done = \App\Lib\Harvester\Domain\RunStatus::Complete;

        // The worker died during run 2: run 1 finished (done), run 2 is the one the search stopped in, its record complete.
        $id = $this->dataset();
        $this->setState($id, ['status' => 'stopped', 'passes' => 2, 'error' => 'worker_died']);
        $sid = (string) $this->svc->getDataset($id)->search['id'];
        $run($id, $sid, 1, $done, ['credits' => 40.0], 'complete');
        $run($id, $sid, 2, $done, ['credits' => 25.0], 'complete');
        $page = $this->feed($id);
        $this->assertStringContainsString('<b>Run 1</b> <span>done · 0 rows, 0 complete · <span data-cc-run-spend>40 credits</span></span>', $page);
        $this->assertStringContainsString('<b>Run 2</b> <span>stopped · 0 rows, 0 complete · <span data-cc-run-spend>25 credits</span></span>', $page);

        // Its worker failed: stopped, its spend said.
        $failed = $this->dataset();
        $this->setState($failed, ['status' => 'stopped', 'passes' => 1, 'error' => 'worker_error']);
        $run($failed, (string) $this->svc->getDataset($failed)->search['id'], 1, \App\Lib\Harvester\Domain\RunStatus::Failed, ['credits' => 12.0], 'worker_error');
        $this->assertStringContainsString('<b>Run 1</b> <span>stopped · 0 rows, 0 complete · <span data-cc-run-spend>12 credits</span></span>', $this->feed($failed));

        // A run that ended on the person's stop, its record complete: its own words, not "done".
        $cancelled = $this->dataset();
        $this->setState($cancelled, ['status' => 'done', 'passes' => 1, 'stopReason' => 'stopped_by_user']);
        $run($cancelled, (string) $this->svc->getDataset($cancelled)->search['id'], 1, $done, ['credits' => 9.0, 'stopReason' => 'cancelled'], null);
        $this->assertStringContainsString('<b>Run 1</b> <span>stopped by you · 0 rows, 0 complete · <span data-cc-run-spend>9 credits</span></span>', $this->feed($cancelled));

        // Out of credits after a run that finished: that run was done; nothing was cut off.
        $out = $this->dataset();
        $this->setState($out, ['status' => 'stopped', 'passes' => 1, 'stopReason' => 'out_of_credits']);
        $run($out, (string) $this->svc->getDataset($out)->search['id'], 1, $done, ['credits' => 30.0], 'complete');
        $this->assertStringContainsString('<b>Run 1</b> <span>done · ', $this->feed($out));
    }

    public function test_a_slash_command_says_why_not_free_and_never_counted(): void
    {
        $id = $this->dataset();
        $this->setState($id, ['status' => 'done', 'passes' => 1]);
        $calls = count($this->ai->calls);
        $this->assertSame(['kind' => 'command', 'name' => 'pause', 'result' => "This search isn't running, so there is nothing to pause."], $this->ask($id, '/pause')['reply']);
        $this->assertSame("This search isn't paused, so there is nothing to resume.", $this->ask($id, '/Resume now')['reply']['result']);
        $this->assertSame('There is no command /export. Type /help to see them.', $this->ask($id, '/export')['reply']['result'], 'exporting is the table\'s');
        $this->assertSame('There is no command /frobnicate. Type /help to see them.', $this->ask($id, '/frobnicate')['reply']['result']);
        $this->assertSame('Name the column, e.g. /add Phone.', $this->ask($id, '/add')['reply']['result']);
        $this->assertStringStartsWith('Commands, all free: /more, /restart, /add, /columns, /sources, /runs, /setup, /activity, /plan, /help', $this->ask($id, '/help')['reply']['result']);
        $this->assertSame($calls, count($this->ai->calls), 'no AI');
        $this->assertSame([], $this->svc->assistEvents($id), 'not kept: no AI was used');
    }

    public function test_a_reply_that_sets_the_search_going_says_the_page_can_be_left(): void
    {
        // A change before run 1 plans the search again from the reply: the reply puts the leave line back with its words, out
        // of band, where the page had it empty while the plan waited.
        $id = $this->dataset();
        $this->svc->searchLoop()->begin($id, [], false, true);
        $html = $this->feedHtml($id, 'only clinics in Maarif');
        $this->assertSame('planning', $this->svc->getDataset($id)->search['status']);
        $this->assertStringContainsString('<p id="wb-leave" class="wb-leave hint" hx-swap-oob="true">You can leave this page. The search keeps running', $html);
    }

    public function test_the_limits_refuse_an_ai_message_and_leave_commands_free(): void
    {
        $id = $this->dataset();
        $this->setState($id, ['status' => 'running', 'passes' => 1]);
        $limits = AssistLimits::under($this->tmpDir);
        for ($i = 0; $i < 30; $i++) { $this->assertNull($limits->take($id, 'someone-' . $i)); }
        $calls = count($this->ai->calls);
        $r = $this->ask($id, 'skip chains')['reply'];
        $this->assertSame(['refused', 'limit'], [$r['kind'], $r['reason']]);
        $this->assertMatchesRegularExpression('#^This search has had 30 messages in the last hour\. Try again in \d+ minutes?\. Commands are not counted\.$#', $r['message']);
        $this->assertSame([$calls, []], [count($this->ai->calls), $this->svc->steeringNotes($id)], 'nothing called, nothing saved');
        $this->assertSame("This search isn't paused, so there is nothing to resume.", $this->ask($id, '/resume')['reply']['result'], 'a command still answers');

        $other = $this->dataset();
        $this->setState($other, ['status' => 'done', 'passes' => 1]);
        $held = [];
        for ($i = 0; $i < 8; $i++) { $held[] = $limits->lease(); }
        $this->assertSame('The search assistant is busy. Try again in a moment.', $this->ask($other, 'skip chains')['reply']['message']);
        foreach ($held as $h) { $limits->release($h); }
    }

    public function test_the_engines_assistant_sees_only_checked_text_and_answers_in_the_contract(): void
    {
        $assistant = new class implements Assistant {
            public array $seen = [];
            public function reply(Dataset $ds, string $text, array $state): ?array
            {
                $this->seen[] = $text;
                return match (true) {
                    str_starts_with($text, 'how many') => ['kind' => 'answer', 'text' => '18 of the 42 rows.', 'facts' => [['label' => 'With an email', 'value' => '18']],
                        'links' => [['label' => 'Show those 18 rows', 'filter' => ['column' => 'email', 'empty' => false]]], 'sources' => [['title' => 'x', 'url' => 'javascript:alert(1)']], 'credits' => 38, 'extra' => 'dropped'],
                    str_starts_with($text, 'skip') => ['kind' => 'proposal', 'id' => 'p1', 'summary' => 'Leave out agencies', 'changes' => [['what' => 'Keep', 'from' => '', 'to' => 'product companies only',
                        'detail' => ['Removed: agencies', '', 42]]], 'effect' => ['rows' => 6, 'credits' => 12], 'actions' => ['apply', 'edit', 'skip', 'frob'],
                        'note' => 'Rows of agencies are left out.', 'apply_label' => 'Do it', 'fill' => 'skip agencies'],
                    str_starts_with($text, 'odd') => ['kind' => 'nonsense'],
                    default => null,
                };
            }
            public function answer(Dataset $ds, string $proposalId, string $action): ?array
            {
                return ['kind' => 'command', 'name' => 'proposal', 'result' => $action === 'apply' ? 'Applied: agencies are left out from the next run.' : 'Skipped.'];
            }
        };
        AssistantProvider::set($assistant);
        $id = $this->dataset();
        $this->setState($id, ['status' => 'done', 'passes' => 1]);

        $answer = $this->ask($id, 'how many have an email?')['reply'];
        unset($answer['cost']);   // what its content check cost, said beside the answer's own
        $this->assertSame(['kind' => 'answer', 'text' => '18 of the 42 rows.', 'facts' => [['label' => 'With an email', 'value' => '18']],
            'links' => [['label' => 'Show those 18 rows', 'filter' => ['column' => 'email', 'empty' => false]]], 'sources' => [], 'credits' => 38], $answer,
            'the contract\'s fields only; a source that is no web address is dropped');
        $this->assertSame('refused', $this->ask($id, 'how many with a home address?')['reply']['kind']);
        $this->assertSame(['how many have an email?'], $assistant->seen, 'a refused text never reaches it');

        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            $card = $this->post('/datasets/' . $id . '/assist', ['text' => 'skip agencies'])->assertOk()->getBody();
            // The one proposal card partial (preflight C16), named by its title.
            $this->assertStringContainsString('<div id="cc-p-p1" class="cc-proposal cc-card" data-proposal-card role="group" aria-labelledby="cc-p-p1-title">', $card);
            $this->assertStringContainsString('hx-post="/datasets/' . $id . '/assist/p1/apply" hx-target="closest .cc-x" hx-swap="outerHTML"', $card);
            $this->assertStringContainsString('6 rows affected · about 12 credits', $card);
            $this->assertStringNotContainsString('/assist/p1/edit', $card, 'only Apply and Skip post an answer');
            // Kept as the contract has it: each change's detail lines (text only), the actions it knows, the note, Apply's label, Edit's words.
            $kept = array_values(array_filter($this->svc->assistEvents($id), static fn(array $e): bool => ($e['metrics']['reply']['kind'] ?? '') === 'proposal'))[0]['metrics']['reply'];
            $this->assertSame([['what' => 'Keep', 'from' => '', 'to' => 'product companies only', 'detail' => ['Removed: agencies', '42']]], $kept['changes']);
            $this->assertSame([['apply', 'edit', 'skip'], 'Rows of agencies are left out.', 'Apply', 'skip agencies'], [$kept['actions'], $kept['note'], $kept['apply_label'], $kept['fill']]);
            // Applied: the exchange again, its card closed with what the answer said, in place of Apply and Skip; kept.
            $applied = $this->post('/datasets/' . $id . '/assist/p1/apply', [])->assertOk()->getBody();
            $this->assertMatchesRegularExpression('#^<div class="cc-x" data-cc-kind="proposal">\s*<p class="cc-you" dir="auto"><span class="sr-only">You: </span>skip agencies</p>#', $applied);
            $this->assertStringContainsString('<p class="cc-sys cc-answered" role="status"><span class="dot" aria-hidden="true"></span><span dir="auto">Applied: agencies are left out from the next run.</span></p>', $applied);
            $this->assertStringNotContainsString('/assist/p1/apply', $applied);
            $feed = $this->get('/datasets/' . $id . '/feed')->assertOk()->getBody();
            $this->assertStringContainsString('Applied: agencies are left out from the next run.', $feed);
            $this->assertStringNotContainsString('/assist/p1/apply', $feed, 'closed after a reload too');
            $this->assertSame(1, substr_count($feed, 'data-cc-kind="proposal"'), 'the answer is no exchange of its own');
            $this->post('/datasets/' . $id . '/assist/p1/frob', [])->assertStatus(404);
        } finally { unset($_SERVER['HTTP_HX_REQUEST']); }

        // Not the contract: the steering path takes the text (a note), as with no assistant.
        $this->ai->pushExtract(['guidance' => 'odd words', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $this->assertSame('note', $this->ask($id, 'odd words')['reply']['kind']);
    }

    public function test_the_buttons_for_each_state_and_the_feed_again(): void
    {
        $id = $this->dataset(2);
        $buttons = function (array $state) use ($id): array {
            $this->setState($id, $state);
            $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
            $this->assertSame(1, preg_match('#<div id="wb-chips"[^>]*>(.*?)</div>#s', $page, $m));
            preg_match_all('#<button class="cc-cmd"[^>]*>([^<]+)</button>#', $m[1], $c);
            return $c[1];
        };
        $this->assertSame(['Cancel', 'Advanced setup'], $buttons(['status' => 'planning']));
        $this->assertSame(['Advanced setup', 'Cancel'], $buttons(['status' => 'waiting', 'pending' => ['question' => ['text' => 'Buyers or sellers?', 'options' => ['Buyers', 'Sellers']]]]));
        $this->assertSame(['Pause', 'Stop', 'Plan', 'Columns', 'Sources'], $buttons(['status' => 'running', 'passes' => 1]));
        $this->assertSame(['Resume', 'Stop', 'Plan', 'Columns', 'Sources'], $buttons(['status' => 'paused', 'passes' => 1]));
        $this->assertSame(['Find more', 'Plan', 'Columns', 'Sources'], $buttons(['status' => 'done', 'passes' => 1]));

        // Pause and Stop post the header's own forms (the same action, target and confirm).
        $this->setState($id, ['status' => 'running', 'passes' => 1]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $form = static function (string $html, string $action): string {
            preg_match('#<form class="inline" method="post" action="/datasets/[^"]+/search/' . $action . '"[^>]*>#', $html, $m);
            return $m[0] ?? '';
        };
        $this->assertSame(1, preg_match('#<span id="wb-ctl".*?</span>\s*\n#s', $page, $ctl));
        $this->assertSame(1, preg_match('#<div id="wb-chips".*?</div>#s', $page, $chip));
        foreach (['pause', 'stop'] as $a) { $this->assertSame($form($ctl[0], $a), $form($chip[0], $a), $a); }

        // The frame: its top line, the status, the prompt saying what it takes (no assistant yet: no questions invited).
        $this->assertStringContainsString('<aside class="cc" id="cc" aria-label="Command center"', $page);
        $this->assertMatchesRegularExpression('#<span id="cc-pill" class="st run">(Run \d+ · )?running</span>#', $page);
        $this->assertStringContainsString('placeholder="Steer the search in your words"', $page);
        $this->assertStringContainsString('<p class="cc-hint" id="cmp-hint">Buttons are free. A change uses AI.</p>', $page, 'nothing measured yet: no figure');

        // GET /feed: the feed as it stands.
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { $feed = $this->get('/datasets/' . $id . '/feed')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
        $this->assertStringContainsString('<p class="cc-you" dir="auto"><span class="sr-only">You asked: </span>Dentists in Casablanca</p>', $feed);
        $this->get('/datasets/' . $id . '/feed')->assertRedirect('/datasets/' . $id);
    }

    /**
     * The cost said on a reply and in the hint is the message's AI in dollars, read from the real ledger lines it wrote: an
     * AI line's credits are dollars x 1000 (BudgetLedger). Release 53 added them as dollars: a $0.002 message said "$2.00".
     * A line kept before the fix holds that figure and is read back / 1000.
     */
    public function test_the_cost_said_is_the_ledgers_ai_in_dollars_and_old_lines_are_read_back(): void
    {
        $runs = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs');
        $journal = new \App\Lib\Harvester\Service\RunJournal(new \App\Lib\Harvester\Repository\File\FileDatasetRepository($this->tmpDir . '/datasets'), $runs,
            new \App\Lib\Harvester\Repository\File\FileRunEventRepository($this->tmpDir . '/events'));
        $ledger = new \App\Lib\Harvester\Service\BudgetLedger(new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost'), $runs, $journal);
        AssistantProvider::set(new class($ledger) implements Assistant {
            public function __construct(private readonly \App\Lib\Harvester\Service\BudgetLedger $ledger) {}
            public function reply(Dataset $ds, string $text, array $state): ?array
            {
                // The assistant's own AI for this message, as AiActions writes it: $0.002, one ledger line.
                $this->ledger->recordActionSpend($ds->id, 'assist_cost', 'assist', 0.002);
                return ['kind' => 'note', 'status' => 'saved_for_next_run', 'note_id' => '', 'text' => 'Saved.'];
            }
            public function answer(Dataset $ds, string $proposalId, string $action): ?array { return null; }
        });
        $id = $this->dataset();
        $this->setState($id, ['status' => 'done', 'passes' => 1]);
        $reply = $this->ask($id, 'prefer clinics with a website')['reply'];
        // The message's AI lines (the search's own check when it was made, before any pass, is its planning: left out).
        $lines = array_filter(array_map(static fn($e) => $e->toArray(), $this->svc->cost('dataset', $id)->entries),
            static fn(array $e): bool => ($e['provider'] ?? '') === 'LLM' && ($e['op'] ?? '') !== \App\Lib\Harvester\Service\BudgetLedger::PLANNING_OP);
        $credits = array_sum(array_map(static fn(array $e): float => (float) $e['credits'], $lines));
        $this->assertGreaterThanOrEqual(2.0, $credits, 'the ledger holds the $0.002 line as 2 credits');
        $usd = $credits / 1000.0;
        $this->assertLessThan(0.01, $usd);
        $this->assertSame(\App\Lib\Harvester\Service\AssistLog::said($usd), $reply['cost']);
        $this->assertSame('under $0.01', $reply['cost'], 'under a cent, never "$2.00" nor "$0.002" (the one money formatter)');
        $all = $this->svc->assistAll();
        $this->assertEqualsWithDelta($usd, \App\Lib\Harvester\Service\AssistLog::usdOf((array) end($all)['metrics']), 1e-9, 'kept in dollars');

        // A line kept before the fix (no unit, the ledger's credits as if dollars): read back / 1000, in the feed, the Log and the hint.
        $other = $this->dataset();
        $journal->appendLine(\App\Lib\Harvester\Service\AssistLog::runId($other), \App\Lib\Harvester\Domain\RunStage::Learn, 'you', 'old', ['usd' => 4.2, 'ai' => '$4.20', 'ms' => 900,
            'words' => 'old', 'reply' => ['kind' => 'note', 'status' => 'saved_for_next_run', 'note_id' => '', 'text' => 'Saved.']]);
        $journal->appendLine(\App\Lib\Harvester\Service\AssistLog::ALL, \App\Lib\Harvester\Domain\RunStage::Learn, 'you', '', ['ws' => 'someone-else', 'usd' => 4.2, 'ms' => 900]);
        $events = $this->svc->assistEvents($other);
        $m = (array) end($events)['metrics'];
        $this->assertSame('under $0.01', \App\Lib\Harvester\Service\AssistLog::costOf($m), 'the one money formatter: never $0.004');
        $this->assertEqualsWithDelta(0.0042, \App\Lib\Harvester\Service\AssistLog::typicalUsd([end($all) + ['ts' => 'x'], ['ts' => gmdate('c'), 'metrics' => ['ws' => 'w', 'usd' => 4.2]]], 'w', time()), 1e-9);
        $this->assertSame('', \App\Lib\Harvester\Service\AssistLog::costOf(['usd' => 3]), 'a run\'s own line is no message');
    }

    public function test_the_hint_names_the_typical_cost_until_the_accounts_tenth_message(): void
    {
        $id = $this->dataset();
        $this->setState($id, ['status' => 'done', 'passes' => 1]);
        $other = $this->dataset();
        $this->svc->noteAssist($other, 'x', ['kind' => 'note', 'status' => 'saved_for_next_run', 'note_id' => '', 'text' => 'Saved.'], 0.0042, 900);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('<p class="cc-hint" id="cmp-hint">A change costs under $0.01. Buttons are free.</p>', $page);
        for ($i = 0; $i < 9; $i++) { $this->svc->noteAssist($other, 'x', ['kind' => 'note', 'status' => 'saved_for_next_run', 'note_id' => '', 'text' => 'Saved.'], 0.0042, 900); }
        $this->assertStringContainsString('<p class="cc-hint" id="cmp-hint">Buttons are free. Type / for a command.</p>', $this->get('/datasets/' . $id)->assertOk()->getBody());
    }
}
