<?php

namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, SearchStream, Workbook};
use PHPUnit\Framework\TestCase;

/**
 * SearchStream::frames(): the search-level SSE feed behind the workbook (rows, state,
 * activity), network-free.
 */
final class SearchStreamTest extends TestCase
{
    private string $dir;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_sstream_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir);
    }

    protected function tearDown(): void
    {
        $this->rmdir($this->dir);
    }

    private function rmdir(string $path): void
    {
        if (!is_dir($path)) { return; }
        foreach (scandir($path) as $e) {
            if ($e === '.' || $e === '..') { continue; }
            $full = $path . '/' . $e;
            is_dir($full) ? $this->rmdir($full) : unlink($full);
        }
        rmdir($path);
    }

    private function dataset(string $status, string $objective = 'Dentists in Casablanca'): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), $objective, [
            ['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'phone', 'type' => 'string'],
        ]);
        $state = SearchState::fresh([])->with(['status' => $status]);
        $this->svc->updateDataset($ds->id, ['search' => $state->toArray()]);
        return [$ds->id, $state->id];
    }

    private function setStatus(string $dsId, string $status): void
    {
        $s = SearchState::fromArray($this->svc->getDataset($dsId)->search);
        $this->svc->updateDataset($dsId, ['search' => $s->with(['status' => $status])->toArray()]);
    }

    private function row(string $dsId, string $name, int $cycle = 1, string $phone = ''): string
    {
        $id = sprintf('%013x', (int) (microtime(true) * 1e6)) . substr(bin2hex(random_bytes(2)), 0, 3);
        usleep(2);
        (new RowStores($this->dir . '/rows'))->save(new DatasetRow(
            $id, $dsId, $cycle, ['name' => $name, 'phone' => $phone],
            ['host' => 'clinic.example', 'url' => 'https://clinic.example/' . rawurlencode($name)], [], 80, 'pending', null, $id,
        ));
        return $id;
    }

    private function pass(string $dsId, string $runId, ?string $searchId, int $cycle, RunStatus $status = RunStatus::Running): void
    {
        $summary = $searchId !== null ? ['search_id' => $searchId] : [];
        (new FileRunRepository($this->dir . '/runs'))->save(new Run($runId, $dsId, 'pv', $cycle, $status, gmdate('Y-m-d\TH:i:s\Z'), null, $summary, null));
    }

    private function event(string $runId, int $seq, string $message, string $type = 'progress'): void
    {
        (new FileRunEventRepository($this->dir . '/events'))->append(new RunEvent(
            bin2hex(random_bytes(6)), $runId, $seq, '2026-11-10T14:3' . $seq . ':00Z', RunStage::Extract, $type, $message, 0.0, [],
        ));
    }

    /** @return \Generator<string> */
    private function frames(string $dsId, int $rowsAfter = 0, int $eventsAfter = -1, int $maxPolls = 3, ?int $revAfter = null): \Generator
    {
        return SearchStream::frames(
            $this->svc, $dsId, $rowsAfter, $eventsAfter, null,
            static fn(array $wb): string => '<div id="wb-state" data-status="' . $wb['status'] . '"></div>',
            $maxPolls, 0, $revAfter,
        );
    }

    /** Update a stored row in place the way a merge does (RunService::updateRow: next rev). */
    private function updateRow(string $rowId, array $fieldPatch): DatasetRow
    {
        $row = (new RowStores($this->dir . '/rows'))->find($rowId);
        $this->assertNotNull($row);
        return $this->svc->updateRow($row->datasetId, $rowId, static fn(DatasetRow $r) => $r->with(['fields' => array_replace($r->fields, $fieldPatch)]));
    }

    /** @return list<array> decoded frames */
    private function collect(\Generator $g): array
    {
        $out = [];
        foreach ($g as $chunk) { $out[] = json_decode($chunk, true, 512, JSON_THROW_ON_ERROR); }
        return $out;
    }

    private function ofKind(array $frames, string $kind): array
    {
        return array_values(array_filter($frames, static fn(array $f): bool => $f['kind'] === $kind));
    }

    public function test_activity_frames_carry_the_log_line_as_the_log_tab_shows_it(): void
    {
        // Spec 2.4: the live Log rides on the stream: each activity frame carries its line (run number on screen, seq,
        // time, "stage.type", the message the viewer may see, credits, whether it is an error).
        [$id, $sid] = $this->dataset('running');
        $this->pass($id, 'r1', $sid, 3);
        $this->event('r1', 0, 'search: dentists casablanca');
        $this->event('r1', 1, 'discover failed for x.example: HTTP 500 with api_key=9f8e7d6c5b4a3928', 'error');
        $act = $this->ofKind($this->collect($this->frames($id, 0, -1, 1)), 'activity');
        $this->assertCount(2, $act);
        $this->assertSame(['key' => 'r1', 'run' => 3, 'seq' => 0, 'ts' => '2026-11-10T14:30:00Z', 'kind' => 'extract.progress', 'msg' => 'search: dentists casablanca', 'credits' => 0, 'err' => false], $act[0]['log']);   // JSON: credits 0
        $this->assertTrue($act[1]['log']['err']);
        $this->assertStringNotContainsString('9f8e7d6c5b4a3928', $act[1]['log']['msg'], 'made safe as the Log tab is (LogRedactor)');
    }

    public function test_every_redaction_case_reaches_the_live_log_exactly_as_the_tab_shows_it(): void
    {
        // Spec 7.2: every LogRedactorTest case sent through a live frame comes out as the tab shows it (the tab's
        // redactor, LogRedactor::forViewer, on the raw line; at most 4,000 characters).
        [$id, $sid] = $this->dataset('running');
        $this->pass($id, 'r1', $sid, 1);
        $raw = array_merge(array_column(\App\Test\Support\LogSecrets::lines(dirname(__DIR__, 2), dirname(__DIR__, 2) . '/storage', (string) gethostname()), 'line'),
            \App\Test\Support\LogSecrets::ordinary(), [str_repeat('long line ', 600)]);
        $events = new FileRunEventRepository($this->dir . '/events');
        foreach ($raw as $i => $line) {
            $events->append(new RunEvent(bin2hex(random_bytes(6)), 'r1', $i, '2026-11-19T10:00:00Z', RunStage::Extract, 'progress', $line, 0.0, []));
        }
        $tab = \App\Lib\Harvester\Service\LogRedactor::forViewer($this->svc->getDataset($id));
        $live = array_column(array_column($this->ofKind($this->collect($this->frames($id, 0, -1, 1)), 'activity'), 'log'), 'msg');
        $this->assertCount(count($raw), $live);
        foreach ($raw as $i => $line) {
            $this->assertSame(mb_substr(trim($tab->line($line)), 0, SearchStream::LOG_MAX), $live[$i], 'case ' . $i);
        }
    }

    public function test_planning_steps_come_as_log_frames_after_the_clients_cursor(): void
    {
        // Spec 2.4, point 7: no run while it plans; its steps reach the Log as `log` frames, those past plan_after only.
        [$id] = $this->dataset('planning');
        $events = new FileRunEventRepository($this->dir . '/events');
        \App\Lib\Harvester\Service\PlanningLog::note($events, $id, 'tok', 'reading_request');
        \App\Lib\Harvester\Service\PlanningLog::note($events, $id, 'tok', 'choosing_sources');
        $all = SearchStream::frames($this->svc, $id, 0, -1, null, static fn(array $wb): string => '<div id="wb-state"></div>', 1, 0, null, null, null, -1);
        $log = $this->ofKind($this->collect($all), 'log');
        $this->assertSame(['Reading your request', 'Choosing where to look'], array_map(static fn($f) => $f['log']['msg'], $log));
        $this->assertSame([\App\Lib\Harvester\Service\PlanningLog::runId($id), null, 'plan.progress'], [$log[0]['log']['key'], $log[0]['log']['run'], $log[0]['log']['kind']]);
        $after = SearchStream::frames($this->svc, $id, 0, -1, null, static fn(array $wb): string => '<div id="wb-state"></div>', 1, 0, null, null, null, 0);
        $this->assertSame(['Choosing where to look'], array_map(static fn($f) => $f['log']['msg'], $this->ofKind($this->collect($after), 'log')));
        // Without a cursor, from now on: no backlog.
        $now = SearchStream::frames($this->svc, $id, 0, -1, null, static fn(array $wb): string => '<div id="wb-state"></div>', 1, 0);
        $this->assertSame([], $this->ofKind($this->collect($now), 'log'));
    }

    public function test_stream_emits_rows_after_cursor(): void
    {
        [$id] = $this->dataset('done');
        $this->row($id, 'Dr One', 1, '1');
        $this->row($id, 'Dr Two', 1);
        $third = $this->row($id, 'Dr Three', 2, '3');

        $rows = $this->ofKind($this->collect($this->frames($id, 2)), 'rows');
        $this->assertCount(1, $rows);
        $this->assertCount(1, $rows[0]['rows']);
        $r = $rows[0]['rows'][0];
        $this->assertSame($third, $r['id']);
        $this->assertSame(['Dr Three', '3'], $r['cells']);
        $this->assertTrue($r['complete']);
        $this->assertSame('https://clinic.example/Dr%20Three', $r['source_url']);
        $this->assertSame('clinic.example', $r['source_host']);

        // From zero, every row arrives in insertion order.
        $all = $this->ofKind($this->collect($this->frames($id, 0)), 'rows');
        $this->assertSame(['Dr One', 'Dr Two', 'Dr Three'], array_map(static fn($r) => $r['cells'][0], $all[0]['rows']));
        $this->assertFalse($all[0]['rows'][1]['complete']);
    }

    public function test_stream_picks_up_rows_that_arrive_while_open(): void
    {
        [$id] = $this->dataset('running');
        $this->row($id, 'Dr One');
        $g = $this->frames($id, 1, -1, 5);

        $first = json_decode($g->current(), true);
        $this->assertSame('state', $first['kind']);   // nothing new yet: only the initial state
        $this->row($id, 'Dr Late');
        $this->setStatus($id, 'done');
        $g->next();

        $rest = [];
        while ($g->valid()) { $rest[] = json_decode($g->current(), true); $g->next(); }
        $rows = $this->ofKind($rest, 'rows');
        $this->assertSame('Dr Late', $rows[0]['rows'][0]['cells'][0]);
    }

    public function test_the_live_runs_new_rows_come_as_they_are_found_and_again_whenever_they_change(): void
    {
        // A self-hosted install's library search: its run's line said "0 new rows so far" while the table showed 3, then 4.
        [$id, $sid] = $this->dataset('running');
        $this->row($id, 'Earlier result', 1);
        $this->pass($id, 'r2', $sid, 2);
        $this->row($id, 'Leeszaal Noord', 2);
        $g = $this->frames($id, 0, -1, 4);
        $frames = [json_decode($g->current(), true)];
        $g->next();
        while ($g->valid() && count($this->ofKind($frames, 'run_rows')) < 1) { $frames[] = json_decode($g->current(), true); $g->next(); }
        $this->assertSame([['kind' => 'run_rows', 'run' => 'r2', 'rows' => 1]], $this->ofKind($frames, 'run_rows'), 'the run going on: its own rows only');

        $this->row($id, 'Leeszaal Zuid', 2);
        $this->row($id, 'Leeszaal Plein', 2);
        $rest = [];
        while ($g->valid()) { $rest[] = json_decode($g->current(), true); $g->next(); }
        $this->assertSame([['kind' => 'run_rows', 'run' => 'r2', 'rows' => 3]], $this->ofKind($rest, 'run_rows'), 'said again once it changed, once');
    }

    public function test_row_ids_sort_in_creation_order(): void
    {
        $ids = [];
        for ($i = 0; $i < 2000; $i++) { $ids[] = RunService::newRowId(); }
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        $this->assertSame($ids, $sorted, 'ids generated later must sort later (the row cursor relies on it)');
        $this->assertCount(2000, array_unique($ids));
        foreach ($ids as $id) { $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $id); }
    }

    public function test_stream_asks_for_a_reload_when_rows_were_cleared(): void
    {
        [$id] = $this->dataset('running');
        $this->row($id, 'Only one left');
        $frames = $this->collect($this->frames($id, 5));
        $this->assertSame([['kind' => 'reload'], ['kind' => 'done', 'status' => 'running']], $frames);
    }

    /** The stream held to the columns the page's header shows ($columnsSig, Workbook::headSig). */
    private function framesFor(string $dsId, ?string $columnsSig, int $rowsAfter = 0, int $maxPolls = 3): \Generator
    {
        return SearchStream::frames($this->svc, $dsId, $rowsAfter, -1, null,
            static fn(array $wb): string => '<div id="wb-state" data-status="' . $wb['status'] . '"></div>', $maxPolls, 0, columnsSig: $columnsSig);
    }

    public function test_stream_asks_for_a_reload_when_the_columns_are_not_the_ones_the_header_shows(): void
    {
        // A page opened while the search planned: no columns yet. The planner wrote them since.
        [$id] = $this->dataset('running');
        $planning = $this->svc->getDataset($id);
        $opened = Workbook::headSig($this->svc->patchDataset($id, static fn(): array => ['schema' => []]));
        $this->svc->patchDataset($id, static fn(): array => ['schema' => $planning->schema]);
        $this->row($id, 'Dr One', 1, '1');
        $this->assertSame([['kind' => 'reload'], ['kind' => 'done', 'status' => 'running']], $this->collect($this->framesFor($id, $opened)),
            'no row is streamed under a header that has no names for its values');

        // Columns as the header shows them: the rows stream, no reload.
        $now = Workbook::headSig($this->svc->getDataset($id));
        $frames = $this->collect($this->framesFor($id, $now));
        $this->assertSame([], $this->ofKind($frames, 'reload'));
        $this->assertSame(['Dr One', '1'], $this->ofKind($frames, 'rows')[0]['rows'][0]['cells']);

        // A pass adds the request's own column, and one is hidden elsewhere: either is a new header.
        $this->svc->patchDataset($id, static fn($d): array => ['schema' => [...$d->schema, ['name' => 'specialty', 'type' => 'string']]]);
        $this->assertSame('reload', $this->collect($this->framesFor($id, $now, 1))[0]['kind']);
        $added = Workbook::headSig($this->svc->getDataset($id));
        $this->assertNotSame($now, $added);
        $this->svc->patchDataset($id, static fn($d): array => ['output' => $d->output + ['hidden_columns' => ['phone']]]);
        $this->assertSame('reload', $this->collect($this->framesFor($id, $added, 1))[0]['kind']);

        // A change the header does not show (a column's check) is no new header.
        $hidden = Workbook::headSig($this->svc->getDataset($id));
        $this->svc->patchDataset($id, static fn($d): array => ['schema' => array_map(static fn(array $f): array => $f + ['validator' => 'phone:MA'], $d->schema)]);
        $this->assertSame($hidden, Workbook::headSig($this->svc->getDataset($id)));

        // A client that does not say which columns it shows is not held to them.
        $this->assertSame([], $this->ofKind($this->collect($this->framesFor($id, null)), 'reload'));
    }

    public function test_the_headers_signature_is_the_one_the_page_renders(): void
    {
        [$id] = $this->dataset('running');
        $ds = $this->svc->getDataset($id);
        $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mode = 'head';
        $hasRuns = true;
        ob_start();
        include APP_VIEW_PATH . '/dataset/_column_menu.tpl.php';
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('<tr class="letters" data-sig="' . Workbook::headSig($ds) . '">', $html,
            'the stream compares the same value the header carries (or a page would reload for ever)');
    }

    public function test_stream_treats_a_transient_bad_read_as_no_change(): void
    {
        [$id] = $this->dataset('running');
        $file = $this->dir . '/datasets/' . $id . '.json';
        $g = $this->frames($id, 0, -1, 4);
        $this->assertSame('state', json_decode($g->current(), true)['kind']);

        file_put_contents($file, '{"id": "' . $id . '", "na');   // a torn / truncated record
        $logged = ini_set('error_log', '/dev/null');
        try {
            $rest = [];
            for ($g->next(); $g->valid(); $g->next()) { $rest[] = json_decode($g->current(), true); }
        } finally {
            ini_set('error_log', (string) $logged);
        }
        // Not "stopped" (which would tell the client the search ended): the bad polls are
        // no-change polls, and the stream ends with the last status it knew, so the client reconnects.
        $this->assertSame([['kind' => 'done', 'status' => 'running']], $rest);
    }

    public function test_stream_emits_state_frame_on_status_change(): void
    {
        [$id] = $this->dataset('running');
        $g = $this->frames($id, 0, -1, 10);

        $first = json_decode($g->current(), true);
        $this->assertSame('state', $first['kind']);
        $this->assertSame('running', $first['status']);
        $this->assertStringContainsString('data-status="running"', $first['html']);

        $this->setStatus($id, 'waiting');
        $g->next();
        $rest = [];
        while ($g->valid()) { $rest[] = json_decode($g->current(), true); $g->next(); }

        $states = $this->ofKind($rest, 'state');
        $this->assertCount(1, $states, 'one state frame per change');
        $this->assertSame('waiting', $states[0]['status']);
        $this->assertStringContainsString('data-status="waiting"', $states[0]['html']);
        $this->assertSame(['kind' => 'done', 'status' => 'waiting'], end($rest));
    }

    public function test_stream_does_not_repeat_state_frame_without_change(): void
    {
        [$id] = $this->dataset('running');
        $frames = $this->collect($this->frames($id, 0, -1, 4));
        $this->assertCount(1, $this->ofKind($frames, 'state'));
        // maxPolls exhausted while still running: a done frame carrying the live status, so
        // the client knows to reconnect rather than treat the search as finished.
        $this->assertSame(['kind' => 'done', 'status' => 'running'], end($frames));
    }

    public function test_stream_ends_when_search_not_active(): void
    {
        foreach (['paused', 'waiting', 'done', 'stopped'] as $status) {
            [$id] = $this->dataset($status);
            $frames = $this->collect($this->frames($id, 0, -1, 50));
            $this->assertSame('state', $frames[0]['kind'], $status);
            $this->assertSame(['kind' => 'done', 'status' => $status], end($frames), $status);
            $this->assertCount(2, $frames, $status . ': ends after the first poll');
        }
    }

    public function test_stream_only_emits_rows_of_its_own_dataset(): void
    {
        [$a] = $this->dataset('done', 'Search A');
        [$b] = $this->dataset('running', 'Search B');
        $this->row($a, 'A row');
        $this->row($b, 'B row 1');
        $this->row($b, 'B row 2');

        $framesA = $this->collect($this->frames($a));
        $names = [];
        foreach ($this->ofKind($framesA, 'rows') as $f) { foreach ($f['rows'] as $r) { $names[] = $r['cells'][0]; } }
        $this->assertSame(['A row'], $names);
        foreach ($this->ofKind($framesA, 'state') as $s) { $this->assertSame('done', $s['status']); }

        $this->setStatus($b, 'done');
        $names = [];
        foreach ($this->ofKind($this->collect($this->frames($b)), 'rows') as $f) { foreach ($f['rows'] as $r) { $names[] = $r['cells'][0]; } }
        $this->assertSame(['B row 1', 'B row 2'], $names);
    }

    public function test_stream_activity_only_from_this_searchs_passes(): void
    {
        [$id, $searchId] = $this->dataset('done');
        $this->pass($id, 'oldpass', 'an-earlier-search', 1, RunStatus::Complete);
        $this->event('oldpass', 0, 'reading the old search');
        $this->pass($id, 'pass1', $searchId, 2);
        $this->event('pass1', 0, 'reading clinic websites');
        $this->event('pass1', 1, 'checking phone numbers');

        $act = $this->ofKind($this->collect($this->frames($id)), 'activity');
        $this->assertSame(['reading clinic websites', 'checking phone numbers'], array_column($act, 'text'));
        $this->assertSame('pass1', $act[0]['run']);
        $this->assertSame(1, $act[1]['seq']);
        $this->assertNotEmpty($act[1]['ts']);

        // events_after is a cursor into the current pass.
        $act = $this->ofKind($this->collect($this->frames($id, 0, 0)), 'activity');
        $this->assertSame(['checking phone numbers'], array_column($act, 'text'));
    }

    public function test_a_notice_reads_in_plain_words_in_the_stream_and_the_running_activity_line(): void
    {
        [$id, $searchId] = $this->dataset('running');
        $this->pass($id, 'pass1', $searchId, 1);
        $this->event('pass1', 0, 'Ujeebu rate limit: waiting 60s', 'notice');

        $frames = $this->collect($this->frames($id));
        $act = $this->ofKind($frames, 'activity');
        $this->assertSame('Paused for 60s: Ujeebu is limiting requests', $act[0]['text']);
        $state = (new \App\Lib\Harvester\Service\Workbook($this->svc))->snapshot($id)['state'];
        $this->assertSame('Paused for 60s: Ujeebu is limiting requests', $state['activity']);
    }

    public function test_insert_and_update_bump_rev(): void
    {
        $exec = new class implements \App\Lib\Harvester\Service\RunExecutor {
            public function execute(\App\Lib\Harvester\Domain\Dataset $d, \App\Lib\Harvester\Domain\PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onRow(['name' => 'Dr One', 'phone' => ''], ['url' => 'https://list-a.example/page/1']);
                $onRow(['name' => 'Dr Two', 'phone' => '+1 555 0102'], ['host' => 'list-b.example', 'url' => 'https://list-b.example/x']);
                return ['credits' => 0.0];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string'],
        ]);
        $pv = new \App\Lib\Harvester\Domain\PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']],
            \App\Lib\Harvester\Domain\PlanStatus::Draft, [], [], [], null, null);
        (new \App\Lib\Harvester\Repository\File\FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->startRun($ds->id);

        // Each insert takes the next rev; the row rev holds the latest (stats.rev mirrors it at
        // the end of the pass).
        $rows = \App\Lib\Harvester\Service\Workbook::arrivalOrder($svc->rows($ds->id));
        $this->assertCount(2, $rows);
        [$one, $two] = $rows;
        $this->assertSame([1, 2], [$one->rev, $two->rev]);
        $this->assertSame(2, $svc->rowRev($ds->id));
        $this->assertSame(2, $svc->getDataset($ds->id)->stats['rev']);
        $this->assertNull($one->updatedAt);

        // Provenance fills sources and the per-field sources of non-empty fields.
        $this->assertSame('list-a.example', $one->sources[0]['host']);
        $this->assertSame('https://list-a.example/page/1', $one->sources[0]['url']);
        $this->assertSame(['name'], array_keys($one->fieldSources), 'empty fields have no source');
        $this->assertSame('Dr One', $one->fieldSources['name'][0]['value']);
        $this->assertSame('list-a.example', $one->fieldSources['name'][0]['host']);
        $this->assertSame('+1 555 0102', $two->fieldSources['phone'][0]['value']);
        $this->assertSame('list-b.example', $two->fieldSources['phone'][0]['host']);
        $this->assertNotSame('', $two->fieldSources['phone'][0]['at']);

        // An in-place update takes the next rev and records updatedAt; the row stays one row.
        $u = $svc->updateRow($ds->id, $one->id, static fn(DatasetRow $r) => $r->with(['fields' => ['name' => 'Dr One', 'phone' => '+1 555 0101']]));
        $this->assertSame(3, $u->rev);
        $this->assertNotNull($u->updatedAt);
        $this->assertSame(3, $svc->rowRev($ds->id));
        $stored = (new RowStores($this->dir . '/rows'))->find($one->id);
        $this->assertSame(3, $stored->rev);
        $this->assertSame('+1 555 0101', $stored->fields['phone']);
        $this->assertCount(2, $svc->rows($ds->id));

    }

    public function test_rev_survives_a_stale_dataset_write_and_a_new_process(): void
    {
        [$id] = $this->dataset('running');
        $one = $this->row($id, 'Dr One');
        $this->row($id, 'Dr Two');
        $this->updateRow($one, ['phone' => '+1 555 0101']);
        $before = $this->updateRow($one, ['phone' => '+1 555 0111'])->rev;   // the highest rev so far
        $this->assertSame(2, $before);

        // An unlocked writer puts back an older stats copy (as a column edit or a stats
        // reconcile racing a pass could), then the next pass runs in a fresh process.
        $stale = $this->svc->getDataset($id)->with(['stats' => ['rows' => 2, 'rev' => 0]]);
        (new \App\Lib\Harvester\Repository\File\FileDatasetRepository($this->dir . '/datasets'))->save($stale);
        $fresh = RunServiceFactory::fileBacked($this->dir);
        $after = $fresh->updateRow($id, $one, static fn(DatasetRow $r) => $r->with(['fields' => ['name' => 'Dr One', 'phone' => '+1 555 0199']]));
        $this->assertGreaterThan($before, $after->rev);

        // A client whose cursor is at the previous maximum still receives it.
        $updates = $this->ofKind($this->collect($this->frames($id, 2, -1, 1, $before)), 'row_updates');
        $this->assertCount(1, $updates);
        $this->assertSame($one, $updates[0]['rows'][0]['id']);
        $this->assertSame('+1 555 0199', $updates[0]['rows'][0]['cells'][1]);
        $this->assertSame($after->rev, $updates[0]['rev']);
    }

    public function test_row_inserts_do_not_write_the_dataset_per_row(): void
    {
        // Dataset record writes during one pass of $n rows: the row rev lives in the row
        // repository, so the count must not grow with the rows.
        $writes = function (int $n): int {
            $dir = $this->dir . '/w' . $n;
            $datasets = new class(new \App\Lib\Harvester\Repository\File\FileDatasetRepository($dir . '/ds')) implements \App\Lib\Harvester\Repository\DatasetRepository {
                public int $saves = 0;
                public function __construct(private \App\Lib\Harvester\Repository\DatasetRepository $inner) {}
                public function save(\App\Lib\Harvester\Domain\Dataset $d): void { $this->saves++; $this->inner->save($d); }
                public function find(string $id): ?\App\Lib\Harvester\Domain\Dataset { return $this->inner->find($id); }
                public function allFor(string $workspaceId): array { return $this->inner->allFor($workspaceId); }
                public function delete(string $id): void { $this->inner->delete($id); }
            };
            $exec = new class($n) implements \App\Lib\Harvester\Service\RunExecutor {
                public function __construct(private int $n) {}
                public function execute(\App\Lib\Harvester\Domain\Dataset $d, \App\Lib\Harvester\Domain\PlanVersion $p, callable $onEvent, callable $onRow): array
                {
                    for ($i = 0; $i < $this->n; $i++) { $onRow(['name' => "Row {$i}"], ['url' => "https://list.example/p/{$i}"]); }
                    return ['credits' => 0.0];
                }
            };
            $plans = new \App\Lib\Harvester\Repository\File\FilePlanVersionRepository($dir . '/pv');
            $svc = RunServiceFactory::compose(
                templates: new \App\Lib\Harvester\Service\ConfigTemplateStore(), datasets: $datasets, plans: $plans,
                feasibility: new \App\Lib\Harvester\Port\Default\HeuristicFeasibilityEstimator(), cost: new \App\Lib\Harvester\Port\Default\PricingCostEstimator(1.0),
                runs: new FileRunRepository($dir . '/runs'), runEvents: new FileRunEventRepository($dir . '/events'), rows: new RowStores($dir . '/rows'),
                scorer: new \App\Lib\Harvester\Port\Default\CoverageScorer(), classifier: new \App\Lib\Harvester\Port\Default\RuleSourceClassifier(), executor: $exec,
            );
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
            $pv = new \App\Lib\Harvester\Domain\PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']],
                \App\Lib\Harvester\Domain\PlanStatus::Draft, [], [], [], null, null);
            $plans->save($pv);
            $svc->approvePlan($pv->id);
            $datasets->saves = 0;
            $svc->startRun($ds->id);
            $this->assertCount($n, $svc->rows($ds->id));
            $this->assertSame($n, $svc->rowRev($ds->id));
            $this->assertSame($n, $svc->getDataset($ds->id)->stats['rev'], 'stats.rev mirrors the row rev after the pass');
            return $datasets->saves;
        };
        $few = $writes(5);
        $many = $writes(500);
        $this->assertSame($few, $many, 'dataset writes per pass do not depend on the row count');
        $this->assertLessThanOrEqual(5, $many);
    }

    public function test_stream_emits_row_updates_after_rev(): void
    {
        [$id] = $this->dataset('running');
        $one = $this->row($id, 'Dr One');
        $this->row($id, 'Dr Two');
        $this->updateRow($one, ['phone' => '+1 555 0101']);   // rev 1

        // A client at rev 0 that has both rows gets the updated row, and no new rows.
        $frames = $this->collect($this->frames($id, 2, -1, 1, 0));
        $updates = $this->ofKind($frames, 'row_updates');
        $this->assertCount(1, $updates);
        $this->assertSame(1, $updates[0]['rev']);
        $this->assertCount(1, $updates[0]['rows']);
        $this->assertSame($one, $updates[0]['rows'][0]['id']);
        $this->assertSame(['Dr One', '+1 555 0101'], $updates[0]['rows'][0]['cells']);
        $this->assertTrue($updates[0]['rows'][0]['complete']);
        $this->assertSame([], $this->ofKind($frames, 'rows'));

        // A client already at rev 1 gets nothing; without a rev cursor there is no backlog.
        $this->assertSame([], $this->ofKind($this->collect($this->frames($id, 2, -1, 1, 1)), 'row_updates'));
        $this->assertSame([], $this->ofKind($this->collect($this->frames($id, 2, -1, 1)), 'row_updates'));

        // While open, an update is sent once and the cursor moves past it.
        $g = $this->frames($id, 2, -1, 4, 1);
        $seen = [];
        foreach ($g as $chunk) {
            $f = json_decode($chunk, true);
            if ($f['kind'] === 'state') { $this->updateRow($one, ['name' => 'Dr One Jr']); }   // rev 2, after poll 1
            if ($f['kind'] === 'row_updates') { $seen[] = $f; }
        }
        $this->assertCount(1, $seen);
        $this->assertSame(2, $seen[0]['rev']);
        $this->assertSame('Dr One Jr', $seen[0]['rows'][0]['cells'][0]);
    }

    public function test_count_cursor_unchanged_by_updates(): void
    {
        [$id] = $this->dataset('done');
        $one = $this->row($id, 'Dr One');
        $two = $this->row($id, 'Dr Two');
        $this->updateRow($one, ['phone' => '+1 555 0101']);   // rev 1
        $three = $this->row($id, 'Dr Three');
        $this->updateRow($three, ['phone' => '+1 555 0103']); // rev 2: a row the client hasn't got yet

        // Updates never add rows: the client's 2 rows plus the 1 new one is still the count.
        $frames = $this->collect($this->frames($id, 2, -1, 3, 0));
        $this->assertSame([], $this->ofKind($frames, 'reload'));
        $updates = $this->ofKind($frames, 'row_updates');
        $this->assertCount(1, $updates);
        $this->assertSame([$one], array_column($updates[0]['rows'], 'id'), 'only rows inside the count cursor are updates');
        $rows = $this->ofKind($frames, 'rows');
        $this->assertCount(1, $rows);
        $this->assertSame([$three], array_column($rows[0]['rows'], 'id'), 'a row past the cursor arrives as a new row, updated');
        $this->assertSame('+1 555 0103', $rows[0]['rows'][0]['cells'][1]);
        $this->assertSame(2, $rows[0]['rev']);

        $ids = array_map(static fn($r) => $r->id, (new \App\Lib\Harvester\Service\Workbook($this->svc))->rows($id));
        $this->assertSame([$one, $two, $three], $ids, 'arrival order is unchanged by updates');
    }

    /** A row saved under a given id (what RunService::newRowId made once, so the case is fixed). */
    private function rowWithId(string $dsId, string $id, string $name): string
    {
        (new \App\Lib\Harvester\Repository\File\FileRowRepository($this->dir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, ['name' => $name, 'phone' => ''],
            ['host' => 'clinic.example', 'url' => 'https://clinic.example/'], [], 80, 'pending', null, $id,
        ));
        return $id;
    }

    /**
     * Row ids are hex, and some are digits around one "e": PHP reads "6605187966e21654" as the
     * number 6605187966 x 10^21654, and `<=>` compares two numeric strings as numbers. Arrival order
     * must compare ids as strings, or such a row sorts after every later row: the count cursor then
     * re-sends a row the client has and never sends the new one. These are the three ids of a
     * failing run (the second one numeric with an exponent).
     */
    public function test_arrival_order_compares_row_ids_as_text_even_when_php_reads_them_as_numbers(): void
    {
        [$id] = $this->dataset('running');
        $a = $this->rowWithId($id, '6605187966da4d1b', 'Dr A');
        $b = $this->rowWithId($id, '6605187966e21654', 'Dr B');
        $c = $this->rowWithId($id, '6605187967251591', 'Dr C');
        $this->assertTrue(is_numeric($b) && is_numeric($c), 'the case needs ids PHP reads as numbers');

        $ids = array_map(static fn($r) => $r->id, (new \App\Lib\Harvester\Service\Workbook($this->svc))->rows($id));
        $this->assertSame([$a, $b, $c], $ids, 'rows sort in the order their ids were made');

        $rows = $this->ofKind($this->collect($this->frames($id, 2, -1, 1)), 'rows');
        $this->assertSame([$c], array_column(array_merge(...array_column($rows, 'rows')), 'id'), 'past the cursor: only the new row');

        // With a merge's tombstone in the list (SearchStream sorts rows and tombstones together).
        $t = '6605187966e00001';
        file_put_contents($this->dir . '/rows/' . $id . '/.tombstones.json', json_encode([$t => ['merged_into' => $a, 'rev' => 1, 'cycle' => 1]]));
        $rows = $this->ofKind($this->collect($this->frames($id, 3, -1, 1, 1)), 'rows');
        $this->assertSame([$c], array_column(array_merge(...array_column($rows, 'rows')), 'id'), 'the tombstone keeps its place before the new row');
    }
}
