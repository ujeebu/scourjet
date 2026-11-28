<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Service\{ActivityFeed, RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Steering\{SteeringNotes, SteeringProfile};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The person's steering notes (operator feedback 2026-11-18, spec 6.1): a note saved from the steer box is kept as written
 * beside the profile it changed, waits for the next run, and is marked used by the run that starts with it, whose first
 * Log line names it. Every rewrite of the profile keeps the notes; a fill-only run leaves them waiting; a search saved
 * before notes existed has none and is written as before; Start over deletes them with the steering.
 */
final class SteeringNotesTest extends TestCase
{
    private string $dir;
    private FakeLlm $llm;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_notes_');
        $this->llm = new FakeLlm();
        // Runs execute inline here, with no row: what a run does with its notes happens before it reads anything.
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, $this->llm, $exec, false);   // false: inline, no worker process
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_notes_');
    }

    private function seed(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        return $ds->id;
    }

    /** The steer box's save: the interpreter reads the note (its answer queued here), then the profile is saved with it. */
    private function steer(string $id, string $note, array $exclude = []): void
    {
        $this->llm->pushExtract(['guidance' => $note, 'exclude_rules' => $exclude, 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $this->svc->steer($id, $note);
    }

    private function repo(): FileSteeringProfileRepository
    {
        return new FileSteeringProfileRepository($this->dir . '/steering');
    }

    /** @return list<array> the run's events, oldest first */
    private function events(string $runId): array
    {
        return array_map(static fn($e) => $e->toArray(), $this->svc->runEvents($runId));
    }

    public function test_a_saved_note_waits_then_the_run_that_starts_with_it_marks_it_and_names_it_first(): void
    {
        $id = $this->seed();
        $this->steer($id, 'Only include rows with a website');

        $notes = $this->svc->steeringNotes($id);
        $this->assertCount(1, $notes);
        $this->assertSame('Only include rows with a website', $notes[0]['text'], 'kept as written');
        $this->assertNull($notes[0]['run']);
        $this->assertSame('Waiting for the next run', SteeringNotes::status($notes[0]));
        $this->assertSame('Only include rows with a website', $this->repo()->find($id)?->guidance, 'the profile the run reads holds it');

        $run = $this->svc->startRun($id);
        $this->assertSame(1, $run->cycle);
        $notes = $this->svc->steeringNotes($id);
        $this->assertSame([1, $run->id], [$notes[0]['run'], $notes[0]['run_id']], 'marked used by the run that started with it');
        $this->assertSame('Used in run 1', SteeringNotes::status($notes[0]));

        $first = $this->events($run->id)[0] ?? null;
        $this->assertNotNull($first, 'the run wrote its first line');
        $this->assertSame(['plan', 'notice', 'Started with your note: “Only include rows with a website”'], [$first['stage'], $first['type'], $first['message']],
            "the run's first Log line names the note it started with");
        $this->assertSame([$notes[0]['id']], $first['metrics']['steer_notes']);
        // Activity says it too, in the person's own words.
        $this->assertSame('Started with your note: “Only include rows with a website”', ActivityFeed::lines([$first])[0]['text'] ?? null);

        // A second note waits for the next run; the first stays used by run 1. The next run names only the new one.
        $this->steer($id, 'Skip results outside the requested area');
        $this->assertSame([1, null], array_column($this->svc->steeringNotes($id), 'run'));
        $next = $this->svc->startRun($id);
        $this->assertSame(2, $next->cycle);
        $this->assertSame([1, 2], array_column($this->svc->steeringNotes($id), 'run'));
        $this->assertSame('Started with your note: “Skip results outside the requested area”', $this->events($next->id)[0]['message']);

        // A run with no new note says nothing of notes.
        $third = $this->svc->startRun($id);
        foreach ($this->events($third->id) as $e) {
            $this->assertStringNotContainsString('your note', (string) $e['message']);
        }
    }

    public function test_every_rewrite_of_the_profile_keeps_the_notes_and_what_used_them(): void
    {
        $id = $this->seed();
        $this->steer($id, 'Skip chains', [['field' => 'name', 'contains' => 'chain']]);
        $this->svc->startRun($id);
        $this->steer($id, 'Prefer official sites over directories');

        // The interpreter rewrites the whole profile from what it answers: the notes are not in its answer.
        $this->assertSame('Prefer official sites over directories', $this->repo()->find($id)?->guidance);
        $this->assertSame(['Skip chains', 'Prefer official sites over directories'], array_column($this->svc->steeringNotes($id), 'text'));
        $this->assertSame([1, null], array_column($this->svc->steeringNotes($id), 'run'));

        // A save of the profile alone (the marks read at a run's start, a feedback apply) keeps them as they are.
        $this->svc->saveSteering($id, new SteeringProfile('rewritten by the marks'));
        $this->assertSame('rewritten by the marks', $this->repo()->find($id)?->guidance);
        $this->assertSame([1, null], array_column($this->svc->steeringNotes($id), 'run'));
        // The profile the engine reads never carries them.
        $this->assertArrayNotHasKey('notes', $this->repo()->find($id)->toArray());
    }

    public function test_a_run_that_only_fills_columns_leaves_the_notes_waiting(): void
    {
        $id = $this->seed();
        $this->steer($id, 'Only include rows with a website');
        $fill = $this->svc->startRun($id, null, ['phone']);
        $this->assertSame([null], array_column($this->svc->steeringNotes($id), 'run'), 'a fill reads no new rows: the note still waits');
        foreach ($this->events($fill->id) as $e) {
            $this->assertStringNotContainsString('your note', (string) $e['message']);
        }
    }

    public function test_a_search_saved_before_notes_has_none_and_its_file_is_written_as_before(): void
    {
        $id = $this->seed();
        $path = $this->dir . '/steering/' . $id . '.steering.json';
        $old = ['guidance' => 'from before', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
        file_put_contents($path, json_encode($old, JSON_PRETTY_PRINT));

        $this->assertSame([], $this->svc->steeringNotes($id), 'no notes, nothing to migrate');
        $this->assertSame('from before', $this->repo()->find($id)?->guidance);
        $this->svc->saveSteering($id, SteeringProfile::fromArray($old));
        $this->assertSame(json_encode($old, JSON_PRETTY_PRINT), file_get_contents($path), 'a profile with no notes is written exactly as before');
        // A run with no note marks nothing and writes nothing.
        $this->assertSame([], $this->repo()->markNotesUsed($id, 1, 'r1'));
        $this->assertSame(json_encode($old, JSON_PRETTY_PRINT), file_get_contents($path));
    }

    public function test_start_over_deletes_the_notes_with_the_steering_they_were_folded_into(): void
    {
        $id = $this->seed();
        $this->steer($id, 'Skip chains');
        $this->svc->startOver($id);
        $this->assertSame([], $this->svc->steeringNotes($id));
        $this->assertSame('', $this->repo()->find($id)?->guidance);
    }

    public function test_the_notes_helpers(): void
    {
        [$notes, $a] = SteeringNotes::add([], '  First note  ');
        [$notes, $b] = SteeringNotes::add($notes, 'Second');
        $this->assertSame('First note', $a['text']);
        $this->assertNotSame($a['id'], $b['id']);
        [$notes, $marked] = SteeringNotes::markUsed($notes, 4, 'run-4');
        $this->assertSame([$a['id'], $b['id']], array_column($marked, 'id'));
        $this->assertSame([], SteeringNotes::waiting($notes));
        $this->assertSame('Started with your 2 notes: “First note”; “Second”', SteeringNotes::startLine($marked));
        $long = str_repeat('word ', 60);
        $this->assertSame(1 + 160 + 1, mb_strlen(SteeringNotes::startLine([['text' => $long]])) - mb_strlen('Started with your note: '), 'a long note is cut in the line, kept whole in the list');
        // Bad data reads as no note.
        $this->assertSame([], SteeringNotes::clean([['text' => 'no id'], 'x', ['id' => 'i', 'text' => '  ']]));
        // Waiting notes are never dropped to keep the list short; the oldest used ones are.
        $many = [];
        for ($i = 0; $i < SteeringNotes::KEPT; $i++) { [$many] = SteeringNotes::add($many, 'n' . $i); }
        [$many] = SteeringNotes::markUsed($many, 1, 'r');
        [$many] = SteeringNotes::add($many, 'newest');
        $this->assertCount(SteeringNotes::KEPT, $many);
        $this->assertSame('n1', $many[0]['text']);
        $this->assertSame('newest', end($many)['text']);
    }
}
