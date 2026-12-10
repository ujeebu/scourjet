<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\DatasetRow;

interface RowRepository
{
    public function save(DatasetRow $r): void;

    /**
     * Supported filters (AND-combined):
     * - minQuality (int): keep rows with qualityScore >= minQuality
     * - missingField (string): keep rows where empty($fields[$name])
     * - reviewState (string): exact match on reviewState
     * - cycle (int): exact match on cycle
     *
     * @param string $datasetId
     * @param array $filters
     * @return DatasetRow[]
     */
    public function forDataset(string $datasetId, array $filters = []): array;

    public function find(string $id): ?DatasetRow;

    /** Row $id of dataset $datasetId, null when that dataset has no such row: a row is looked up in its search, never across all of them. */
    public function findIn(string $datasetId, string $id): ?DatasetRow;

    /**
     * Save a row (insert or in-place update) with the dataset's next row rev, and return it
     * as saved. The rev counter is the repository's own, per dataset, and only grows: it is
     * never stored in (or overwritten with) the dataset record. The row is written before
     * the counter moves, so a reader that sees currentRev() = R also sees every row with
     * rev <= R.
     */
    public function saveWithNextRev(DatasetRow $r): DatasetRow;

    /**
     * Change a stored row in place without losing a concurrent change: under the lock
     * saveWithNextRev takes, the row is re-read, passed to $change (fn(DatasetRow): ?DatasetRow)
     * and the result saved, with the next row rev when $nextRev. $change returning null writes
     * nothing. Returns the row as saved (or as stored, when unchanged), null when the row
     * doesn't exist in that dataset. $change must not write rows itself.
     */
    public function modify(string $datasetId, string $rowId, callable $change, bool $nextRev = true): ?DatasetRow;

    /**
     * Fold one stored row into another, under the lock saveWithNextRev takes. Both rows are
     * re-read and handed to $merge(DatasetRow $a, DatasetRow $b), which answers null (nothing
     * changes) or ['save' => list<DatasetRow>, 'remove' => ?string, 'into' => ?string]: each row
     * of `save` is saved with the next row rev; then row `remove` (one of the two) is deleted
     * and a tombstone recorded for it, {merged_into: into, rev, cycle}, with a rev of its own.
     * Null when either row doesn't exist in that dataset. $merge must not write rows itself.
     *
     * @param callable(DatasetRow, DatasetRow): ?array{save: list<DatasetRow>, remove?: ?string, into?: ?string} $merge
     * @return list<DatasetRow>|null the rows saved
     */
    public function mergeRows(string $datasetId, string $idA, string $idB, callable $merge): ?array;

    /**
     * The dataset's tombstones: rows removed by mergeRows, by id.
     *
     * @return array<string, array{merged_into: string, rev: int, cycle: int}>
     */
    public function tombstones(string $datasetId): array;

    /** The latest rev handed out for a dataset's rows (0 = none yet). */
    public function currentRev(string $datasetId): int;

    /**
     * $compute()'s answer for the dataset's rows as they are now, stored beside them and given again until the rows change
     * (a row saved, changed in place, merged or deleted), so a count is read without reading every row.
     */
    public function cachedCount(string $datasetId, string $what, callable $compute): int;

    /**
     * $compute()'s value (anything JSON holds) for the dataset's rows as they are now and $key (what else it reads), stored
     * beside them and given again while neither changes: a costly figure over the rows is worked out once per change.
     */
    public function cachedValue(string $datasetId, string $what, string $key, callable $compute): mixed;

    /** Delete every row for a dataset. Returns the number deleted. */
    public function deleteForDataset(string $datasetId): int;

    /** Delete a single row by id. Returns true if a file was removed. */
    public function delete(string $id): bool;

    /**
     * Return the set of existing dedupKey values for a dataset.
     *
     * @param string $datasetId
     * @return array
     */
    public function dedupKeys(string $datasetId): array;
}
