<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A row's targeted-read attempts, one record per field, one entry per way the field was read
 * (its `via` tag), kept in the row's notes:
 *
 *     notes.attempts = {field: {via: {read?: searchKey, failed?: searchKey}}}
 *
 * - `read`: the search in which a page was read for the field;
 * - `failed`: the search in which a read for it failed (the read was paid for but gave no page).
 *
 * The two ways read it differently:
 * - via `fill` (gap fill) is per search: a field is tried once per search (`read` is the current
 *   search), and a failed read is retried once in that search (a second failure counts as read);
 * - via `detail` (the detail phase) holds across searches: a field read on its detail page is
 *   never read there again, and a failed read is retried once, ever; via `reveal` (the detail
 *   page revealed: its hidden values clicked into view) likewise.
 *
 * Rows saved by earlier builds kept the same facts in three notes: `fill_tried` and
 * `fill_failed` (field => search id) and `detail_tried` (field => `read` | `failed`). They are
 * folded in on read, and replaced by `attempts` on the row's next write.
 */
final class AttemptRecord
{
    public const NOTE = 'attempts';

    public const FILL = 'fill';
    public const DETAIL = 'detail';
    /** A page reveal of the row's detail page (clicked controls): held across searches like `detail`. */
    public const REVEAL = 'reveal';
    /** The column fill (Engine\Fill\ColumnFill, the parked column_fill): per search, as `fill`. */
    public const COLUMN = 'column';

    public const READ = 'read';
    public const FAILED = 'failed';

    /** The notes earlier builds kept the attempts in. */
    private const LEGACY = ['fill_tried', 'fill_failed', 'detail_tried'];

    /**
     * The row's attempts, old notes folded in.
     *
     * @return array<string, array<string, array{read?: string, failed?: string}>> field => via => entry
     */
    public static function of(DatasetRow $row): array
    {
        return self::fromNotes($row->notes);
    }

    /** @return array<string, array<string, array{read?: string, failed?: string}>> */
    public static function fromNotes(array $notes): array
    {
        $out = [];
        foreach ((array) ($notes['fill_tried'] ?? []) as $f => $key) {
            $out[(string) $f][self::FILL][self::READ] = (string) $key;
        }
        foreach ((array) ($notes['fill_failed'] ?? []) as $f => $key) {
            $out[(string) $f][self::FILL][self::FAILED] = (string) $key;
        }
        foreach ((array) ($notes['detail_tried'] ?? []) as $f => $state) {
            // The old detail marks named no search: an empty key stands for "some search".
            $out[(string) $f][self::DETAIL][$state === self::FAILED ? self::FAILED : self::READ] = '';
        }
        foreach ((array) ($notes[self::NOTE] ?? []) as $f => $vias) {
            foreach ((array) $vias as $via => $entry) {
                $e = [];
                foreach ([self::READ, self::FAILED] as $k) {
                    if (isset($entry[$k]) && is_scalar($entry[$k])) {
                        $e[$k] = (string) $entry[$k];
                    }
                }
                $out[(string) $f][(string) $via] = $e;
            }
        }
        return $out;
    }

    /**
     * Where $field stands via $via, whatever the search: `read` once a page was read for it,
     * `failed` after a failed read not yet followed by one, null when never tried.
     */
    public static function state(DatasetRow $row, string $field, string $via): ?string
    {
        $e = self::of($row)[$field][$via] ?? [];
        return isset($e[self::READ]) ? self::READ : (isset($e[self::FAILED]) ? self::FAILED : null);
    }

    /**
     * The notes with attempts recorded in search $key: $read lists the fields a page was read
     * for, $failed those whose read failed. A failure that repeats one already recorded (in the
     * same search via fill or column; ever via detail) counts as the field's read: that was its attempt.
     * The old notes are folded into `attempts` and dropped.
     *
     * @param list<string> $read
     * @param list<string> $failed
     */
    public static function record(array $notes, string $via, string $key, array $read, array $failed): array
    {
        if ($read === [] && $failed === [] && array_intersect_key($notes, array_flip(self::LEGACY)) === []) {
            return $notes;
        }
        $all = self::fromNotes($notes);
        foreach ($read as $f) {
            $all[$f][$via][self::READ] = $key;
        }
        foreach ($failed as $f) {
            $e = $all[$f][$via] ?? [];
            $again = in_array($via, [self::FILL, self::COLUMN], true) ? ($e[self::FAILED] ?? null) === $key : isset($e[self::FAILED]);
            if ($again) {
                $all[$f][$via][self::READ] = $key;
            } else {
                $all[$f][$via][self::FAILED] = $key;
            }
        }
        $notes = array_diff_key($notes, array_flip(self::LEGACY));
        if ($all !== []) {
            $notes[self::NOTE] = $all;
        }
        return $notes;
    }
}
