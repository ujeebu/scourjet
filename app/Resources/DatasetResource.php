<?php

namespace App\Resources;

use Taphra\ApiResource;

class DatasetResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'id'          => $row['id'],
            'workspaceId' => $row['workspaceId'],
            'name'        => $row['name'],
            'templateKey' => $row['templateKey'],
            'objective'   => $row['objective'],
            'schema'      => $row['schema'],
            'sources'     => $row['sources'],
            'providers'   => $row['providers'],
            'budget'      => $row['budget'],
            'dedupKey'    => $row['dedupKey'],
            'output'      => $row['output'],
            'status'      => $row['status'],
            'stats'       => $row['stats'],
        ];
    }
}
