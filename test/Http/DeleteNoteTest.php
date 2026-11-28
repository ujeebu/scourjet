<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileSteeringProfileRepository};
use App\Lib\Harvester\Service\{AssistantProvider, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Test\Support\{FakePolicyLlm, SearchStates};

/**
 * A note deleted from the feed (spec item 17, its third part): POST /datasets/{id}/notes/{noteId}/delete, behind a confirm, from
 * "Delete note" on every note in the feed (the exchange that saved it and a note saved some other way). The answer says what
 * the deletion did: the profile before it restored (exact), or the note's words gone while the rules it added stay; while the run
 * that used it goes on, that run goes on as it is; a note deleted already says so. It comes with the state's regions that name
 * the notes, and the feed keeps the words marked "Deleted", the line it said after them, with no button. The deletion is kept on
 * the search's log, never the server's: no message was sent, nothing counted or charged.
 */
final class DeleteNoteTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private const EXACT = "Note deleted. Runs from now on don't use it.";
    private const RULES_STAY = 'Note deleted. Its words leave the row check. A rule it added to the search stays: Start over clears them all.';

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
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm(), $this->tmpDir . '/policy'), false));
        AssistantProvider::set(null);
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function htmx(string $path, array $post = []): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $post)->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function feed(string $id): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->get('/datasets/' . $id . '/feed')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** A note sent from the prompt (the steering path reads it: its answer queued here). @return string its id */
    private function say(string $id, string $note): string
    {
        $this->ai->pushExtract(['guidance' => $note, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $this->htmx('/datasets/' . $id . '/assist', ['text' => $note]);
        $notes = $this->svc->steeringNotes($id);
        return (string) end($notes)['id'];
    }

    private function deleteNote(string $id, string $noteId): string
    {
        return $this->htmx('/datasets/' . $id . '/notes/' . $noteId . '/delete');
    }

    private static function text(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES);
    }

    public function test_the_newest_note_goes_exactly_and_the_feed_keeps_its_words_marked_deleted(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $a = $this->say($id, 'Only keep rows with a website');
        $b = $this->say($id, 'Skip chains');
        $feed = $this->feed($id);
        foreach ([$a, $b] as $n) {
            $this->assertStringContainsString('action="/datasets/' . $id . '/notes/' . $n . '/delete"', $feed, 'each note in the feed has Delete note');
        }
        $this->assertStringContainsString('aria-label="Delete note: Skip chains"', $feed);
        $this->assertStringContainsString('data-confirm="Runs from now on won&#039;t use it. Its words stay here, marked deleted." data-confirm-title="Delete this note?" data-confirm-ok="Delete" data-confirm-cancel="Keep it"', $feed);
        $sent = count($this->svc->assistAll());

        $html = $this->deleteNote($id, $b);
        $this->assertStringContainsString('<p class="cc-sys" role="status" data-cc-reply="note_deleted"><span class="dot" aria-hidden="true"></span><span dir="auto">' . self::EXACT . '</span></p>', self::text($html));
        foreach (['<div id="wb-notes" class="notes" hx-swap-oob="true">', '<span id="wb-steer-n" hx-swap-oob="true">', '<div id="wb-chips" class="cc-cmds" role="group" aria-label="Commands, free" hx-swap-oob="true">',
            '<section id="wb-ready" class="card ready-card ready-line" hx-swap-oob="true"'] as $region) {
            $this->assertStringContainsString($region, $html, 'the regions that name the notes come with it');
        }
        $this->assertStringContainsString('Find more · uses your 1 new note', $html, 'one note waits now');
        $this->assertSame(['Only keep rows with a website'], array_column($this->svc->steeringNotes($id), 'text'));

        $feed = $this->feed($id);
        $this->assertStringContainsString('<span class="cc-chip deleted" data-note-id="' . $b . '">Deleted</span>', $feed);
        $this->assertStringNotContainsString('/notes/' . $b . '/delete', $feed, 'its button goes');
        $this->assertStringContainsString('/notes/' . $a . '/delete', $feed);
        $this->assertStringContainsString(self::EXACT, self::text($feed), 'what it said stays in the feed');
        $this->assertSame($sent, count($this->svc->assistAll()), 'not a message: the server\'s log has nothing of it');
        $kept = $this->svc->assistEvents($id);
        $this->assertSame('“Skip chains” ' . self::EXACT, end($kept)['message'], 'the Log says it under You');
    }

    public function test_an_older_note_loses_its_words_and_the_rules_it_added_stay(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $a = $this->say($id, 'Only keep rows with a website');
        $this->say($id, 'Skip chains');
        $this->assertStringContainsString(self::RULES_STAY, self::text($this->deleteNote($id, $a)));
        $this->assertSame(['Skip chains'], array_column($this->svc->steeringNotes($id), 'text'));
        $this->assertSame('Skip chains', $this->svc->steeringProfile($id)?->guidance, 'the profile as it is');
    }

    public function test_while_the_run_that_used_it_goes_on_that_run_goes_on_as_it_is(): void
    {
        $id = SearchStates::running($this->svc, $this->tmpDir);
        $this->svc->saveSteering($id, new SteeringProfile('Skip chains'), 'Skip chains');
        $run2 = $this->svc->runs($id)[0];
        $this->assertSame(2, $run2->cycle);
        (new FileSteeringProfileRepository($this->tmpDir . '/steering'))->markNotesUsed($id, 2, $run2->id);   // run 2 started with it
        $note = $this->svc->steeringNotes($id)[0];
        $this->assertStringContainsString("Note deleted. Run 2 goes on as it is, and later runs don't use it.", self::text($this->deleteNote($id, $note['id'])));
        $this->assertSame([], $this->svc->steeringNotes($id));
    }

    public function test_a_note_saved_some_other_way_has_its_own_delete_and_stays_in_the_feed_marked_deleted(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $long = 'Only keep rows with a website and a phone number and an address in the city';
        $this->svc->saveSteering($id, new SteeringProfile($long), $long);
        $note = $this->svc->steeringNotes($id)[0];
        $feed = $this->feed($id);
        $this->assertStringContainsString('aria-label="Delete note: ' . mb_substr($long, 0, 60) . '"', $feed, 'its first 60 characters');
        $this->assertStringContainsString('/notes/' . $note['id'] . '/delete', $feed);

        $this->assertStringContainsString(self::EXACT, self::text($this->deleteNote($id, $note['id'])));
        $feed = self::text($this->feed($id));
        $this->assertStringContainsString('<p class="cc-you" dir="auto"><span class="sr-only">You: </span>' . $long . '</p>', $feed, 'its words stay');
        $this->assertStringContainsString('<span class="cc-chip deleted">Deleted</span>', $feed);
        $this->assertStringNotContainsString('/notes/' . $note['id'] . '/delete', $feed);
        $this->assertSame([], $this->svc->steeringNotes($id));
        $this->assertSame('', $this->svc->steeringProfile($id)?->guidance, 'the profile before it');
    }

    public function test_a_note_deleted_already_says_so_and_keeps_nothing(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $a = $this->say($id, 'Skip chains');
        $this->deleteNote($id, $a);
        $kept = count($this->svc->assistEvents($id));
        $this->assertStringContainsString('That note was deleted already.', $this->deleteNote($id, $a));
        $this->assertSame($kept, count($this->svc->assistEvents($id)));
    }

    public function test_without_htmx_the_page_comes_back_and_a_malformed_id_is_not_found(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $a = $this->say($id, 'Skip chains');
        $this->post('/datasets/' . $id . '/notes/' . $a . '/delete')->assertRedirect('/datasets/' . $id);
        $this->assertSame([], $this->svc->steeringNotes($id));
        $this->post('/datasets/' . $id . '/notes/not-a-note!/delete')->assertNotFound();
    }
}
