<?php
namespace App\Lib\Harvester\Port;

use App\Lib\Harvester\Domain\Dataset;

interface DeliveryTarget
{
    /**
     * Deliver rows for a dataset to an external target.
     *
     * @param Dataset $d      The dataset being exported
     * @param array   $rows   DatasetRow[] instances
     * @param array   $config Target-specific configuration (e.g. ['path' => '/tmp/out.csv'])
     * @return array{ok:bool,location:?string,count:int}
     */
    public function deliver(Dataset $d, array $rows, array $config): array;
}
