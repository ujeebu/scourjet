<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Feedback\LabelStore;

/**
 * The user's marks as ground truth for the evaluation (F2): a cell marked wrong is a wrong value
 * of its column (wrong value, wrong column, another entry's), and every value of a row kept as
 * verified is a correct one. Shaped as audit cells and labels (Audit\AuditScore), so the
 * regression suite scores the values an engine version keeps on the marked cells, per column,
 * and the audit's calibration measures how far its judge agrees with the marks.
 *
 * The marks of a dataset are frozen for the suite in storage/benchmarks/marks/<datasetId>.jsonl
 * (bin/marks-snapshot.php, a copy of the dataset's labels from its workspace's label store).
 */
final class MarksTruth
{
    /** A cell mark's reason => the audit label it stands for. */
    public const VERDICT = ['wrong_value' => 'wrong-value', 'wrong_column' => 'wrong-column', 'other_entity' => 'wrong-entity'];

    public static function file(string $root, string $datasetId): string
    {
        return "$root/storage/benchmarks/marks/$datasetId.jsonl";
    }

    /** The marks that stand in a frozen file. @return list<array<string,mixed>> */
    public static function load(string $file): array
    {
        return is_file($file) ? (new LabelStore(dirname($file)))->current(basename($file, '.jsonl')) : [];
    }

    /**
     * The marked cells as audit items and their labels. A later mark of a cell wins over a
     * verified keep of its row.
     *
     * @param list<array<string,mixed>> $labels current labels
     * @return array{items: list<array{cell: array, precheck: null}>, labels: array<string,string>}
     */
    public static function cells(array $labels): array
    {
        $cells = [];
        foreach ($labels as $l) {
            $base = ['row' => (string) $l['row'], 'path' => 'mark', 'host' => (string) ($l['host'] ?? ''), 'entity' => ''];
            if (($l['mark'] ?? '') === 'keep' && ($l['code'] ?? '') === 'verified') {
                foreach ((array) ($l['fields'] ?? []) as $col => $v) {
                    $id = "mark.{$l['row']}.$col";
                    $cells[$id] ??= ['cell' => ['id' => $id, 'column' => (string) $col, 'value' => trim((string) $v)] + $base, 'label' => 'correct'];
                }
            } elseif (($l['mark'] ?? '') === 'cell' && isset(self::VERDICT[$l['code'] ?? '']) && trim((string) ($l['value'] ?? '')) !== '') {
                $id = "mark.{$l['row']}.{$l['column']}";
                $cells[$id] = ['cell' => ['id' => $id, 'column' => (string) $l['column'], 'value' => trim((string) $l['value'])] + $base, 'label' => self::VERDICT[$l['code']]];
            }
        }
        ksort($cells);
        return [
            'items' => array_values(array_map(static fn(array $c): array => ['cell' => $c['cell'], 'precheck' => null], $cells)),
            'labels' => array_map(static fn(array $c): string => $c['label'], $cells),
        ];
    }

    /**
     * The truth the marks give an audit's cells: an audit cell whose row, column and value a mark
     * covers takes the mark's label.
     *
     * @param list<array> $auditCells audit.json's cells
     * @param list<array<string,mixed>> $labels current labels
     * @return array<string, string> audit cell id => label
     */
    public static function forAudit(array $auditCells, array $labels): array
    {
        $marked = self::cells($labels);
        $by = [];
        foreach ($marked['items'] as $it) {
            $c = $it['cell'];
            $by[$c['row'] . "\0" . $c['column'] . "\0" . self::norm($c['value'])] = $marked['labels'][$c['id']];
        }
        $out = [];
        foreach ($auditCells as $c) {
            $k = (string) $c['row'] . "\0" . (string) $c['column'] . "\0" . self::norm((string) $c['value']);
            if (isset($by[$k])) { $out[(string) $c['id']] = $by[$k]; }
        }
        ksort($out);
        return $out;
    }

    private static function norm(string $v): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($v)));
    }
}
