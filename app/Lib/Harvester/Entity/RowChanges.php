<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A row store that says which rows were saved since a point: every insert and in-place update of a row takes the
 * dataset's next row rev (Rows::commitRow, Rows::updateRow, the merges), so the rows saved while one step of a pass ran
 * are those whose rev is past the rev before it. A user's mark takes no rev.
 */
interface RowChanges
{
    /** The dataset's row rev now: the latest rev a row insert or in-place update took. */
    public function rowRev(): int;

    /** @return list<DatasetRow> the stored rows (cut ones left out) saved after rev $rev */
    public function savedSince(int $rev): array;
}
