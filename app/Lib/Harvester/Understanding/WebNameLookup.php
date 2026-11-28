<?php
namespace App\Lib\Harvester\Understanding;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Lib\Harvester\Read\PageSource;

/**
 * NameLookup through the search's own providers (the hosted edition: Ujeebu production, with the
 * account's key, metered like every other call): one web search for the name, then, when the top
 * result is clearly the name's own site (its address is the name: OwnSite), one /markdown read of
 * it. A call that fails gives what was found before it; a lookup never fails a search.
 */
final class WebNameLookup implements NameLookup
{
    /** Top results kept as evidence. */
    private const RESULTS = 3;
    /** Characters of the own site's page kept as evidence. */
    private const PAGE_CHARS = 1500;

    public function __construct(
        private readonly SerpProvider $serp,
        private readonly ?PageSource $pages,
        private readonly CostMeter $meter,
    ) {}

    public function lookup(string $name, array $opts = []): array
    {
        $out = ['name' => $name, 'results' => [], 'own_site' => null, 'page' => '', 'credits' => 0.0, 'reads' => 0];
        $start = $this->meter->total();
        try {
            $params = array_filter(['location' => $opts['location'] ?? null, 'lang' => $opts['lang'] ?? null], static fn($v) => is_string($v) && $v !== '');
            $results = $this->serp->search($name, $params);
        } catch (\Throwable $e) {
            error_log('SJ understanding: search for a named thing failed: ' . $e::class);
            $results = [];
        }
        foreach ($results as $r) {
            $url = trim((string) ($r['link'] ?? ''));
            if (!preg_match('#^https?://#i', $url)) { continue; }
            $out['results'][] = ['title' => mb_substr(trim((string) ($r['title'] ?? '')), 0, 160), 'url' => $url,
                'description' => mb_substr(trim((string) ($r['description'] ?? '')), 0, 300)];
            if (count($out['results']) >= self::RESULTS) { break; }
        }
        $top = $out['results'][0]['url'] ?? null;
        if ($top !== null && $this->pages !== null && OwnSite::is($top, $name)) {
            $out['own_site'] = $top;
            try {
                $out['page'] = mb_substr(trim($this->pages->markdown($top)), 0, self::PAGE_CHARS);
                $out['reads'] = 1;
            } catch (\Throwable $e) {
                error_log('SJ understanding: reading a named thing\'s own site failed: ' . $e::class);
            }
        }
        $out['credits'] = (float) ($this->meter->total() - $start);
        return $out;
    }
}
