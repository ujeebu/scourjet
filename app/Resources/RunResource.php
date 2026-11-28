<?php

namespace App\Resources;

use Taphra\ApiResource;

class RunResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'id'         => $row['id'],
            'datasetId'  => $row['datasetId'],
            'cycle'      => $row['cycle'],
            'status'     => $row['status'],
            'summary'    => $row['summary'],
            'haltReason' => $row['haltReason'],
            'startedAt'  => $row['startedAt'],
            'finishedAt' => $row['finishedAt'],
        ];
    }
}
