<?php

namespace App\Resources;

use Taphra\ApiResource;

class CostLedgerResource extends ApiResource
{
    public function transform(array $row): array
    {
        return [
            'balance'     => $row['balance'],
            'used'        => $row['used'],
            'total'       => $row['total'],
            'monthly'     => $row['monthly'],
            'byProvider'  => $row['byProvider'],
        ];
    }
}
