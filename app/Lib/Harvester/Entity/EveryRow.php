<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;

/** A row store that can give every stored row, cut ones included (a cut row is still an entity a page named). */
interface EveryRow
{
    /** @return list<DatasetRow> every stored row of the dataset, cut ones included */
    public function everyRow(): array;
}
