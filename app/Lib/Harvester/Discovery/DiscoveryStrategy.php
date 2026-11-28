<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Exploration\ExplorationProfile;

interface DiscoveryStrategy
{
    /**
     * Yield DiscoveryInput instances for the Discoverer to consume.
     *
     * @return iterable<DiscoveryInput>
     */
    public function inputs(JobConfig $config, Plan $plan, ?ExplorationProfile $exploration): iterable;
}
