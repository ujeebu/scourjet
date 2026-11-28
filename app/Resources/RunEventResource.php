<?php

namespace App\Resources;

use Taphra\ApiResource;

class RunEventResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'seq'     => $row['seq'],
            'ts'      => $row['ts'],
            'stage'   => $row['stage'],
            'type'    => $row['type'],
            'message' => $row['message'],
            'credits' => $row['credits'],
            'metrics' => $row['metrics'],
        ];
    }
}
