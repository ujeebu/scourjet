<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Steering\SteeringProfile;

interface SteeringProfileRepository
{
    public function find(string $datasetId): ?SteeringProfile;
    public function save(string $datasetId, SteeringProfile $p): void;
}
