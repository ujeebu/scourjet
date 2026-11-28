<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Harvester\Knowledge\ToolCatalog;

/**
 * A v2 source plan (source-selection 6.1 and 6.2): what one row is, the sources the person named, and the ranked
 * actions, each one tool on one target, with a role and a fallback for a site. Built from the deciding model's answer
 * and checked by PlanCheck; written into the plan body as v1's keys (queries, inputs, seeds, steps: the plan card, Setup
 * and the pass read them unchanged) plus a `v2` block the action model reads (ranks, named sources, tools).
 */
final class SourcePlan
{
    public const SEARCH_TOOLS = ['web_search' => 'search', 'maps_search' => 'maps', 'jobs_search' => 'jobs', 'news_search' => 'news', 'videos_search' => 'videos'];
    public const SITE_SEARCH = 'site_search';
    public const SITE_WEB_SEARCH = 'site_web_search';
    public const READ_LISTING = 'read_listing';
    /** A crawl of one site's section (CrawlSite, the parked planner_crawl). */
    public const CRAWL_SITE = 'crawl_site';
    /** A data API's records for checked filters (Engine\DataApi, the parked data_apis). */
    public const DATA_API = 'data_api';

    /**
     * @param list<array<string, mixed>> $actions normalised: tool, query, site, url, language, place, role, fallback, named, why (and a crawl's pattern: CrawlSite;
     *        a data API's api and filters: Engine\DataApi)
     * @param list<string> $named
     * @param list<string> $notes
     */
    public function __construct(
        public readonly string $oneRow,
        public readonly array $named,
        public readonly array $actions,
        public readonly array $notes = [],
        /** @var list<string> the playbook patterns the plan combines (the parked playbook_parts; none: off, or none named) */
        public readonly array $patterns = [],
    ) {}

    /** @param array<string, mixed> $a the model's answer */
    public static function fromAnswer(array $a): self
    {
        $actions = [];
        foreach ((array) ($a['actions'] ?? []) as $x) {
            if (!is_array($x)) { continue; }
            $actions[] = [
                'tool' => strtolower(trim((string) ($x['tool'] ?? ''))),
                'query' => self::text($x['query'] ?? ''),
                'site' => self::host((string) ($x['site'] ?? '')),
                'url' => self::text($x['url'] ?? ''),
                'language' => strtolower(self::text($x['language'] ?? '')),
                'place' => self::text($x['place'] ?? ''),
                'role' => strtolower(self::text($x['role'] ?? '')),
                'fallback' => strtolower(self::text($x['fallback'] ?? '')),
                'named' => !empty($x['named']),
                'why' => mb_substr(self::text($x['why'] ?? ''), 0, 200),
            ] + (array_key_exists('pattern', $x) ? ['pattern' => self::text($x['pattern'])] : [])   // a crawl's (planner_crawl)
                // a data API's (data_apis): its id and its filters, as the model gave them (PlanCheck checks them)
                + (array_key_exists('api', $x) ? ['api' => strtolower(self::text($x['api']))] : [])
                + (is_array($x['filters'] ?? null) ? ['filters' => $x['filters']] : []);
        }
        return new self(self::text($a['one_row'] ?? ''), array_values(array_filter(array_map([self::class, 'text'], (array) ($a['named'] ?? [])), 'strlen')),
            $actions, array_values(array_filter(array_map([self::class, 'text'], (array) ($a['notes'] ?? [])), 'strlen')),
            array_values(array_filter(array_map(static fn($p): string => strtolower(self::text($p)), (array) ($a['patterns'] ?? [])), 'strlen')));
    }

    public function with(array $actions, array $notes): self
    {
        return new self($this->oneRow, $this->named, array_values($actions), array_values($notes), $this->patterns);
    }

    /** The plan with the patterns its playbook composed (the names the check kept). @param list<string> $patterns */
    public function withPatterns(array $patterns): self
    {
        return new self($this->oneRow, $this->named, $this->actions, $this->notes, array_values($patterns));
    }

    /**
     * The plan body: v1's keys for the plan card, Setup and the pass, and the v2 block.
     *
     * @param array<string, mixed> $sources the search's sources (its own language and place: an action in them is a plain search)
     * @param array<string, mixed> $base what the body keeps of the synthesizer's structure (entity type and terms, the reading)
     * @return array<string, mixed>
     */
    public function toBody(array $sources, array $base, Arsenal $arsenal, string $model): array
    {
        $ownLang = strtolower((string) (is_array($sources['serp_lang'] ?? null) ? (reset($sources['serp_lang']) ?: '') : ($sources['serp_lang'] ?? '')));
        $queries = [];
        $inputs = [];
        $seeds = [];
        $steps = [];
        $ranked = [];
        $crawls = [];
        $apis = [];
        foreach ($this->actions as $a) {
            $tool = $a['tool'];
            if (isset(self::SEARCH_TOOLS[$tool])) {
                $type = self::SEARCH_TOOLS[$tool];
                $params = ($type !== 'search' ? ['search_type' => $type] : [])
                    + ($a['language'] !== '' && $a['language'] !== $ownLang ? ['lang' => $a['language']] : [])
                    + ($a['place'] !== '' ? ['location' => $a['place']] : []);
                if ($params === []) { $queries[] = $a['query']; } else { $inputs[] = ['query' => $a['query'], 'params' => $params]; }
                $ranked[] = ['tool' => $tool, 'query' => $a['query']] + self::meta($a);
            } elseif ($tool === self::SITE_SEARCH) {
                $sr = $arsenal->siteSearch($a['site']);
                $param = $sr !== null ? ToolCatalog::queryParam($sr) : null;
                if ($param === null) { continue; }
                $search = [$param => $a['query']];
                $placeParam = ToolCatalog::placeParam($sr);
                if ($placeParam !== null && $a['place'] !== '') { $search[$placeParam] = $a['place']; }
                $inputs[] = ['site' => $a['site'], 'search' => $search];
                $ranked[] = ['tool' => 'site_search:' . $a['site'], 'site' => $a['site'], 'query' => $a['query']] + self::meta($a);
            } elseif ($tool === self::SITE_WEB_SEARCH) {
                $q = 'site:' . $a['site'] . ' ' . $a['query'];
                $queries[] = $q;
                $ranked[] = ['tool' => $tool, 'site' => $a['site'], 'query' => $q] + self::meta($a);
            } elseif ($tool === self::READ_LISTING) {
                $seeds[] = $a['url'];
                $steps[] = ['tool' => 'scrape.css', 'params' => ['url' => $a['url']], 'purpose' => $a['why'] !== '' ? $a['why'] : 'a page that lists rows'];
                $ranked[] = ['tool' => $tool, 'url' => $a['url'], 'site' => $a['site']] + self::meta($a);
            } elseif ($tool === self::CRAWL_SITE) {
                // A crawl of the site's section (planner_crawl; checked by PlanCheck): the pass starts it (CrawlSite::ofBody).
                $include = is_array($a['include'] ?? null) ? array_values($a['include']) : CrawlSite::patterns((string) ($a['pattern'] ?? ''), $a['site']);
                if ($include === [] || !preg_match('#^https?://#i', $a['url'])) { continue; }
                $crawls[] = ['url' => $a['url'], 'include' => $include, 'role' => CrawlSite::role($a['role'])]
                    + ((int) ($a['pages'] ?? 0) > 0 ? ['pages' => (int) $a['pages']] : []) + ($a['why'] !== '' ? ['why' => $a['why']] : []);
                $ranked[] = ['tool' => $tool, 'url' => $a['url'], 'site' => $a['site'], 'pattern' => implode(' ', $include)] + self::meta(['role' => CrawlSite::role($a['role'])] + $a);
            } elseif ($tool === self::DATA_API) {
                // A data API's records (data_apis; its filters checked by PlanCheck): the pass reads them (DataApi\DataApiTool).
                if (!is_string($a['api'] ?? null) || !is_array($a['filters'] ?? null) || $a['filters'] === []) { continue; }
                $apis[] = ['api' => $a['api'], 'filters' => $a['filters'], 'label' => $a['query']] + ($a['why'] !== '' ? ['why' => $a['why']] : []);
                $ranked[] = ['tool' => $tool, 'api' => $a['api'], 'filters' => $a['filters'], 'query' => $a['query']] + self::meta($a);
            }
        }
        return [
            'queries' => array_values(array_unique($queries)),
            'inputs' => $inputs,
            'seeds' => array_values(array_unique($seeds)),
            'sources' => $steps,
            'field_rules' => [],
            'stop_conditions' => [],
        ] + ($crawls !== [] ? ['crawls' => $crawls] : []) + ($apis !== [] ? ['data_apis' => $apis] : []) + $base + [
            'v2' => ['model' => $model, 'one_row' => $this->oneRow, 'named' => $this->named, 'actions' => $ranked, 'notes' => $this->notes]
                + ($this->patterns !== [] ? ['patterns' => $this->patterns] : []),
        ];
    }

    /** @return array<string, mixed> */
    private static function meta(array $a): array
    {
        // cited: an address a quick first answer cites (the parked scout_answer: PlanCheck), verified to exist; never set off.
        return array_filter(['language' => $a['language'], 'place' => $a['place'], 'role' => $a['role'], 'fallback' => $a['fallback'],
            'pinned' => $a['pinned'] ?? false, 'why' => $a['why'], 'cited' => $a['cited'] ?? false], static fn($v): bool => $v !== '' && $v !== false);
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
    }

    /** A host from what the model wrote (an address, a bare host, with or without www). */
    public static function host(string $s): string
    {
        $s = strtolower(trim($s));
        if ($s === '') { return ''; }
        $h = (string) (parse_url(str_contains($s, '://') ? $s : 'https://' . $s, PHP_URL_HOST) ?? '');
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
