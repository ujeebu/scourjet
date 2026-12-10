<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileDatasetRepository;
use App\Lib\Harvester\Repository\RowStores;

/**
 * Marks saved before reason codes existed, migrated in place (bin/marks-migrate.php): each
 * user-marked row without a code gets the code its free text maps to (MarkReason::of, `other`
 * for a cut that says nothing known), and each user mark with no label yet is appended to its
 * workspace's labels (`migrated: true`). Running it again changes nothing. The engine's own
 * relevance cuts are no user marks and are left alone.
 */
final class MarkMigration
{
    /** @return array{rows: int, labels: int} the rows given a code and the labels appended (or that would be, without $write) */
    public static function run(string $storage, bool $write): array
    {
        $datasets = new FileDatasetRepository($storage . '/datasets');
        $rows = new RowStores($storage . '/rows');   // each search's rows where they are kept, as the app writes them
        $labels = new LabelStore($storage . '/labels');
        $out = ['rows' => 0, 'labels' => 0];
        $known = [];
        foreach (glob($storage . '/datasets/*.json') ?: [] as $file) {
            $ds = $datasets->find(basename($file, '.json'));
            if ($ds === null) { continue; }
            $known[$ds->workspaceId] ??= array_fill_keys(array_map([LabelStore::class, 'key'], $labels->all($ds->workspaceId)), true);
            foreach ($rows->forDataset($ds->id, ['includeCut' => true]) as $row) {
                $code = MarkReason::of($row);
                if ($code === null && $row->reviewState !== 'kept') { continue; }   // no user mark
                if (!empty($row->notes['relevance']['cut'])) { continue; }
                if ($row->reviewCode === null && $code !== null) {
                    $out['rows']++;
                    if ($write) {
                        $rows->modify($ds->id, $row->id, static fn(DatasetRow $r): DatasetRow => $r->with(['reviewCode' => MarkReason::of($r)]), false);
                    }
                }
                $label = MarkLabels::of($ds, $row->with(['reviewCode' => $code]), $row->reviewState === 'cut' ? 'cut' : 'keep', $code,
                    (string) ($row->reviewReason ?? ''), 'migrated');
                if (isset($known[$ds->workspaceId][LabelStore::key($label)])) { continue; }
                $out['labels']++;
                if ($write) {
                    $labels->append($ds->workspaceId, $label + ['migrated' => true]);
                    $known[$ds->workspaceId][LabelStore::key($label)] = true;
                }
            }
        }
        return $out;
    }
}
