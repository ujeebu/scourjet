<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * A steering store that also keeps the person's own notes beside the profile (Steering\SteeringNotes):
 * saved with the profile they changed, in one write, and marked used when a run starts with them.
 * A store without it (a test's, a replay's) keeps no notes: nothing else changes.
 */
interface SteeringNotesStore
{
    /** @return list<array{id:string, text:string, at:string, run:?int, run_id:?string}> oldest first */
    public function notes(string $datasetId): array;

    /**
     * Saves $p as the search's steering and adds the note $text it was made from, in one write, the note keeping the profile as
     * stored before it (SteeringNotes::add), so deleting it can bring that back. @return array the note
     */
    public function saveWithNote(string $datasetId, SteeringProfile $p, string $text): array;

    /**
     * Takes the note $noteId out (SteeringNotes::delete), in one write: the profile before it comes back too when it is the newest
     * note and the profile is still the one its save wrote; else the profile stays as it is.
     * @return array{note: array, exact: bool}|null the note taken out (exact: the profile before it restored too), null when there is none
     */
    public function deleteNote(string $datasetId, string $noteId): ?array;

    /** Marks every waiting note used by run $run (the engine's run $runId). @return list<array> the notes just marked */
    public function markNotesUsed(string $datasetId, int $run, string $runId): array;

    /** Removes every note (Start over empties the steering they were folded into). */
    public function clearNotes(string $datasetId): void;
}
