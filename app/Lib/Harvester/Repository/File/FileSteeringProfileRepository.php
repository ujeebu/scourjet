<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Repository\SteeringNotesStore;
use App\Lib\Harvester\Repository\SteeringProfileRepository;
use App\Lib\Harvester\Steering\SteeringNotes;
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * One JSON file a search: its SteeringProfile, and beside it under `notes` the person's own notes
 * (SteeringNotes). Every write takes the file's lock and keeps the notes as they are now, so a
 * profile the interpreter rewrote (a steer, the marks read at a run's start) never drops a note or
 * its status, and a note is never lost to a run marking the notes at the same moment. A file with
 * no notes is written exactly as before. The newest notes keep the profile before them (SteeringNotes::stored),
 * so a note deleted from the feed can take its profile change back with it (deleteNote).
 */
final class FileSteeringProfileRepository implements SteeringProfileRepository, SteeringNotesStore
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    public function find(string $datasetId): ?SteeringProfile
    {
        $data = $this->read($datasetId);
        return $data === null ? null : SteeringProfile::fromArray($data);
    }

    public function save(string $datasetId, SteeringProfile $p): void
    {
        $this->locked($datasetId, fn(?array $data): array => [$p, SteeringNotes::stored($data['notes'] ?? []), null]);
    }

    public function notes(string $datasetId): array
    {
        return SteeringNotes::clean($this->read($datasetId)['notes'] ?? []);
    }

    public function saveWithNote(string $datasetId, SteeringProfile $p, string $text): array
    {
        return $this->locked($datasetId, static function (?array $data) use ($p, $text): array {
            [$notes, $note] = SteeringNotes::add((array) ($data['notes'] ?? []), $text, SteeringProfile::fromArray($data ?? [])->toArray(), $p->toArray());
            return [$p, $notes, $note];
        });
    }

    public function deleteNote(string $datasetId, string $noteId): ?array
    {
        if (!is_file($this->path($datasetId))) { return null; }
        return $this->locked($datasetId, static function (?array $data) use ($noteId): array {
            $now = SteeringProfile::fromArray($data ?? []);
            $out = SteeringNotes::delete((array) ($data['notes'] ?? []), $noteId, $now->toArray());
            if ($out === null) { return [null, [], null]; }   // no such note: nothing written
            [$notes, $before] = $out;
            $note = current(array_filter(SteeringNotes::clean($data['notes'] ?? []), static fn(array $n): bool => $n['id'] === $noteId));
            return [$before !== null ? SteeringProfile::fromArray($before) : $now, $notes, ['note' => $note, 'exact' => $before !== null]];
        });
    }

    public function markNotesUsed(string $datasetId, int $run, string $runId): array
    {
        if (!is_file($this->path($datasetId))) { return []; }
        return $this->locked($datasetId, static function (?array $data) use ($run, $runId): array {
            [$notes, $marked] = SteeringNotes::markUsed((array) ($data['notes'] ?? []), $run, $runId);
            return [$marked === [] ? null : SteeringProfile::fromArray($data ?? []), $notes, $marked];
        });
    }

    public function clearNotes(string $datasetId): void
    {
        if (!is_file($this->path($datasetId))) { return; }
        $this->locked($datasetId, static fn(?array $data): array => [SteeringProfile::fromArray($data ?? []), [], null]);
    }

    /** The file as stored, null when there is none (or it is unreadable: as before, an empty profile). */
    private function read(string $datasetId): ?array
    {
        $path = $this->path($datasetId);
        if (!file_exists($path)) { return null; }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Under the search's steering lock: $change gets the file as it is now and answers
     * [profile to write (null: write nothing), notes to keep, result].
     */
    private function locked(string $datasetId, \Closure $change): mixed
    {
        $lock = @fopen($this->path($datasetId) . '.lock', 'c');
        if ($lock !== false) { flock($lock, LOCK_EX); }
        try {
            [$profile, $notes, $result] = $change($this->read($datasetId));
            if ($profile instanceof SteeringProfile) {
                AtomicFile::writeJson($this->path($datasetId), $profile->toArray() + ($notes !== [] ? ['notes' => $notes] : []));
            }
            return $result;
        } finally {
            if ($lock !== false) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    private function path(string $datasetId): string
    {
        return $this->baseDir . '/' . $datasetId . '.steering.json';
    }
}
