<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Engine\EngineChoice;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Service\PlanDrafter;

/** Drafts a search's plan with its engine's planner (EngineChoice): v1's, or v2's source plan. */
final class EngineDrafter implements PlanDrafter
{
    public function __construct(private readonly PlanDrafter $v1, private readonly ?PlanDrafter $v2) {}

    public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
    {
        return ($this->v2 !== null && EngineChoice::plannerOf($d->sources) === EngineChoice::V2 ? $this->v2 : $this->v1)->draft($d, $previous, $hints);
    }
}
