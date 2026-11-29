<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{AssistantProvider, RowNotes, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, Workbook};
use App\Test\Support\{FakePolicyLlm, SearchStates};

/**
 * A steering note about one row, from its ✎ on the workbook (operator, 2026-11-29): POST /datasets/{id}/steer with row= and the
 * person's words. It goes the steering path's way (the content check, "Apply this change" while a run goes on, the interpreter,
 * "Your notes"), its words led by the row they are about; the row keeps the note (RowNotes), and the answer puts the row's ✎
 * back filled, out of band, the row itself unchanged. New words replace the note (the old one deleted first, so the new one is
 * read against the steering that leaves); none delete it. A refused note changes nothing, the old one kept. A note deleted from
 * the feed leaves its row too.
 */
final class RowNoteTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private RunService $svc;
    private FakeLlm $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->ai = new FakeLlm();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $this->ai, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm(['private_people' => ['home address']]), $this->tmpDir . '/policy'), false));
        AssistantProvider::set(null);
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function htmx(string $path, array $post = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $post); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** The row's note as posted from its ✎, the interpreter's answer queued (its guidance: the words it was given). */
    private function note(string $id, string $rowId, string $words, array $more = []): \Taphra\Testing\TestResponse
    {
        if ($words !== '') { $this->ai->pushExtract(['guidance' => $words, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]); }
        return $this->htmx('/datasets/' . $id . '/steer', ['row' => $rowId, 'guidance' => $words] + $more);
    }

    private function row(string $id, string $name): DatasetRow
    {
        foreach ($this->svc->rows($id) as $r) { if (($r->fields['name'] ?? '') === $name) { return $r; } }
        throw new \RuntimeException('no row ' . $name);
    }

    /** @return list<string> the search's notes' words, oldest first */
    private function notes(string $id): array { return array_column($this->svc->steeringNotes($id), 'text'); }

    private static function button(string $rowId, string $words): string
    {
        $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<button type="button" id="rn-' . $rowId . '" class="rnote" data-row-note hx-swap-oob="true" aria-label="Note about this row" title="'
            . $h($words !== '' ? $words : 'Note about this row') . '" aria-pressed="' . ($words !== '' ? 'true' : 'false') . '"' . ($words !== '' ? ' data-note="' . $h($words) . '"' : '') . '>';
    }

    public function test_the_note_names_the_row_goes_through_the_interpreter_and_is_kept_on_the_row(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir, 4, 2);
        $row = $this->row($id, 'Clinic 2');
        $before = $row->toArray();
        $html = $this->note($id, $row->id, "  Too far from\nthe center  ")->assertOk()->getBody();

        $text = 'About the row "Clinic 2" (rows.example): Too far from the center';
        $this->assertSame([$text], $this->notes($id), 'a steering note of its own, the row named, the words on one line');
        $this->assertStringContainsString('BLANKET GUIDANCE: ' . $text, $this->ai->lastUserMessage(), 'the interpreter reads it as the steer box\'s note');
        $note = $this->svc->steeringNotes($id)[0];
        $after = $this->row($id, 'Clinic 2');
        $this->assertSame(['id' => $note['id'], 'text' => 'Too far from the center'], RowNotes::of($after), 'the row keeps the note: its id and the words');
        $this->assertSame(array_diff_key($before, ['notes' => 1]), array_diff_key($after->toArray(), ['notes' => 1]), 'nothing else of the row changes');
        $this->assertSame('Too far from the center', Workbook::gridRow($after, Workbook::columns($this->svc->getDataset($id)))['note'], 'the grid and the stream have the words');
        $this->assertArrayNotHasKey('note', Workbook::gridRow($this->row($id, 'Clinic 1'), ['name', 'phone']), 'only on a row with a note');

        // The steering path's answer, its regions, and the row's ✎ filled, out of band: no row comes back.
        $this->assertStringContainsString('<span class="msg ok bare" role="status" data-cmp-ok>', $html);
        $this->assertStringContainsString('<div id="wb-notes" class="notes" hx-swap-oob="true">', $html);
        $this->assertStringContainsString(htmlspecialchars($text, ENT_QUOTES), $html, '"Your notes" has it as written');
        $this->assertStringContainsString(self::button($row->id, 'Too far from the center'), $html);
        $this->assertStringNotContainsString('<tr ', $html);

        // The page draws the ✎ filled with the words, the other rows' empty.
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('id="rn-' . $row->id . '" class="rnote" data-row-note aria-label="Note about this row" title="Too far from the center" aria-pressed="true" data-note="Too far from the center">', $page);
        $other = $this->row($id, 'Clinic 1')->id;
        $this->assertStringContainsString('id="rn-' . $other . '" class="rnote" data-row-note aria-label="Note about this row" title="Note about this row" aria-pressed="false">', $page);
    }

    public function test_new_words_replace_the_note_and_none_delete_it(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir, 3, 2);
        $row = $this->row($id, 'Clinic 1');
        $this->note($id, $row->id, 'Too far')->assertOk();
        $first = $this->svc->steeringNotes($id)[0]['id'];

        // Replaced: the old note deleted ("Your notes"' own deletion, the profile before it back), the new one read and kept.
        $html = $this->note($id, $row->id, 'Too far from the center')->assertOk()->getBody();
        $this->assertSame(['About the row "Clinic 1" (rows.example): Too far from the center'], $this->notes($id));
        $now = RowNotes::of($this->row($id, 'Clinic 1'));
        $this->assertNotSame($first, $now['id']);
        $this->assertSame('Too far from the center', $now['text']);
        $this->assertStringNotContainsString('Too far"', $this->ai->lastUserMessage(), 'read against the steering the old note left: the old words are not in it');
        $this->assertStringContainsString(self::button($row->id, 'Too far from the center'), $html);
        $kept = $this->svc->assistEvents($id);
        $this->assertStringContainsString("Note deleted. Runs from now on don't use it.", end($kept)['message'] ?? '', 'the Log keeps the deletion, as the feed\'s does');

        // No words: the note deleted, nothing read, the ✎ empty again.
        $calls = count($this->ai->calls);
        $html = $this->note($id, $row->id, '')->assertOk()->getBody();
        $this->assertSame([], $this->notes($id));
        $this->assertNull(RowNotes::of($this->row($id, 'Clinic 1')));
        $this->assertSame($calls, count($this->ai->calls), 'a deletion uses no AI');
        $this->assertStringContainsString('<span class="msg ok bare" role="status" data-cmp-ok>Note deleted. Runs from now on don&#039;t use it.</span>', $html);
        $this->assertStringContainsString('<div id="wb-notes" class="notes" hx-swap-oob="true">', $html);
        $this->assertStringContainsString(self::button($row->id, ''), $html);
    }

    public function test_the_content_check_refuses_a_note_and_nothing_changes(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir, 3, 2);
        $row = $this->row($id, 'Clinic 1');
        $html = $this->htmx('/datasets/' . $id . '/steer', ['row' => $row->id, 'guidance' => 'find their home address'])->assertOk()->getBody();
        $this->assertStringContainsString('msg err bare', $html, 'the refusal is said');
        $this->assertStringNotContainsString('data-cmp-ok', $html);
        $this->assertSame([], $this->notes($id));
        $this->assertNull(RowNotes::of($this->row($id, 'Clinic 1')));

        // A refused replacement keeps the note there was: the old one goes only once the new one has passed.
        $this->note($id, $row->id, 'Too far')->assertOk();
        $had = RowNotes::of($this->row($id, 'Clinic 1'));
        $html = $this->htmx('/datasets/' . $id . '/steer', ['row' => $row->id, 'guidance' => 'and their home address'])->assertOk()->getBody();
        $this->assertStringContainsString('msg err bare', $html);
        $this->assertSame(['About the row "Clinic 1" (rows.example): Too far'], $this->notes($id));
        $this->assertSame($had, RowNotes::of($this->row($id, 'Clinic 1')));
    }

    public function test_while_a_run_goes_on_it_asks_first_as_the_steer_box_does(): void
    {
        $id = SearchStates::running($this->svc, $this->tmpDir);
        $row = $this->row($id, 'Clinic A');
        $r = $this->htmx('/datasets/' . $id . '/steer', ['row' => $row->id, 'guidance' => 'Too far'])->assertOk();
        $this->assertSame('#sj-apply', $r->getHeader('HX-Retarget'), '"Apply this change"');
        $this->assertStringContainsString('<h3 id="apply-title">Apply this change</h3>', $r->getBody());
        $this->assertStringNotContainsString('rn-' . $row->id, $r->getBody(), 'nothing changed yet');
        $this->assertSame([], $this->notes($id));

        $html = $this->note($id, $row->id, 'Too far', ['apply' => 'next'])->assertOk()->getBody();
        $this->assertSame(['About the row "Clinic A" (rows.example): Too far'], $this->notes($id));
        $this->assertSame('Too far', RowNotes::of($this->row($id, 'Clinic A'))['text']);
        $this->assertStringContainsString(self::button($row->id, 'Too far'), $html);
    }

    public function test_a_note_deleted_from_the_feed_leaves_its_row(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir, 3, 2);
        $row = $this->row($id, 'Clinic 3');
        $this->note($id, $row->id, 'More like this')->assertOk();
        $noteId = $this->svc->steeringNotes($id)[0]['id'];
        $html = $this->htmx('/datasets/' . $id . '/notes/' . $noteId . '/delete')->assertOk()->getBody();
        $this->assertNull(RowNotes::of($this->row($id, 'Clinic 3')));
        $this->assertStringContainsString(self::button($row->id, ''), $html, 'its ✎ empty again, out of band');
    }

    public function test_an_unknown_or_malformed_row_is_not_found_and_reads_nothing(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir, 2, 2);
        foreach (['0123456789abcdef', '../etc'] as $bad) {
            $this->htmx('/datasets/' . $id . '/steer', ['row' => $bad, 'guidance' => 'Too far'])->assertStatus(404);
        }
        $this->assertSame([], $this->ai->calls);
        $this->assertSame([], $this->notes($id));
    }

    public function test_the_text_names_the_row_by_its_name_and_its_site(): void
    {
        $schema = [['name' => 'rank', 'type' => 'number'], ['name' => 'name', 'type' => 'string', 'role' => 'identity']];
        $row = static fn(array $fields, array $source): DatasetRow => new DatasetRow('r1', 'd1', 1, $fields, $source, [], 80, 'pending', null, 'r1');
        $this->assertSame('About the row "Maido" (maido.example): Fine', RowNotes::text($row(['rank' => 1, 'name' => 'Maido'], ['host' => 'maido.example']), $schema, 'Fine'));
        $this->assertSame('About the row "Maido" (list.example): Fine', RowNotes::text($row(['name' => 'Maido'], ['url' => 'https://list.example/x']), $schema, 'Fine'), 'the page\'s host when no host was kept');
        $this->assertSame('About a row from list.example: Fine', RowNotes::text($row(['rank' => 1], ['host' => 'list.example']), $schema, 'Fine'), 'no name');
        $this->assertSame('About the row "Maido": Fine', RowNotes::text($row(['name' => 'Maido'], []), $schema, 'Fine'), 'no source');
        $long = str_repeat('Long name ', 20);
        $this->assertSame(100, mb_strlen(explode('"', RowNotes::text($row(['name' => $long], []), $schema, 'Fine'))[1]), 'a long name is cut');
        $this->assertSame(RowNotes::MAX, mb_strlen(RowNotes::words(str_repeat('a', 400))));
    }
}
