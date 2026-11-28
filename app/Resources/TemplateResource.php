<?php

namespace App\Resources;

use Taphra\ApiResource;

class TemplateResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'key'             => $row['key'],
            'name'            => $row['name'],
            'schema'          => $row['schema'],
            'sources'         => $row['sources'],
            'providers'       => $row['providers'],
            'models'          => $row['models'],
            'rules'           => $row['rules'],
            'stop_conditions' => $row['stop_conditions'],
        ];
    }
}
