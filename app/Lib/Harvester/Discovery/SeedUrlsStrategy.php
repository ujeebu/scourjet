<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Exploration\ExplorationProfile;

final class SeedUrlsStrategy implements DiscoveryStrategy
{
    /**
     * Yields a DiscoveryInput('url', ...) for each seed URL declared in sources.seed_urls that
     * looks like a valid http(s) URL, then for each one the plan names (planSeeds).
     *
     * @return iterable<DiscoveryInput>
     */
    public function inputs(JobConfig $config, Plan $plan, ?ExplorationProfile $exploration): iterable
    {
        $urls = $config->sources()['seed_urls'] ?? [];
        foreach ($urls as $u) {
            if (is_string($u) && preg_match('#^https?://#i', $u)) {
                yield new DiscoveryInput('url', $u);
            }
        }
        $given = array_map(static fn($u): string => is_string($u) ? self::key($u) : '', $urls);
        foreach (self::planSeeds($plan) as $u) {
            if (!in_array(self::key($u), $given, true)) { yield new DiscoveryInput('url', $u); }
        }
    }

    /**
     * The URLs of the plan's scrape.css steps (params.url), in order: the seeds the drafter listed
     * and the ones added in Setup. A bare host or host and path (the plan card's pattern) gets
     * https://; anything that is not a web address is dropped.
     *
     * @return list<string>
     */
    public static function planSeeds(Plan $plan): array
    {
        $out = [];
        foreach ($plan->steps as $step) {
            if (!is_array($step) || ($step['tool'] ?? '') !== 'scrape.css') { continue; }
            $u = $step['params']['url'] ?? null;
            if (!is_string($u)) { continue; }
            $u = trim($u);
            if (preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+(/\S*)?$#i', $u)) { $u = 'https://' . $u; }
            if (!preg_match('#^https?://\S+$#i', $u) || self::isLocalHost($u)) { continue; }
            $u = self::spelled($u);
            $dup = array_filter($out, static fn(string $o): bool => self::key($o) === self::key($u));
            if ($dup === []) { $out[] = $u; }
        }
        return $out;
    }

    /**
     * The one spelling of a seed URL that two spellings of the same address share: trimmed, scheme and
     * host in lower case, no trailing slash. Setup's removals and the dedupe compare by it.
     */
    public static function key(string $url): string
    {
        return rtrim(self::spelled($url), '/');
    }

    /** The person's spelling with only the scheme and host in lower case (the path is read as typed). */
    private static function spelled(string $url): string
    {
        $url = trim($url);
        if (preg_match('#^([a-z][a-z0-9+.-]*)://([^/?\#]*)(.*)$#i', $url, $m)) {
            $url = strtolower($m[1]) . '://' . strtolower($m[2]) . $m[3];
        }
        return $url;
    }

    /** True for a host that is an IP literal (v4, v6, or numeric shorthand) or localhost: not a page to read. */
    private static function isLocalHost(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        return $host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/^(0x[0-9a-f]+|\\d+)(\\.(0x[0-9a-f]+|\\d+))*$/i', $host) === 1;   // 127.1, 0x7f.1, 2130706433: curl reads them as addresses
    }
}
