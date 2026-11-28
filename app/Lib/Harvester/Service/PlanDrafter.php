<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;

interface PlanDrafter
{
    public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array;
}
