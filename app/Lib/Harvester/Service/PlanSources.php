<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Engine\Plan\SourcePlan;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Harvester\Discovery\{BuyerSources, SeedUrlsStrategy};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Knowledge\{SearchRecipe, ToolCatalog, UjeebuKnowledge};

/**
 * The plan card's sources (spec 6.1; operator 2026-11-23: say what runs each search): every search and page a run of the plan
 * reads, one line each, named by the tool that runs it. Read from what a pass reads, the plan body's queries, inputs and seeds
 * (EngineRunExecutor::planBody, SeedUrlsStrategy; Setup and the card edit them), so an edit shows at once. Engine v2's ranked
 * actions (v2.actions, matched by PlanPriors::actionKey; the person's own sources, v2.person, first) give their order and each
 * one's reason; a plan with no v2 block lists its typed and site searches first, then its listing pages, then its web searches.
 * Tool names are the tool catalog's (`short`, else its label): nothing here names a tool, a site or a language.
 *
 * A line:
 *   key       what the plan's ranked actions call it (PlanPriors::actionKey)
 *   tool      the catalog's id of what runs it (serp:jobs, scrape:site_search, markdown); endpoint: its endpoint (/serp...)
 *   name      the tool's name, or the site's for a site's own search and a site: search
 *   via       on a site's line, what searches it ("its own search", "Google Search"); '' otherwise
 *   words     what is searched; page: a listing page's address (no scheme), pages: how many of its pages are read at most
 *   place     the search's place; language: its language when it is not the search's own, in words ("English")
 *   filters   its other settings, in words ("remote", "date posted: month")
 *   why       why the plan picked it (v2's reason, a listing step's purpose), '' when the plan gives none
 *   remove    the plan card's edit that takes it out of the plan: {part, fields} (PlanCardController)
 */
final class PlanSources
{
    /** A search's params that are no filter: its type, its language and place (said apart), its page. */
    private const OWN_PARAMS = ['search_type', 'lang', 'location', 'page'];

    private static ?self $installed = null;

    /** @var array<string, array{name: string, endpoint: string}> tool id => its name and endpoint, as read */
    private array $tools = [];

    /**
     * @param int $maxPages the most pages of one listing a pass reads (harvester.yml pagination.max_pages; 0: not said)
     * @param ?\Closure(string): ?SearchRecipe $siteSearch a site's own search as the guides describe it (null: none known)
     */
    public function __construct(private readonly ToolCatalog $catalog, private readonly int $maxPages = 0, private readonly ?\Closure $siteSearch = null) {}

    /** This install's: the curated catalog, harvester.yml's page cap, the guides' site searches (read only when a line needs them). */
    public static function installed(): self
    {
        if (self::$installed === null) {
            try {
                $max = HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml')->paginationMaxPages();
            } catch (\Throwable) {
                $max = 0;
            }
            $knowledge = null;
            $loaded = false;
            self::$installed = new self(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), $max,
                static function (string $host) use (&$knowledge, &$loaded): ?SearchRecipe {
                    if (!$loaded) { $knowledge = UjeebuKnowledge::installed(); $loaded = true; }
                    return $knowledge?->searchRecipeFor($host);
                });
        }
        return self::$installed;
    }

    /**
     * @param array<string, mixed> $body the plan's
     * @param ?\App\Lib\Engine\DataApi\DataUse $use the search's ask of its data (data_api_terms): a data API whose terms it does not fit is no line
     * @param ?\App\Lib\Engine\DataApi\DataApiPrices $prices the search's data API prices, at its account's rate (null: none read,
     *        so a paid data API is no line: not offered on a guessed rate)
     * @return list<array<string, mixed>>
     */
    public function of(array $body, ?\App\Lib\Engine\DataApi\DataUse $use = null, ?\App\Lib\Engine\DataApi\DataApiPrices $prices = null): array
    {
        $prices ??= \App\Lib\Engine\DataApi\DataApiPrices::forSearch(null);
        $actions = is_array($body['v2']['actions'] ?? null) ? array_values(array_filter($body['v2']['actions'], 'is_array')) : null;
        $rank = [];
        $why = [];
        foreach ((array) ($body['v2']['person'] ?? []) as $v) {
            if (is_string($v) && trim($v) !== '' && ($k = self::personKey(trim($v))) !== null) { $rank[$k] ??= -1; }
        }
        foreach ($actions ?? [] as $i => $a) {
            $k = PlanPriors::actionKey($a);
            if ($k === null) { continue; }
            $rank[$k] ??= $i;
            $w = trim((string) ($a['why'] ?? ''));
            if ($w !== '' && !isset($why[$k])) { $why[$k] = $w; }
        }

        $lines = [];
        foreach ((array) ($body['inputs'] ?? []) as $in) {
            if (is_array($in) && ($l = $this->input($in)) !== null) { $lines[] = $l; }
        }
        $purposes = self::purposes($body);
        foreach ((array) ($body['seeds'] ?? []) as $url) {
            if (is_string($url) && trim($url) !== '') { $lines[] = $this->listing($url, $purposes); }
        }
        foreach ((array) ($body['queries'] ?? []) as $q) {
            if (is_string($q) && trim($q) !== '') { $lines[] = $this->query($q); }
        }
        // The crawls a run of the plan starts (the parked planner_crawl): none with it off.
        foreach (\App\Lib\Engine\Plan\CrawlSite::planned($body) as $c) { $lines[] = $this->crawl($c); }
        // The data APIs a run of the plan reads (the parked data_apis): none with it off, nor one its prices cannot price.
        foreach (\App\Lib\Engine\DataApi\DataApiTool::planned($body, null, $use, $prices) as $a) { $lines[] = $this->dataApi($a, $prices); }
        foreach ($lines as $i => $l) {
            if (isset($why[$l['key']])) { $lines[$i]['why'] = $why[$l['key']]; }
        }
        if ($actions !== null) {
            // The plan's ranks, the person's own sources first; what no action names (added since) after them, as it stands.
            $order = array_keys($lines);
            usort($order, static fn(int $a, int $b): int => [$rank[$lines[$a]['key']] ?? PHP_INT_MAX, $a] <=> [$rank[$lines[$b]['key']] ?? PHP_INT_MAX, $b]);
            $lines = array_map(static fn(int $i): array => $lines[$i], $order);
        }
        return $lines;
    }

    /** A line in words, its name first: `Google Jobs: "dentist" · Casablanca`, `clinics.example, its own search: "dentiste"`. */
    public static function text(array $l): string
    {
        $detail = self::detail($l);
        return $l['name'] . ($l['via'] !== '' ? ', ' . $l['via'] : '') . ($detail !== '' ? ': ' . $detail : '');
    }

    /** What a line says after its name and via: its words or page, then its place, language and filters. */
    public static function detail(array $l): string
    {
        return implode(' · ', array_filter([self::head($l), ...self::meta($l)], 'strlen'));
    }

    /** A line's words (quoted) or its page with how many of its pages are read. */
    public static function head(array $l): string
    {
        if ($l['words'] !== '') { return '"' . $l['words'] . '"'; }
        return $l['page'] !== '' ? $l['page'] . self::pagesSaid($l) : '';
    }

    /** " (up to 10 pages)" for a listing whose pages a pass reads, '' when that is not said. */
    public static function pagesSaid(array $l): string
    {
        return $l['page'] !== '' && $l['pages'] > 1 ? ' (up to ' . $l['pages'] . ' pages)' : '';
    }

    /** A line's place, language and filters, in words. @return list<string> */
    public static function meta(array $l): array
    {
        return array_values(array_filter([$l['place'], $l['language'] !== '' ? 'in ' . $l['language'] : '', ...$l['filters']], 'strlen'));
    }

    /** An input's key for its removal (kind `input`): the same input, the same key. */
    public static function inputKey(array $in): string
    {
        return substr(md5((string) json_encode($in)), 0, 16);
    }

    /** A plain or site: web search. */
    private function query(string $q): array
    {
        $said = trim((string) preg_replace('/\s+/u', ' ', $q));
        $key = (string) PlanPriors::actionKey(['tool' => 'web_search', 'query' => $said]);
        $remove = ['part' => 'searches', 'fields' => ['op' => 'remove', 'value' => $q]];
        if (preg_match('/(?<!\S)site:(\S+)/i', $said, $m)) {
            $words = trim((string) preg_replace(['/(?<!\S)site:\S+/i', '/\s+/u'], ['', ' '], $said));
            return $this->line('serp:search', $key, ['name' => self::host($m[1]), 'via' => $this->name('serp:search'), 'words' => $words], $remove);
        }
        return $this->line('serp:search', $key, ['words' => $said], $remove);
    }

    /** A structured input: a site's own search, or a search of a type, in a language or a place. */
    private function input(array $in): ?array
    {
        $remove = ['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'input', 'value' => self::inputKey($in)]];
        if (is_string($in['site'] ?? null) && trim($in['site']) !== '') {
            $host = self::host($in['site']);
            [$words, $place, $filters] = $this->siteWords($host, (array) ($in['search'] ?? []));
            return $this->line('scrape:site_search', (string) PlanPriors::actionKey(['tool' => SourcePlan::SITE_SEARCH . ':' . $host, 'site' => $host]),
                ['name' => $host, 'via' => $this->name('scrape:site_search'), 'words' => $words, 'place' => $place, 'filters' => $filters], $remove);
        }
        $q = is_scalar($in['query'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $in['query'])) : '';
        if ($q === '') { return null; }
        $params = (array) ($in['params'] ?? []);
        $type = strtolower(trim(is_scalar($params['search_type'] ?? null) ? (string) $params['search_type'] : '')) ?: 'search';
        $tool = array_search($type, SourcePlan::SEARCH_TOOLS, true);
        $key = $tool !== false ? (string) PlanPriors::actionKey(['tool' => $tool, 'query' => $q]) : 'q:' . $type . ':' . mb_strtolower($q);
        $filters = [];
        foreach ($params as $k => $v) {
            if (in_array($k, self::OWN_PARAMS, true) || isset(BuyerSources::OWN_PARAMS[$k]) || $v === false || $v === null || $v === '') { continue; }
            $name = str_replace('_', ' ', (string) $k);
            $filters[] = $v === true ? $name : $name . ': ' . self::said($v);
        }
        return $this->line('serp:' . $type, $key, ['words' => $q, 'place' => self::said($params['location'] ?? ''),
            'language' => self::language(is_scalar($params['lang'] ?? null) ? (string) $params['lang'] : ''), 'filters' => $filters], $remove);
    }

    /** A listing page the plan reads, and its next pages. @param array<string, string> $purposes */
    private function listing(string $url, array $purposes): array
    {
        $at = trim($url);
        $page = (string) preg_replace(['#^[a-z][a-z0-9+.-]*://#i', '#^www\.#i'], '', $at);
        $why = $purposes[SeedUrlsStrategy::key(preg_match('#^https?://#i', $at) ? $at : 'https://' . $at)] ?? '';
        return $this->line('markdown', (string) PlanPriors::actionKey(['url' => $at]), ['name' => $this->name('markdown'), 'page' => rtrim($page, '/'),
            'pages' => $this->maxPages, 'why' => $why], ['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'seed', 'value' => $url]]);
    }

    /**
     * A crawl of a site's section (Engine\Plan\CrawlSite): the site, crawled, its pages' pattern on it and how many it reads at
     * most, from its start page. @param array{url: string, include: list<string>, role: string, pages: int, why: string} $c
     */
    private function crawl(array $c): array
    {
        $start = (string) preg_replace(['#^[a-z][a-z0-9+.-]*://#i'], '', $c['url']);
        $host = (string) (parse_url($c['url'], PHP_URL_HOST) ?? '');
        return $this->line('crawl', (string) PlanPriors::actionKey(['tool' => SourcePlan::CRAWL_SITE, 'url' => $c['url']]), ['name' => self::host($c['url']),
            'via' => $this->name('crawl'), 'page' => implode(', ', array_map(static fn(string $p): string => $host . $p, $c['include'])), 'pages' => $c['pages'],
            'filters' => ['from ' . $start], 'why' => $c['why']], ['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'crawl', 'value' => $c['url']]]);
    }

    /**
     * A data API's records for its checked filters (Engine\DataApi): the API's name (its description's), read as a data API at
     * its call's price as the edition says it for the search's account ("data API (free)", hosted "data API (5 credits a call)",
     * a paid one's at the customer's own price per credit: DataApiPrices), its filters in words.
     * @param array{api: string, filters: array<string, mixed>, label: string, why: string} $a
     */
    private function dataApi(array $a, \App\Lib\Engine\DataApi\DataApiPrices $prices): array
    {
        $api = \App\Lib\Engine\DataApi\DataApis::installed()->get($a['api']);
        $name = $api?->name() ?? $a['api'];
        $filters = str_starts_with($a['label'], $name . ': ') ? substr($a['label'], strlen($name) + 2) : $a['label'];
        $key = \App\Lib\Engine\DataApi\DataApiTool::actionKey($a['api'], $a['filters']);
        $price = $api !== null ? ($prices->of($api)?->short() ?? '') : '';
        return $this->line('data_api:' . $a['api'], $key, ['name' => $name, 'via' => 'data API' . ($price !== '' ? ' (' . $price . ')' : ''),
            'endpoint' => $api !== null ? (string) parse_url($api->request([], 1)['url'], PHP_URL_PATH) : '', 'filters' => array_values(array_filter(explode('; ', $filters), 'strlen')),
            'why' => $a['why']], ['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'data_api', 'value' => $key]]);
    }

    /**
     * A site search's words, place and other settings: its one value is its words; with more, the guides name which takes the
     * words and which the place (else the first is the words, and the others are said as they are).
     * @param array<string, mixed> $search @return array{0: string, 1: string, 2: list<string>}
     */
    private function siteWords(string $host, array $search): array
    {
        $vals = [];
        foreach ($search as $k => $v) {
            $s = self::said($v);
            if ($s !== '') { $vals[(string) $k] = $s; }
        }
        if ($vals === []) { return ['', '', []]; }
        $sr = count($vals) > 1 && $this->siteSearch !== null ? ($this->siteSearch)($host) : null;
        $wordsAt = $sr !== null && ($p = ToolCatalog::queryParam($sr)) !== null && isset($vals[$p]) ? $p : (string) array_key_first($vals);
        $placeAt = $sr !== null && ($p = ToolCatalog::placeParam($sr)) !== null && isset($vals[$p]) && $p !== $wordsAt ? $p : null;
        $filters = [];
        foreach ($vals as $k => $v) {
            if ($k !== $wordsAt && $k !== $placeAt) { $filters[] = str_replace('_', ' ', $k) . ': ' . $v; }
        }
        return [$vals[$wordsAt], $placeAt !== null ? $vals[$placeAt] : '', $filters];
    }

    /** @param array<string, mixed> $over @param ?array{part: string, fields: array<string, string>} $remove */
    private function line(string $tool, string $key, array $over, ?array $remove): array
    {
        return $over + ['key' => $key, 'tool' => $tool, 'endpoint' => $this->endpoint($tool), 'name' => $this->name($tool), 'via' => '', 'words' => '',
            'page' => '', 'pages' => 0, 'place' => '', 'language' => '', 'filters' => [], 'why' => '', 'remove' => $remove];
    }

    /** The tool's name: the catalog's `short`, else its label, else its id. */
    private function name(string $tool): string
    {
        return $this->tool($tool)['name'];
    }

    private function endpoint(string $tool): string
    {
        return $this->tool($tool)['endpoint'];
    }

    /** @return array{name: string, endpoint: string} */
    private function tool(string $id): array
    {
        if (!isset($this->tools[$id])) {
            $t = $this->catalog->tool($id);
            $short = trim((string) ($t['short'] ?? ''));
            $label = trim((string) ($t['label'] ?? ''));
            $this->tools[$id] = ['name' => $short !== '' ? $short : ($label !== '' ? mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1) : $id),
                'endpoint' => (string) ($t['endpoint'] ?? '')];
        }
        return $this->tools[$id];
    }

    /** The purposes of the plan's listing steps (scrape.css), by the page's key, the person's own additions left out. @return array<string, string> */
    private static function purposes(array $body): array
    {
        $out = [];
        foreach ((array) ($body['steps'] ?? $body['sources'] ?? []) as $s) {
            $url = is_array($s) && ($s['tool'] ?? '') === 'scrape.css' && is_string($s['params']['url'] ?? null) ? trim($s['params']['url']) : '';
            $why = $url !== '' ? trim((string) ($s['purpose'] ?? '')) : '';
            if ($why !== '' && $why !== PlanWorkflow::SEED_ADDED) { $out[SeedUrlsStrategy::key(preg_match('#^https?://#i', $url) ? $url : 'https://' . $url)] ??= $why; }
        }
        return $out;
    }

    /** A source the person added (v2.person) as the ranked actions key it (PlanPriors: a page by its address, else a web search). */
    private static function personKey(string $v): ?string
    {
        return preg_match('#^https?://#i', $v) || (str_contains($v, '/') && !str_contains($v, ' '))
            ? PlanPriors::actionKey(['url' => $v]) : PlanPriors::actionKey(['tool' => 'web_search', 'query' => $v]);
    }

    /** A language code in words ("en": "English"), the code itself when it has no name. */
    private static function language(string $code): string
    {
        $code = trim($code);
        if ($code === '' || !class_exists(\Locale::class)) { return $code; }
        $name = \Locale::getDisplayLanguage($code, 'en');
        return is_string($name) && $name !== '' && strcasecmp($name, $code) !== 0 ? $name : $code;
    }

    /** A setting's value in words: a list joined, a flag as yes or no. */
    private static function said(mixed $v): string
    {
        if (is_array($v)) { return implode(', ', array_filter(array_map([self::class, 'said'], $v), 'strlen')); }
        if (is_bool($v)) { return $v ? 'yes' : 'no'; }
        return is_scalar($v) ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
    }

    private static function host(string $s): string
    {
        $s = trim($s);
        $h = parse_url(str_contains($s, '://') ? $s : 'https://' . $s, PHP_URL_HOST) ?: $s;
        return (string) preg_replace('/^www\./', '', strtolower((string) $h));
    }
}
