<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Campaign\ToolLedger;
use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A tool's kept rows that turned out wrong, so its learned outcome is what it gave right, not only
 * what a pass kept (ToolOutcomes::stats: correct = kept - wrong): a row kept at its pass end that the
 * user cuts, or one of whose cells the user marks wrong (a wrong value, a wrong column, another
 * entry's: RecipeMarks::CODES), and a row an offline check of the row found wrong (checked(): the
 * tool evaluation's invariants, an audit). Each counts once against the tool that found it, under the
 * kind of row its pass kept the outcome under; clearing the mark takes it back.
 *
 * Which tool found which row is kept beside the rules store, one small file per search
 * (`tool-rows/<search>.json`: the rows kept at a pass end, each with its tool and kind of row, the
 * rows marked or checked wrong, and what was counted), so the store itself keeps counts only
 * (RulesStore::addToolWrong). A store with no file keeps them in memory.
 */
final class ToolMarks
{
    /** A row's cut, and these cell marks, say the tool's row was wrong. */
    public const CELL_CODES = RecipeMarks::CODES;

    /** @var array<string, array<string, array<string,mixed>>> state of stores with no file, by store and search */
    private static array $memory = [];

    /**
     * At a pass end: the rows the pass found first (this cycle's) and kept, with the tool that found
     * each (ToolLedger::rowTool) and the pass's kind of row; then the search's counts again.
     *
     * @param array<string,mixed> $ledger ToolLedger::summary()
     * @param iterable<DatasetRow> $rows the search's rows, cut ones included
     */
    public static function remember(RulesStore $rules, string $datasetId, array $ledger, iterable $rows, int $cycle): void
    {
        $kind = trim((string) ($ledger['kind'] ?? '')) !== '' ? trim((string) $ledger['kind']) : '_any';
        $state = self::state($rules, $datasetId);
        foreach ($rows as $row) {
            if (!$row instanceof DatasetRow || $row->cycle !== $cycle || $row->reviewState === 'cut') { continue; }
            $tool = ToolLedger::rowTool($ledger, (array) $row->source);
            if ($tool !== null) { $state['rows'][$row->id] = [$tool, $kind]; }
        }
        self::save($rules, $datasetId, $state);
        self::recount($rules, $datasetId);
    }

    /**
     * The user's marks (ReviewWorkflow): a row cut, or a cell marked wrong, counts against its tool;
     * a row kept or cleared, or its last wrong cell mark cleared, no longer does.
     *
     * @param list<DatasetRow> $rows the rows as marked
     */
    public static function noteMarks(RulesStore $rules, string $datasetId, array $rows): void
    {
        $state = self::state($rules, $datasetId);
        foreach ($rows as $r) {
            if (!$r instanceof DatasetRow) { continue; }
            if (self::markedWrong($r)) { $state['marked'][$r->id] = true; } else { unset($state['marked'][$r->id]); }
        }
        self::save($rules, $datasetId, $state);
        self::recount($rules, $datasetId);
    }

    /** Rows an offline check found wrong (another kind, outside the range, a recurring price as the price...). @param list<string> $rowIds */
    public static function checked(RulesStore $rules, string $datasetId, array $rowIds): void
    {
        $state = self::state($rules, $datasetId);
        foreach ($rowIds as $id) { $state['checked'][(string) $id] = true; }
        self::save($rules, $datasetId, $state);
        self::recount($rules, $datasetId);
    }

    /** True when the user's marks on the row say it is wrong: cut, or a cell marked a wrong value, column or entry. */
    public static function markedWrong(DatasetRow $r): bool
    {
        if ($r->reviewState === 'cut') { return true; }
        foreach ($r->cellMarks as $m) {
            if (is_array($m) && in_array($m['code'] ?? '', self::CELL_CODES, true)) { return true; }
        }
        return false;
    }

    /**
     * The search's wrong rows by tool and kind of row, counted again; what changed since the last
     * count is added to the store's outcomes (RulesStore::addToolWrong).
     *
     * @return array<string, array<string, int>> tool => kind => wrong rows
     */
    public static function recount(RulesStore $rules, string $datasetId): array
    {
        $state = self::state($rules, $datasetId);
        $now = [];
        foreach ((array) $state['rows'] as $id => [$tool, $kind]) {
            if (isset($state['marked'][$id]) || isset($state['checked'][$id])) { $now[$tool][$kind] = ($now[$tool][$kind] ?? 0) + 1; }
        }
        $delta = [];
        foreach ([$now, (array) $state['counted']] as $side => $counts) {
            foreach ($counts as $tool => $byKind) {
                foreach ((array) $byKind as $kind => $n) { $delta[$tool][$kind] = ($delta[$tool][$kind] ?? 0) + ($side === 0 ? (int) $n : -(int) $n); }
            }
        }
        $delta = array_filter(array_map(static fn(array $k): array => array_filter($k), $delta));
        if ($delta !== []) {
            $rules->addToolWrong($delta);
            $state['counted'] = $now;
            self::save($rules, $datasetId, $state);
        }
        return $now;
    }

    /** @return array{rows: array<string, array{0: string, 1: string}>, marked: array<string, true>, checked: array<string, true>, counted: array} */
    private static function state(RulesStore $rules, string $datasetId): array
    {
        $empty = ['rows' => [], 'marked' => [], 'checked' => [], 'counted' => []];
        $file = self::fileOf($rules, $datasetId);
        if ($file === null) { return (self::$memory[spl_object_hash($rules)][$datasetId] ?? []) + $empty; }
        if (!is_file($file)) { return $empty; }
        try {
            $s = \App\Lib\Harvester\Repository\File\AtomicFile::readJson($file);
        } catch (\RuntimeException) {
            return $empty;   // a corrupt file costs what it held, never the search
        }
        return array_intersect_key($s, $empty) + $empty;
    }

    private static function save(RulesStore $rules, string $datasetId, array $state): void
    {
        $file = self::fileOf($rules, $datasetId);
        if ($file === null) { self::$memory[spl_object_hash($rules)][$datasetId] = $state; return; }
        if (!is_dir(dirname($file))) { @mkdir(dirname($file), 0777, true); }
        \App\Lib\Harvester\Repository\File\AtomicFile::writeJson($file, $state);
    }

    /** The search's file beside the rules store (null: a store with no file). */
    private static function fileOf(RulesStore $rules, string $datasetId): ?string
    {
        $f = $rules->file();
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', $datasetId);
        return $f === null || $id === '' ? null : dirname($f) . '/tool-rows/' . $id . '.json';
    }
}
