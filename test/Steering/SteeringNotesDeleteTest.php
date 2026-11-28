<?php
namespace App\Test\Steering;

use App\Lib\Harvester\Repository\File\FileSteeringProfileRepository;
use App\Lib\Harvester\Steering\{SteeringNotes, SteeringProfile};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * A note deleted from the feed (spec item 17, its third part). Each note keeps the profile as stored before it was folded in
 * (before) and the fingerprint of the profile its save wrote (after), on the UNDO_KEPT newest notes. Deleting the newest note
 * while the profile is still the one its save wrote brings the profile before it back (exact); any other note, one saved
 * before this release (no before), or a profile written since (the marks read at a run's start) leaves the profile as it is:
 * the note's words leave the row check, the rules it added stay. A plain save and a run marking the notes keep the snapshots.
 */
final class SteeringNotesDeleteTest extends TestCase
{
    private string $dir;
    private FileSteeringProfileRepository $repo;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_notes_delete_');
        $this->repo = new FileSteeringProfileRepository($this->dir);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_notes_delete_');
    }

    private static function profile(string $guidance, array $exclude = []): SteeringProfile
    {
        return new SteeringProfile($guidance, array_map(static fn(string $c): array => ['field' => 'name', 'contains' => $c], $exclude));
    }

    /** @return array<string, mixed> the search's steering file as stored */
    private function stored(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/d.steering.json'), true);
    }

    public function test_the_newest_note_is_deleted_and_the_profile_before_it_comes_back(): void
    {
        $p1 = self::profile('first', ['chain']);
        $p2 = self::profile('second', ['chain', 'agency']);
        $a = $this->repo->saveWithNote('d', $p1, 'a');
        $b = $this->repo->saveWithNote('d', $p2, 'b');
        $this->assertSame(['id', 'text', 'at', 'run', 'run_id'], array_keys($b), 'the note as the page reads it');

        $out = $this->repo->deleteNote('d', $b['id']);
        $this->assertSame([$b, true], [$out['note'] ?? null, $out['exact'] ?? null]);
        $this->assertSame($p1->toArray(), $this->repo->find('d')?->toArray());
        $this->assertSame(['a'], array_column($this->repo->notes('d'), 'text'));

        $out = $this->repo->deleteNote('d', $a['id']);
        $this->assertSame([$a, true], [$out['note'] ?? null, $out['exact'] ?? null]);
        $this->assertSame(SteeringProfile::empty()->toArray(), $this->repo->find('d')?->toArray(), 'the empty profile it started from');
        $this->assertSame([], $this->repo->notes('d'));
        $this->assertArrayNotHasKey('notes', $this->stored(), 'a file with no notes left is written as one with none');

        $this->assertNull($this->repo->deleteNote('d', $a['id']), 'deleted already');
        $this->assertNull($this->repo->deleteNote('none', $a['id']), 'no steering at all');
    }

    public function test_an_older_note_loses_its_words_and_its_rules_stay(): void
    {
        $p1 = self::profile('first', ['chain']);
        $p2 = self::profile('second', ['chain', 'agency']);
        $a = $this->repo->saveWithNote('d', $p1, 'a');
        $b = $this->repo->saveWithNote('d', $p2, 'b');

        $out = $this->repo->deleteNote('d', $a['id']);
        $this->assertSame([$a, false], [$out['note'] ?? null, $out['exact'] ?? null]);
        $this->assertSame($p2->toArray(), $this->repo->find('d')?->toArray(), 'its rules stay');
        $this->assertSame(['b'], array_column($this->repo->notes('d'), 'text'));
        // The newest is still exactly undone: back to the profile before it, the older note's rules in it.
        $this->assertTrue($this->repo->deleteNote('d', $b['id'])['exact'] ?? null);
        $this->assertSame($p1->toArray(), $this->repo->find('d')?->toArray());
    }

    public function test_a_note_saved_before_this_release_loses_its_words(): void
    {
        $old = self::profile('from before', ['chain'])->toArray();
        $note = ['id' => 'a1b2c3d4e5f6', 'text' => 'Skip chains', 'at' => '2026-11-01T10:00:00Z', 'run' => 1, 'run_id' => 'r1'];
        file_put_contents($this->dir . '/d.steering.json', json_encode($old + ['notes' => [$note]], JSON_PRETTY_PRINT));

        $out = $this->repo->deleteNote('d', 'a1b2c3d4e5f6');
        $this->assertSame([$note, false], [$out['note'] ?? null, $out['exact'] ?? null]);
        $this->assertSame($old, $this->repo->find('d')?->toArray(), 'the profile as it was');
        $this->assertSame([], $this->repo->notes('d'));
    }

    public function test_a_profile_changed_since_is_kept(): void
    {
        $a = $this->repo->saveWithNote('d', self::profile('first'), 'a');
        $b = $this->repo->saveWithNote('d', self::profile('second', ['agency']), 'b');
        $marks = self::profile('read from the marks', ['agency', 'directory']);
        $this->repo->save('d', $marks);   // the marks read at a run's start rewrote it

        $out = $this->repo->deleteNote('d', $b['id']);
        $this->assertSame([$b, false], [$out['note'] ?? null, $out['exact'] ?? null]);
        $this->assertSame($marks->toArray(), $this->repo->find('d')?->toArray());
        $this->assertSame([$a['id']], array_column($this->repo->notes('d'), 'id'));
    }

    public function test_a_plain_save_and_a_run_marking_the_notes_keep_the_snapshots(): void
    {
        $p1 = self::profile('first', ['chain']);
        $this->repo->saveWithNote('d', $p1, 'a');
        $b = $this->repo->saveWithNote('d', self::profile('second', ['chain', 'agency']), 'b');
        $this->repo->markNotesUsed('d', 1, 'r1');
        $this->repo->save('d', self::profile('second', ['chain', 'agency']));   // written again, the same

        $this->assertSame([1, 1], array_column($this->repo->notes('d'), 'run'));
        $out = $this->repo->deleteNote('d', $b['id']);
        $this->assertSame([1, true], [$out['note']['run'] ?? null, $out['exact'] ?? null]);
        $this->assertSame($p1->toArray(), $this->repo->find('d')?->toArray());
    }

    public function test_the_snapshot_is_kept_on_the_ten_newest_notes_only(): void
    {
        $this->assertSame(10, SteeringNotes::UNDO_KEPT);
        $ids = [];
        for ($i = 1; $i <= 12; $i++) { $ids[] = $this->repo->saveWithNote('d', self::profile('note ' . $i), 'n' . $i)['id']; }
        $notes = $this->stored()['notes'];
        $this->assertCount(12, $notes);
        foreach ($notes as $k => $n) {
            $kept = $k >= 2;
            $this->assertSame([$kept, $kept], [isset($n['before']), isset($n['after'])], 'note ' . ($k + 1));
        }
        $this->assertSame('note 2', $notes[2]['before']['guidance'], 'the third note keeps the profile the second wrote');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $notes[11]['after']);
        // The pass and the page read the notes as before.
        $this->assertSame(['id', 'text', 'at', 'run', 'run_id'], array_keys($this->repo->notes('d')[11]));
    }

    public function test_delete_reads_the_notes_as_given(): void
    {
        $p0 = self::profile('before')->toArray();
        $p1 = self::profile('after', ['chain'])->toArray();
        [$notes, $note] = SteeringNotes::add([], 'a', $p0, $p1);
        $this->assertSame([[], $p0], SteeringNotes::delete($notes, $note['id'], $p1), 'the newest, the profile its save wrote: the profile before it');
        $this->assertSame([[], null], SteeringNotes::delete($notes, $note['id'], self::profile('other')->toArray()), 'a profile written since: kept');
        $this->assertNull(SteeringNotes::delete($notes, 'nope', $p1));
        $this->assertNull(SteeringNotes::delete([], 'nope', []));
    }
}
