<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\DatasetRow;

/** The row filters forDataset takes, one definition for every store (RowRepository::forDataset lists them). */
final class RowFilters
{
    public static function matches(DatasetRow $row, array $filters): bool
    {
        // minQuality filter: keep rows with qualityScore >= minQuality
        if (array_key_exists('minQuality', $filters)) {
            if ($row->qualityScore < $filters['minQuality']) {
                return false;
            }
        }

        // missingField filter: keep rows where empty($fields[$name])
        if (array_key_exists('missingField', $filters)) {
            $fieldName = $filters['missingField'];
            if (!empty($row->fields[$fieldName])) {
                return false;
            }
        }

        // reviewState filter: exact match on reviewState
        if (array_key_exists('reviewState', $filters)) {
            if ($row->reviewState !== $filters['reviewState']) {
                return false;
            }
        }

        // cycle filter: exact match on cycle
        if (array_key_exists('cycle', $filters)) {
            if ($row->cycle !== $filters['cycle']) {
                return false;
            }
        }

        return true;
    }
}
