<?php
namespace App\Lib\Harvester\Service\Marks;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Service\{DatasetRecords, RunService};

/**
 * The person's latest mark, which they can take back for a while (spec item 22): "2 rows cut · Undo". One record a search,
 * kept as stats.mark_undo and replaced by the next mark: what each row was before (its state, reason, code and the note that
 * tags the person's reason) and the state the mark gave it, or for a cell the mark it had before. Undo puts back each row whose
 * state is still the mark's, exactly as it was, and leaves a row that changed since (another tab, a later mark); the reason
 * the picker gives right after a mark is part of that mark (Undo goes back past both); a cell mark
 * is taken back as Clear mark does it (or a Clear mark by the mark it cleared). Only the latest mark, once, within WINDOW
 * seconds; the record then says how it went ("undone"), for the line that follows it.
 *
 * The record: {id: 'mu_' . 12 hex, mark, count, rows: [{id, state, reason, code, mark_note, after}], cell: ?{row, column,
 * before}, digest (a row mark: stats.marks_digest when it was made), at, undone?: {restored, of}}. Once a run has read the
 * marks (ReviewWorkflow::interpretMarksIfChanged moves the digest), they are the search's rules: Undo is refused, and the
 * line says to restore rows from the Cut view.
 */
final class MarkUndo
{
    public const WINDOW = 600;   // seconds a mark can be undone
    private const KEY = 'mark_undo';

    public function __construct(private readonly DatasetRecords $records, private readonly RunService $svc) {}

    /**
     * A row mark: $before as ReviewWorkflow::markRowsWithBefore gives it, $after row id => the state the mark gave it. Only the
     * rows whose state it changed are the mark's (cutting 5 rows of which 2 were cut already is "3 rows cut"). A mark that
     * changed no row's state is the reason the picker gives right after a mark (the same rows marked the same again): it
     * belongs to that mark, whose record stays, its window from now, so Undo goes back past both; any other such mark leaves
     * the latest record as it is. The latest record is read and replaced under the dataset's record lock.
     * @param list<array> $before @param array<string, string> $after
     * @return array the record kept ([] when none)
     */
    public function record(string $datasetId, string $mark, array $before, array $after): array
    {
        $rows = [];
        $same = [];
        foreach ($before as $b) {
            $id = (string) ($b['id'] ?? '');
            if (!isset($after[$id])) { continue; }
            if ((string) $b['state'] === (string) $after[$id]) { $same[] = $id; continue; }
            $rows[] = ['id' => $id, 'state' => (string) $b['state'], 'reason' => $b['reason'] ?? null, 'code' => $b['code'] ?? null,
                'mark_note' => $b['mark_note'] ?? null, 'after' => (string) $after[$id]];
        }
        $kept = [];
        $this->records->patch($datasetId, function (Dataset $d) use ($mark, $rows, $same, &$kept): array {
            if ($rows !== []) {
                $kept = $this->fresh(['mark' => $mark, 'count' => count($rows), 'rows' => $rows, 'cell' => null,
                    'digest' => (string) ($d->stats['marks_digest'] ?? '')]);
            } else {
                $prev = $this->current($d);
                $folds = $prev !== null && !isset($prev['undone']) && ($prev['cell'] ?? null) === null && $prev['mark'] === $mark && $same !== []
                    && array_diff($same, array_column((array) $prev['rows'], 'id')) === [];
                if (!$folds) { return []; }
                $kept = array_replace($prev, ['at' => Clock::now()]);
            }
            return ['stats' => array_replace($d->stats, [self::KEY => $kept])];
        });
        return $kept;
    }

    /**
     * A cell mark ($code a cell reason, or 'clear'): $before the cell's mark before it ({code, text, moved_to}), null for none.
     * @param ?array{code: string, text?: string, moved_to?: string} $before
     */
    public function recordCell(string $datasetId, string $code, string $rowId, string $column, ?array $before): array
    {
        $was = $before === null ? null : array_filter(['code' => (string) ($before['code'] ?? ''), 'text' => (string) ($before['text'] ?? ''),
            'moved_to' => (string) ($before['moved_to'] ?? '')], static fn(string $v): bool => $v !== '');
        return $this->keep($datasetId, ['mark' => $code, 'count' => 1, 'rows' => [], 'cell' => ['row' => $rowId, 'column' => $column, 'before' => $was ?: null]]);
    }

    /**
     * The latest mark while it can be undone (or the line after its Undo), null past WINDOW or with none; with `used` true once
     * a run has read the rows' marks since (stats.marks_digest moved past the record's): the reading turned them into the
     * search's rules, so Undo cannot put things back exactly any more and is refused.
     */
    public function latest(Dataset $ds): ?array
    {
        $rec = $this->current($ds);
        return $rec === null ? null : $rec + ['used' => self::used($ds, $rec)];
    }

    /**
     * Each row whose state is still the mark's goes back to its state, reason, code and note exactly; a cell's mark is taken
     * back. Not the latest mark, past the window or undone already: nothing changes.
     * @return array{restored: int, of: int}
     */
    public function undo(string $datasetId, string $undoId, string $user): array
    {
        $rec = $this->latest($this->records->get($datasetId));
        if ($rec === null || $rec['id'] !== $undoId || isset($rec['undone']) || $rec['used']) { return ['restored' => 0, 'of' => 0]; }
        if (is_array($rec['cell'] ?? null)) {
            $out = ['restored' => $this->undoCell($datasetId, (string) $rec['mark'], $rec['cell'], $user) ? 1 : 0, 'of' => 1];
        } else {
            $after = array_column((array) $rec['rows'], 'after', 'id');
            $out = ['restored' => count($this->svc->restoreMarks($datasetId, (array) $rec['rows'], $after, $user)), 'of' => count($after)];
        }
        $this->records->patch($datasetId, static function (Dataset $d) use ($undoId, $out): array {
            $now = $d->stats[self::KEY] ?? null;
            if (!is_array($now) || ($now['id'] ?? null) !== $undoId) { return []; }
            return ['stats' => array_replace($d->stats, [self::KEY => $now + ['undone' => $out]])];
        });
        return $out;
    }

    /** A cell mark taken back while the cell still has it: Clear mark, or the mark a Clear took away. */
    private function undoCell(string $datasetId, string $mark, array $cell, string $user): bool
    {
        $rowId = (string) $cell['row'];
        $column = (string) $cell['column'];
        $now = null;
        foreach ($this->svc->rows($datasetId, ['includeCut' => true]) as $r) { if ($r->id === $rowId) { $now = $r->cellMarks[$column]['code'] ?? null; break; } }
        if ($mark === 'clear' ? $now !== null : $now !== $mark) { return false; }   // the cell changed since
        $before = is_array($cell['before'] ?? null) ? $cell['before'] : null;
        $row = $before === null
            ? $this->svc->markCell($datasetId, $rowId, $column, 'clear', '', $user)
            : $this->svc->markCell($datasetId, $rowId, $column, (string) $before['code'], (string) ($before['text'] ?? ''), $user, $before['moved_to'] ?? null);
        return $row !== null;
    }

    /** $rec as the search's latest mark, replacing the last. */
    private function keep(string $datasetId, array $rec): array
    {
        $rec = $this->fresh($rec);
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [self::KEY => $rec])]);
        return $rec;
    }

    /** A new record: its id and its time. */
    private function fresh(array $rec): array
    {
        return ['id' => 'mu_' . bin2hex(random_bytes(6))] + $rec + ['at' => Clock::now()];
    }

    /** The record kept, within the window. */
    private function current(Dataset $ds): ?array
    {
        $rec = $ds->stats[self::KEY] ?? null;
        if (!is_array($rec) || !isset($rec['id'], $rec['at'])) { return null; }
        return Clock::now() - (int) $rec['at'] <= self::WINDOW ? $rec : null;
    }

    /**
     * A row mark a run has read since (the marks' digest moved past the one kept with it). A cell mark is never read into
     * the search's rules, and a mark undone is done with.
     */
    private static function used(Dataset $ds, array $rec): bool
    {
        return ($rec['cell'] ?? null) === null && !isset($rec['undone']) && array_key_exists('digest', $rec)
            && (string) ($ds->stats['marks_digest'] ?? '') !== (string) $rec['digest'];
    }
}
