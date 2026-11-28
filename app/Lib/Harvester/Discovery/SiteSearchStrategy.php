<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\SearchEngineHosts;

/**
 * Selectable strategy name: 'site-search'.
 *
 * Yields one DiscoveryInput('site-search', …) per site search the plan seeds or the job's
 * sources.site_searches carry: {site: <domain>, search: {<param>: <value>}}. The Discoverer
 * turns it into a listing URL with the site's search recipe and reads it with the result recipe.
 */
final class SiteSearchStrategy implements DiscoveryStrategy
{
    /** @return iterable<DiscoveryInput> */
    public function inputs(JobConfig $config, Plan $plan, ?ExplorationProfile $exploration): iterable
    {
        $entries = array_merge($plan->seedQueries, (array) ($config->sources()['site_searches'] ?? []));
        foreach ($entries as $e) {
            if (!is_array($e) || !is_string($e['site'] ?? null) || trim($e['site']) === '' || !is_array($e['search'] ?? null)) {
                continue;
            }
            $site = strtolower(trim($e['site']));
            if (SearchEngineHosts::contains($site)) {
                continue;   // a web search engine is searched through the SERP provider, not as a site
            }
            yield new DiscoveryInput('site-search', self::label($site, $e['search']), ['site' => $site, 'search' => $e['search']]);
        }
    }

    /** "<site>: param=value, …" — how the input shows in events and tried queries. */
    public static function label(string $site, array $search): string
    {
        $parts = [];
        foreach ($search as $k => $v) {
            $parts[] = $k . '=' . (is_scalar($v) ? (string) $v : json_encode($v));
        }
        return $site . ': ' . implode(', ', $parts);
    }
}
