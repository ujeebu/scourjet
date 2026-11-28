<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Clock;

/**
 * The person's own steering notes, each as they wrote it, with whether a run has used it yet:
 * the "Your notes" list on the workbook. A note is folded into the search's SteeringProfile when
 * it is saved (the interpreter reads it); it waits until a run starts with that profile, then it
 * reads "Used in run N" (N the run's number on screen: the engine's cycle).
 *
 * Kept beside the profile in the search's steering data, under `notes` (a search saved before
 * notes existed has none: an empty list, nothing to migrate). The profile itself, the part the
 * engine reads, never carries them, so a run and its recording are unchanged by them.
 *
 * A note: {id, text, at (ISO time it was saved), run (null while it waits), run_id}. As stored, the UNDO_KEPT newest also keep
 * what deleting them needs (delete()): `before`, the profile as stored before the note was folded in, and `after`, the
 * fingerprint of the profile its save wrote. clean() reads a note without them, as the page and the pass read it.
 */
final class SteeringNotes
{
    /** The most notes kept on a search; the oldest used ones leave first. */
    public const KEPT = 50;

    /** The newest notes that keep the profile before them, so the newest can be deleted with the profile it changed. */
    public const UNDO_KEPT = 10;

    /**
     * The notes as stored, made safe to read: lists only, each with an id and text.
     *
     * @return list<array{id:string, text:string, at:string, run:?int, run_id:?string}>
     */
    public static function clean(mixed $notes): array
    {
        $out = [];
        foreach (is_array($notes) ? $notes : [] as $n) {
            if (!is_array($n) || !is_string($n['id'] ?? null) || trim((string) ($n['text'] ?? '')) === '') { continue; }
            $out[] = [
                'id' => $n['id'],
                'text' => (string) $n['text'],
                'at' => (string) ($n['at'] ?? ''),
                'run' => isset($n['run']) && is_numeric($n['run']) ? (int) $n['run'] : null,
                'run_id' => isset($n['run_id']) && is_string($n['run_id']) ? $n['run_id'] : null,
            ];
        }
        return $out;
    }

    /**
     * The notes as stored: clean()'s, each with its snapshot (before, after) where it has a whole one. A store writes these.
     *
     * @return list<array<string, mixed>>
     */
    public static function stored(mixed $notes): array
    {
        $out = [];
        foreach (is_array($notes) ? $notes : [] as $n) {
            $read = self::clean([$n]);
            if ($read === []) { continue; }
            $whole = is_array($n['before'] ?? null) && is_string($n['after'] ?? null) && preg_match('/^[0-9a-f]{32}$/', $n['after']) === 1;
            $out[] = $read[0] + ($whole ? ['before' => $n['before'], 'after' => $n['after']] : []);
        }
        return $out;
    }

    /**
     * $notes with a new waiting note of $text added at the end. The oldest used notes leave
     * once more than KEPT are kept; a waiting note never does. $before and $after: the profile as
     * stored before the note was folded in, and the profile its save writes (toArray), kept with
     * it on the UNDO_KEPT newest notes (delete()).
     *
     * @return array{0: list<array>, 1: array} the notes as stored, then the note added as clean() reads it
     */
    public static function add(array $notes, string $text, ?array $before = null, ?array $after = null): array
    {
        $note = ['id' => bin2hex(random_bytes(6)), 'text' => trim($text), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'run' => null, 'run_id' => null];
        $notes = [...self::stored($notes), $note + ($before !== null && $after !== null ? ['before' => $before, 'after' => self::fingerprint($after)] : [])];
        while (count($notes) > self::KEPT) {
            $i = array_key_first(array_filter($notes, static fn(array $n): bool => $n['run'] !== null));
            if ($i === null) { break; }
            array_splice($notes, $i, 1);
        }
        $notes = array_values($notes);
        foreach (array_keys($notes) as $i) {
            if ($i < count($notes) - self::UNDO_KEPT) { unset($notes[$i]['before'], $notes[$i]['after']); }
        }
        return [$notes, $note];
    }

    /**
     * The notes without $noteId, and the profile to restore: `before` when the note is the newest, has it, and the profile is
     * still the one its save wrote (`after`); else null (the profile stays: the note's words go, the rules it added stay). Null
     * for the whole when there is no such note.
     *
     * @param array<string, mixed> $profileNow the profile as stored now (SteeringProfile::toArray)
     * @return array{0: list<array>, 1: ?array}|null
     */
    public static function delete(array $notes, string $noteId, array $profileNow): ?array
    {
        $notes = self::stored($notes);
        $at = array_search($noteId, array_column($notes, 'id'), true);
        if ($at === false) { return null; }
        $note = $notes[$at];
        $restore = $at === array_key_last($notes) && isset($note['before'], $note['after']) && hash_equals($note['after'], self::fingerprint($profileNow))
            ? $note['before'] : null;
        array_splice($notes, $at, 1);
        return [array_values($notes), $restore];
    }

    /** The fingerprint of a profile as stored (SteeringProfile::toArray), read back as its JSON reads. @param array<string, mixed> $profile */
    public static function fingerprint(array $profile): string
    {
        $read = json_decode((string) json_encode($profile), true);
        return md5((string) json_encode(SteeringProfile::fromArray(is_array($read) ? $read : [])->toArray()));
    }

    /**
     * Every waiting note marked as used by run $run ($runId the engine's run id).
     *
     * @return array{0: list<array>, 1: list<array>} the notes as stored, then the ones just marked as clean() reads them
     */
    public static function markUsed(array $notes, int $run, string $runId): array
    {
        $marked = [];
        $notes = self::stored($notes);
        foreach ($notes as $i => $n) {
            if ($n['run'] !== null) { continue; }
            $notes[$i]['run'] = $run;
            $notes[$i]['run_id'] = $runId;
            $marked[] = self::clean([$notes[$i]])[0];
        }
        return [$notes, $marked];
    }

    /** The notes' texts as the person wrote them, oldest first. @param list<array> $notes @return list<string> */
    public static function texts(array $notes): array
    {
        return array_values(array_map(static fn(array $n): string => $n['text'], self::clean($notes)));
    }

    /** @return list<array> the notes no run has used yet */
    public static function waiting(array $notes): array
    {
        return array_values(array_filter(self::clean($notes), static fn(array $n): bool => $n['run'] === null));
    }

    /** A note's status in words: "Waiting for the next run" or "Used in run 4". */
    public static function status(array $note): string
    {
        return ($note['run'] ?? null) === null ? 'Waiting for the next run' : 'Used in run ' . (int) $note['run'];
    }

    /**
     * The Log's first line of a run that starts with notes: "Started with your note: “…”" (each
     * note cut at 160 characters, so the line stays readable; the list has them whole).
     *
     * @param list<array> $notes the notes the run starts with
     */
    public static function startLine(array $notes): string
    {
        $quoted = array_map(static function (array $n): string {
            $t = trim((string) preg_replace('/\s+/u', ' ', (string) $n['text']));
            return '“' . (mb_strlen($t) > 160 ? rtrim(mb_substr($t, 0, 159)) . '…' : $t) . '”';
        }, $notes);
        return (count($notes) === 1 ? 'Started with your note: ' : 'Started with your ' . count($notes) . ' notes: ') . implode('; ', $quoted);
    }
}
