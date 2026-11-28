<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Clock;
use App\Lib\Harvester\Attribution\PageLayout as Attribution;
use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The user's marks on single cells (DatasetRow::cellMarks): set, cleared, and kept through
 * merges. Every cell mark (MarkReason::CELL) takes the value out of the row: out of its fields
 * (so out of the export, the coverage and the dedup key) and, with the field sources that gave
 * it, out of its field sources (so it forms no merge key). Both are kept in the mark, as its
 * history (`removed`, `sources`), and put back when the mark is cleared. A wrong column can move
 * the value, with its sources, into an empty column of a compatible type (`moved_to`); clearing
 * moves it back.
 *
 * A merge never brings a marked value back, in any format: a typed contact column compares by
 * its comparable key (Attribution\PageLayout::valueKey, the column's kind kept in the mark),
 * anything else by its text. A different value that arrives takes the cell, and the mark no
 * longer applies to it (`stale`), while it still keeps the old value out.
 */
final class CellMarks
{
    private const CONTACT_TYPES = ['phone', 'email', 'url'];

    /**
     * The row with $column marked $code ('clear': unmarked). $kind is the column's kind
     * (SchemaFields::kind); $moveTo an empty column a wrong column's value moves to.
     */
    public static function mark(DatasetRow $row, string $column, string $code, string $text = '', ?int $now = null, string $kind = '', ?string $moveTo = null): DatasetRow
    {
        [$fields, $sources, $marks] = self::undo($row->fields, $row->fieldSources, $row->cellMarks, $column);
        if ($code !== 'clear') {
            $value = self::blank($fields[$column] ?? null) ? null : trim((string) $fields[$column]);
            $entry = ['code' => $code, 'text' => mb_substr(trim($text), 0, 300), 'value' => $value, 'at' => $now ?? Clock::now(), 'kind' => $kind];
            if ($value !== null) {
                [$gone, $kept] = self::split((array) ($sources[$column] ?? []), $value, $kind);
                unset($fields[$column], $sources[$column]);
                if ($kept !== []) { $sources[$column] = $kept; }
                $entry['removed'] = $value;
                $entry['sources'] = $gone;
                if ($moveTo !== null && $moveTo !== $column && self::blank($fields[$moveTo] ?? null)) {
                    $fields[$moveTo] = $value;
                    $sources[$moveTo] = array_merge((array) ($sources[$moveTo] ?? []), $gone);
                    $entry['moved_to'] = $moveTo;
                }
            }
            $marks[$column] = $entry;
        }
        return $row->with(['fields' => $fields, 'fieldSources' => $sources, 'cellMarks' => $marks]);
    }

    /**
     * $next (a merge's result) with the cell marks of the rows it came from (the first row's win
     * on a column both marked), and no value they removed.
     */
    public static function keep(DatasetRow $next, DatasetRow ...$from): DatasetRow
    {
        $marks = [];
        foreach (array_reverse($from) as $r) {
            $marks = array_replace($marks, $r->cellMarks);
        }
        if ($marks === [] && $next->cellMarks === []) {
            return $next;
        }
        $fields = $next->fields;
        $sources = $next->fieldSources;
        foreach ($marks as $col => $m) {
            $removed = isset($m['removed']) ? (string) $m['removed'] : null;
            if ($removed === null) { continue; }
            $kind = (string) ($m['kind'] ?? '');
            if (!self::blank($fields[$col] ?? null)) {
                if (self::same((string) $fields[$col], $removed, $kind)) {
                    unset($fields[$col]);
                } else {
                    $m['stale'] = true;   // another value took the cell: the mark is about the old one
                }
            }
            [$gone, $kept] = self::split((array) ($sources[$col] ?? []), $removed, $kind);
            if ($gone !== []) {
                $m['sources'] = self::union((array) ($m['sources'] ?? []), $gone);
                if ($kept === []) { unset($sources[$col]); } else { $sources[$col] = $kept; }
            }
            $marks[$col] = $m;
        }
        return $next->with(['fields' => $fields, 'fieldSources' => $sources, 'cellMarks' => $marks]);
    }

    /** True when the mark still applies to the cell (a different value has not taken it since). */
    public static function standing(array $mark): bool
    {
        return empty($mark['stale']);
    }

    /** The column's mark taken back: its value and sources restored, a moved value moved back. @return array{0: array, 1: array, 2: array} */
    private static function undo(array $fields, array $sources, array $marks, string $column): array
    {
        $old = is_array($marks[$column] ?? null) ? $marks[$column] : [];
        unset($marks[$column]);
        $removed = isset($old['removed']) ? (string) $old['removed'] : null;
        if ($removed === null) {
            return [$fields, $sources, $marks];
        }
        $kind = (string) ($old['kind'] ?? '');
        $to = (string) ($old['moved_to'] ?? '');
        if ($to !== '' && !self::blank($fields[$to] ?? null) && self::same((string) $fields[$to], $removed, $kind)) {
            unset($fields[$to]);
            [, $kept] = self::split((array) ($sources[$to] ?? []), $removed, $kind);
            if ($kept === []) { unset($sources[$to]); } else { $sources[$to] = $kept; }
        }
        if (self::blank($fields[$column] ?? null)) {
            $fields[$column] = $removed;
            $sources[$column] = self::union((array) ($sources[$column] ?? []), (array) ($old['sources'] ?? []));
        }
        return [$fields, $sources, $marks];
    }

    /** A field's sources split into those that gave $value and the rest. @return array{0: list, 1: list} */
    private static function split(array $entries, string $value, string $kind): array
    {
        $gone = [];
        $kept = [];
        foreach ($entries as $e) {
            if (is_array($e) && self::same((string) ($e['value'] ?? ''), $value, $kind)) { $gone[] = $e; } else { $kept[] = $e; }
        }
        return [$gone, $kept];
    }

    private static function union(array $a, array $b): array
    {
        foreach ($b as $e) {
            if (!in_array($e, $a, true)) { $a[] = $e; }
        }
        return $a;
    }

    /** One value written two ways: a typed contact column by its comparable key, anything else by its text. */
    public static function same(string $a, string $b, string $kind = ''): bool
    {
        $type = explode(':', $kind)[0];
        if (in_array($type, self::CONTACT_TYPES, true)) {
            $ka = Attribution::valueKey($type, $a);
            $kb = Attribution::valueKey($type, $b);
            if ($ka !== '' && $kb !== '') { return $ka === $kb; }
        }
        $n = static fn(string $s): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($s)));
        return $n($a) === $n($b);
    }

    private static function blank(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }
}
