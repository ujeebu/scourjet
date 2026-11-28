<?php

namespace App\Resources;

use Taphra\ApiResource;

class RowResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'id'           => $row['id'],
            'fields'       => $row['fields'],
            'source'       => $row['source'],
            'validation'   => $row['validation'],
            'qualityScore' => $row['qualityScore'],
            'reviewState'  => $row['reviewState'],
            'reviewReason' => $row['reviewReason'],
            'cycle'        => $row['cycle'],
        ];
    }
}
