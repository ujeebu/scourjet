<?php

namespace App\Resources;

use Taphra\ApiResource;

class PlanVersionResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'id'            => $row['id'],
            'datasetId'     => $row['datasetId'],
            'version'       => $row['version'],
            'cycle'         => $row['cycle'],
            'hash'          => substr(hash('sha256', \App\Lib\Harvester\Domain\PlanVersion::canonicalize($row['body'] ?? [])), 0, 12),
            'status'        => $row['status'],
            'body'          => $row['body'],
            'feasibility'   => $row['feasibility'],
            'creditEstimate'=> $row['creditEstimate'],
            'provenance'    => $row['provenance'],
        ];
    }
}
