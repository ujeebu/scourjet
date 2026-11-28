<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, SearchState};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRowRepository};
use App\Lib\Harvester\Service\{InFlight, RowsOut, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Test\Support\SearchStates;
use Taphra\Testing\TestResponse;

/**
 * One change to a search at a time when the page is bypassed (docs/ui/in-flight-actions.md; InFlight, InFlightGuard): every
 * route that changes a search answers 409 with a plain reason while the search plans, or while another request holds its
 * change (a message being answered, another change), and changes nothing; Stop, reads, marks, a notice's OK and a column's
 * Hide never wait. JSON gets {error: busy, message}; a page post goes back to the search, which says it. The hold is let go
 * when its request is done, and a planning whose worker died holds nothing back. A column added while a plan waits for review
 * draws the card again (sj:feed-stale) beside its toast. What takes the rows out (RowsOut: every export, a share link made
 * or updated) answers 409 while the search plans, rows or not, and "Nothing to export yet." when it would take no row (no
 * empty file, no empty link), a browser following an export link going back to the search; Revoke never waits, and during a
 * run with rows Export and Share go on.
 */
final class InFlightGuardTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    private string|false $prevErrorLog = false;
    /** @var resource|null another request's hold, taken by hand */
    private $other = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prevErrorLog = ini_set('error_log', $this->tmpDir . '/php-error.log');
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        $this->letGo();
        unset($_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_ACCEPT']);
        if ($this->prevErrorLog !== false) { ini_set('error_log', $this->prevErrorLog); }
        parent::tearDown();
    }

    private function hx(string $path, array $body = []): TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function hxGet(string $path): TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->get($path); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** Another request (another tab) holding the search's change, as InFlightHold writes it. */
    private function holdElsewhere(string $id, string $kind): void
    {
        $file = $this->svc->searchLoop()->inFlightFile($id);
        @mkdir(dirname($file), 0777, true);
        $this->other = fopen($file, 'c+');
        $this->assertTrue(flock($this->other, LOCK_EX | LOCK_NB));
        ftruncate($this->other, 0);
        fwrite($this->other, $kind);
        fflush($this->other);
    }

    private function letGo(): void
    {
        if ($this->other === null) { return; }
        flock($this->other, LOCK_UN);
        fclose($this->other);
        $this->other = null;
    }

    /** Whether nothing holds the search's change now (a hold of this test's own taken and let go at once). */
    private function free(string $id): bool
    {
        $h = fopen($this->svc->searchLoop()->inFlightFile($id), 'c+');
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) { flock($h, LOCK_UN); }
        fclose($h);
        return $free;
    }

    private function assertBusy(TestResponse $r, string $why, string $what): void
    {
        $this->assertSame(409, $r->getStatus(), $what . ': ' . mb_substr($r->getBody(), 0, 300));
        $this->assertSame($why, $r->getBody(), $what);
        $this->assertStringStartsWith('text/plain', $r->getHeader('Content-Type'), $what);
    }

    private function search(string $id): array
    {
        return (array) $this->svc->getDataset($id)->search;
    }

    /** Every change a page can send to a search, as [path under the search, body]. */
    private static function changes(): array
    {
        return [
            ['/assist', ['text' => 'Only coworking spaces with a website']],
            ['/steer', ['guidance' => 'Skip chains']],
            ['/search/approve', []], ['/search/find-more', []], ['/search/pause', []], ['/search/resume', []], ['/search/retry', []],
            ['/search/answer', ['answer' => 'Yes']], ['/search/repeat-weekly', []], ['/search/fill', ['field' => 'website']],
            ['/plan-card/where', ['where' => 'Porto']], ['/plan-card/change', ['text' => 'Only Porto']], ['/plan-card/columns', ['op' => 'add', 'name' => 'Phone']],
            ['/plan-card/time', ['seconds' => '3600']], ['/plan-card/time', ['time' => '2', 'unit' => 'h']],
            ['/assist/chg_x/apply', []], ['/proposals', ['apply' => ['p1']]], ['/adjustments/undo', []], ['/notes/n1/delete', []],
            ['/suggestions/0123456789ab/accept', []], ['/suggestions/0123456789ab/reject', []], ['/suggestions/0123456789ab/undo', []],
            ['/schema', ['column_menu' => 'add', 'name' => 'Phone', 'type' => 'string']],
            ['/settings', ['group' => 'what', 'name' => 'Renamed while planning']],
            ['/duplicates', ['pairs' => ['a:b']]], ['/review', []],
        ];
    }

    public function test_while_the_search_plans_every_change_answers_409_with_its_reason_and_changes_nothing(): void
    {
        $id = SearchStates::planning($this->svc, $this->tmpDir);
        $before = $this->svc->getDataset($id);
        foreach (self::changes() as [$path, $body]) {
            $this->assertBusy($this->hx('/datasets/' . $id . $path, $body), InFlight::PLANNING, $path);
        }
        $after = $this->svc->getDataset($id);
        $this->assertSame('planning', $after->search['status']);
        $this->assertSame($before->schema, $after->schema, 'no column added');
        $this->assertSame($before->budget, $after->budget, 'no time limit saved');
        $this->assertSame($before->name, $after->name, 'not renamed');
        $this->assertSame($before->objective, $after->objective);
        $this->assertSame([], $this->svc->steeringNotes($id), 'no note saved');
        $this->assertTrue($this->free($id), 'each refused request let its hold go');
    }

    public function test_stop_reads_marks_a_notice_and_a_column_hidden_never_wait_for_the_planning(): void
    {
        $id = SearchStates::planning($this->svc, $this->tmpDir);
        $this->hxGet('/datasets/' . $id . '/feed')->assertOk();
        $this->get('/datasets/' . $id)->assertOk();
        $this->hxGet('/datasets/' . $id . '/plan-card')->assertOk();
        $this->assertNotSame(409, $this->hx('/datasets/' . $id . '/notices/dismiss', ['key' => 'feas'])->getStatus());
        $this->assertNotSame(409, $this->hx('/datasets/' . $id . '/rows/mark', ['ids' => [], 'mark' => 'keep'])->getStatus());
        $this->assertNotSame(409, $this->hx('/datasets/' . $id . '/schema', ['column_menu' => 'hide', 'col' => '1'])->getStatus());
        $this->assertContains('website', (array) ($this->svc->getDataset($id)->output['hidden_columns'] ?? []), 'the column was hidden');
        $this->hx('/datasets/' . $id . '/search/stop')->assertOk();
        $this->assertNotSame('planning', $this->search($id)['status'], 'Stop ended the planning');
    }

    public function test_a_message_on_its_way_holds_back_every_other_change_but_stop(): void
    {
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $this->holdElsewhere($id, InFlight::KIND_MESSAGE);
        $where = (string) ($this->svc->getDataset($id)->sources['location'] ?? '');
        foreach (self::changes() as [$path, $body]) {
            $this->assertBusy($this->hx('/datasets/' . $id . $path, $body), InFlight::MESSAGE, $path);
        }
        $this->assertSame('waiting', $this->search($id)['status'], 'not approved');
        $this->assertSame($where, (string) ($this->svc->getDataset($id)->sources['location'] ?? ''), 'the plan card changed nothing');
        $this->assertFalse(\App\Lib\Harvester\Domain\TimeLimit::isSet($this->svc->getDataset($id)->budget), 'nor its time limit');

        // Once that message is answered, the same change goes through.
        $this->letGo();
        $this->hx('/datasets/' . $id . '/plan-card/where', ['where' => 'Porto'])->assertOk();
        $this->assertSame('Porto', (string) ($this->svc->getDataset($id)->sources['location'] ?? ''));
        $this->assertTrue($this->free($id), 'the change let its hold go when it was done');

        // Stop never waits.
        $this->holdElsewhere($id, InFlight::KIND_MESSAGE);
        $this->hx('/datasets/' . $id . '/search/stop')->assertOk();
        $this->assertNotSame('waiting', $this->search($id)['status']);
    }

    public function test_another_change_on_its_way_says_so(): void
    {
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $this->holdElsewhere($id, InFlight::KIND_CHANGE);
        $this->assertBusy($this->hx('/datasets/' . $id . '/search/approve'), InFlight::CHANGE, 'approve');
        $this->assertBusy($this->hx('/datasets/' . $id . '/assist', ['text' => 'Only Rabat']), InFlight::CHANGE, 'assist');
        $this->assertSame('waiting', $this->search($id)['status']);
    }

    public function test_json_gets_the_reason_as_json_and_a_page_post_goes_back_to_the_search_which_says_it(): void
    {
        $id = SearchStates::planning($this->svc, $this->tmpDir);
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $r = $this->post('/datasets/' . $id . '/assist', ['text' => 'Only Porto']);
        unset($_SERVER['HTTP_ACCEPT']);
        $this->assertSame(409, $r->getStatus());
        $this->assertSame(['error' => 'busy', 'message' => InFlight::PLANNING], json_decode($r->getBody(), true));

        $back = $this->post('/datasets/' . $id . '/start-over');
        $back->assertRedirect('/datasets/' . $id . '?err=busy_planning');
        $this->get('/datasets/' . $id . '?err=busy_planning')->assertOk()->assertSee(htmlspecialchars(InFlight::PLANNING, ENT_QUOTES, 'UTF-8'));
        $this->assertSame('planning', $this->search($id)['status'], 'nothing started over');
    }

    public function test_a_planning_whose_worker_died_holds_nothing_back(): void
    {
        $id = SearchStates::planning($this->svc, $this->tmpDir);
        $state = SearchState::fromArray($this->search($id));
        $long = \App\Lib\Clock::now() - 3600;
        $this->svc->updateDataset($id, ['search' => $state->with(['planner' => ['token' => 'tok', 'pid' => null, 'at' => $long, 'stage' => 'choosing_sources', 'stage_at' => $long, 'review' => true]])->toArray()]);
        $r = $this->hx('/datasets/' . $id . '/search/retry');
        $this->assertSame(200, $r->getStatus(), 'the dead planning is reaped, then retried: ' . mb_substr($r->getBody(), 0, 200));
    }

    /** What takes the rows out of a search (RowsOut), as [verb, path under the search]: every export, and a new share link. */
    private static function rowsOut(): array
    {
        return [['GET', '/export?format=csv'], ['GET', '/export?format=xlsx'], ['GET', '/export?format=tsv'], ['GET', '/export?format=csv&complete=1'],
            ['POST', '/export'], ['HX', '/share']];
    }

    private function send(string $verb, string $path): TestResponse
    {
        return match ($verb) { 'GET' => $this->get($path), 'POST' => $this->post($path, []), default => $this->hx($path) };
    }

    /** A browser following the link (a navigation, Sec-Fetch-Mode: navigate). */
    private function navigate(string $path): TestResponse
    {
        $_SERVER['HTTP_SEC_FETCH_MODE'] = 'navigate';
        try { return $this->get($path); } finally { unset($_SERVER['HTTP_SEC_FETCH_MODE']); }
    }

    /** The search's live share links. */
    private function links(string $id): array
    {
        return \App\Lib\Share\ShareStore::installed()->forDataset($id, \App\Lib\Harvester\Domain\WorkspaceContext::default()->id, \App\Lib\Clock::now());
    }

    /** The search planning again, as SearchStates::planning leaves it. */
    private function plansAgain(string $id): void
    {
        $now = \App\Lib\Clock::now();
        $s = SearchState::fromArray($this->search($id))->with(['status' => 'planning', 'planner' => ['token' => 'tok', 'pid' => null, 'at' => $now, 'stage' => 'choosing_sources', 'stage_at' => $now, 'review' => true]]);
        $this->svc->updateDataset($id, ['search' => $s->toArray()]);
    }

    public function test_while_the_search_plans_no_export_and_no_share_link_goes_out_even_with_rows(): void
    {
        $id = SearchStates::planning($this->svc, $this->tmpDir, ['rows' => [['name' => 'Second Home', 'website' => 'https://secondhome.example'], ['name' => 'Heden', 'website' => '']]]);
        foreach (self::rowsOut() as [$verb, $path]) {
            $r = $this->send($verb, '/datasets/' . $id . $path);
            $this->assertBusy($r, InFlight::PLANNING, $verb . ' ' . $path);
            $this->assertSame('', $r->getHeader('Content-Disposition'), 'no file: ' . $path);
        }
        $this->assertSame([], $this->links($id), 'no link made');

        // A browser following an export link goes back to the search, which says it.
        $this->navigate('/datasets/' . $id . '/export?format=csv')->assertRedirect('/datasets/' . $id . '?err=busy_planning');

        // A link made before: Update waits too, Revoke never does.
        $done = SearchStates::done($this->svc, $this->tmpDir, 3);
        $this->hx('/datasets/' . $done . '/share')->assertOk();
        $token = (string) ($this->links($done)[0]['token'] ?? '');
        $this->assertNotSame('', $token);
        $this->plansAgain($done);
        $this->assertBusy($this->hx('/datasets/' . $done . '/share/' . $token . '/update'), InFlight::PLANNING, 'update');
        $this->hx('/datasets/' . $done . '/share/' . $token . '/revoke')->assertOk();
        $this->assertSame([], $this->links($done), 'revoked while planning');
        $this->assertSame('planning', $this->search($done)['status']);
    }

    public function test_with_no_rows_export_and_share_say_nothing_to_export_yet_and_make_no_empty_file_or_link(): void
    {
        // A plan waiting for review, and a search made but never planned: no row in either.
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $fresh = $this->svc->createCustomDataset(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'Coworking spaces in Lisbon',
            [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']])->id;
        foreach ([$id, $fresh] as $ds) {
            foreach (self::rowsOut() as [$verb, $path]) {
                // Dentists are people: never shared, said in the dialog (422) whatever the rows.
                if ($ds === $id && $path === '/share') { continue; }
                $r = $this->send($verb, '/datasets/' . $ds . $path);
                $this->assertBusy($r, RowsOut::NOTHING, $verb . ' ' . $path);
                $this->assertSame('', $r->getHeader('Content-Disposition'), 'no empty file: ' . $path);
            }
            $this->assertSame([], $this->links($ds), 'no empty link');
        }
        $back = $this->navigate('/datasets/' . $id . '/export?format=xlsx');
        $back->assertRedirect('/datasets/' . $id . '?err=nothing_to_export');
        $this->get('/datasets/' . $id . '?err=nothing_to_export')->assertOk()->assertSee(RowsOut::NOTHING);

        // A row, not complete: Complete rows only would be an empty file too; the export of the rows found goes on.
        $part = $this->svc->createCustomDataset(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'Dentists in Casablanca',
            [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string']])->id;
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow('c0ffee00c0ffee00', $part, 1, ['name' => 'Dr Partial', 'phone' => ''],
            ['host' => 'rows.example', 'url' => 'https://rows.example/c'], [], 80, 'pending', null, 'c0ffee00c0ffee00'));
        $this->assertBusy($this->get('/datasets/' . $part . '/export?format=csv&complete=1'), RowsOut::NOTHING, 'complete only, none complete');
        $this->get('/datasets/' . $part . '/export?format=csv')->assertOk()->assertSee('Dr Partial');
    }

    public function test_during_a_run_with_rows_export_and_share_go_on(): void
    {
        $id = SearchStates::running($this->svc, $this->tmpDir);
        $csv = $this->get('/datasets/' . $id . '/export?format=csv')->assertOk();
        $csv->assertSee('Clinic A')->assertSee('Clinic B');
        $this->assertStringContainsString('attachment', $csv->getHeader('Content-Disposition'));
        $this->get('/datasets/' . $id . '/export?format=tsv')->assertOk()->assertSee('Clinic A');
        $this->hx('/datasets/' . $id . '/share')->assertOk()->assertSee('/s/');
        $this->assertCount(1, $this->links($id));
        $this->assertSame('running', $this->search($id)['status']);
    }

    public function test_a_column_added_while_a_plan_waits_for_review_draws_the_plan_card_again_beside_its_toast(): void
    {
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $r = $this->hx('/datasets/' . $id . '/schema', ['column_menu' => 'add', 'name' => 'Email', 'type' => 'string'])->assertOk();
        $events = json_decode($r->getHeader('HX-Trigger'), true);
        $this->assertIsArray($events, $r->getHeader('HX-Trigger'));
        $this->assertArrayHasKey('sj:feed-stale', $events, 'the feed, and the plan card in it, is drawn again');
        $this->assertArrayHasKey('sj:toast', $events, 'the toast still says it');
        $this->assertContains('Email', array_column($this->svc->getDataset($id)->schema, 'name'));
    }
}
