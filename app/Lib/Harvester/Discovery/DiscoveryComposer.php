<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Exploration\ExplorationProfile;

final class DiscoveryComposer
{
    /** @param list<DiscoveryStrategy> $strategies */
    public function __construct(private readonly array $strategies) {}

    /**
     * Run each strategy in order, concatenate all inputs, and deduplicate by
     * "kind:value" plus the input's params, so a query searched as maps or jobs is not taken
     * for the same query searched on the web (first occurrence wins, order preserved).
     *
     * @return list<DiscoveryInput>
     */
    public function compose(JobConfig $config, Plan $plan, ?ExplorationProfile $exploration): array
    {
        $seen   = [];
        $result = [];

        foreach ($this->strategies as $strategy) {
            foreach ($strategy->inputs($config, $plan, $exploration) as $input) {
                $key = $input->kind . ':' . $input->value . ($input->params !== [] ? ':' . json_encode($input->params) : '');
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $result[]   = $input;
                }
            }
        }

        return $result;
    }

    /**
     * Build a DiscoveryComposer from a JobConfig.
     *
     * Reads sources()['discovery'] (a list of strategy names) when present;
     * otherwise defaults to ['seed-urls', 'site-search', 'serp-queries']. A job with
     * sources.site_searches always gets 'site-search', even when its list leaves it out, and
     * 'seed-urls' always comes first (the plan's seed steps are read through it); with no seeds it
     * yields nothing.
     *
     * Supported names:
     *   'seed-urls'            → SeedUrlsStrategy
     *   'serp-queries'         → SerpQueriesStrategy
     *   'site-search'          → SiteSearchStrategy
     *   'paginated-directory'  → PaginatedDirectoryStrategy
     *
     * $beside (parked web_beside_own_type; null: off) gives the serp-queries strategy the pass's
     * web searches beside its own type (WebBeside).
     */
    public static function fromConfig(JobConfig $config, ?WebBeside $beside = null): self
    {
        $names = (array) ($config->sources()['discovery'] ?? ['seed-urls', 'site-search', 'serp-queries']);
        if (!empty($config->sources()['site_searches']) && !in_array('site-search', $names, true)) {
            array_unshift($names, 'site-search');
        }
        if (!in_array('seed-urls', $names, true)) {
            array_unshift($names, 'seed-urls');
        }

        $map = [
            'seed-urls'           => SeedUrlsStrategy::class,
            'serp-queries'        => SerpQueriesStrategy::class,
            'site-search'         => SiteSearchStrategy::class,
            'paginated-directory' => PaginatedDirectoryStrategy::class,
        ];

        $strategies = [];
        foreach ($names as $name) {
            if (isset($map[$name])) {
                $strategies[] = $map[$name] === SerpQueriesStrategy::class ? new SerpQueriesStrategy($beside) : new $map[$name]();
            }
        }

        return new self($strategies);
    }
}
