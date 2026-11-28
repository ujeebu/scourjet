<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Exploration\ExplorationProfile;

/**
 * Selectable strategy name: 'paginated-directory'.
 *
 * This strategy intentionally yields nothing. Pagination of directory-style
 * sources is handled inside the Discoverer's listing walk — page-by-page
 * traversal is driven by the Discoverer once it follows the initial seed URLs,
 * not by emitting paginated inputs up-front. This class exists so callers and
 * the DiscoveryComposer can reference it by name without a special-case branch.
 */
final class PaginatedDirectoryStrategy implements DiscoveryStrategy
{
    /**
     * @return iterable<DiscoveryInput>
     */
    public function inputs(JobConfig $config, Plan $plan, ?ExplorationProfile $exploration): iterable
    {
        // Pagination is handled inside the Discoverer's listing walk.
        return;
        yield; // make this a generator
    }
}
