<?php
namespace App\Test\Eval\CrawlCases;

use App\Lib\Harvester\Campaign\{CampaignScheduler, CrawlTool, PassEvents, PassTally};
use App\Lib\Harvester\{CostMeter, Field, Row};
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlJobStore, CrawlTransport, UjeebuCrawlClient};

/**
 * What the crawl tool's own requests cover on each crawl case of the test set: the real
 * Campaign\CrawlTool, offline (no network, no AI, no credit), given what a pass would have read
 * on the case's source (its probe fixtures), and asked what it sends.
 *
 * - **The walk** (a case with `probe.paging`, the listing's pages as the site writes them): the
 *   plan's walk read page 1 and pages 2 to PAGE_CAP and stopped at its cap with page PAGE_CAP + 1
 *   unread. The tool quotes (the case's recorded quote) and starts a walk from that page: its
 *   include, depth and pages, and how many of the listing's later pages the include covers, how
 *   many a walk of "next" links reaches (its depth and pages allow), and whether it covers a detail
 *   page or the listing's page 1 (it should not: those are read already, or no listing page).
 * - **The sitemap listing** (a case with `probe.detail_example`): the pass read the listing once
 *   and that detail page. The tool lists the sitemap within its include; the API lists the known
 *   detail addresses (the example and the recorded listing's sample) that the include matches,
 *   as CrawlCases::matches reads the API's rules; then which of them the tool reads. The recorded
 *   quote's count of in-scope addresses is given when the include is one the probes quoted.
 *
 * Only the tool's public calls are used, so the same harness measures any version of it.
 */
final class Coverage
{
    /** The plan's page cap (pagination.max_pages): the walk stops there with its next page unread. */
    public const PAGE_CAP = 10;

    /**
     * @param array<string, mixed> $case one crawl case of the registry
     * @param array<string, int|float> $settings the catalog's crawl knobs (tool_catalog.json `crawl`)
     * @return array{walk: ?array<string, mixed>, sitemap: ?array<string, mixed>}
     */
    public static function of(array $case, array $settings): array
    {
        return ['walk' => self::walk($case, $settings), 'sitemap' => self::sitemap($case, $settings)];
    }

    /** The listing's pages as the site writes them: page number => address, from page 2 to the last. @param array<string, mixed> $paging @return array<int, string> */
    public static function pages(array $paging): array
    {
        $out = [];
        for ($k = 2; $k <= (int) $paging['pages']; $k++) {
            $out[$k] = str_replace('{n}', (string) ((int) $paging['n2'] + ($k - 2) * (int) $paging['step']), (string) $paging['form']);
        }
        return $out;
    }

    /** @param array<string, mixed> $case @param array<string, int|float> $settings @return ?array<string, mixed> */
    private static function walk(array $case, array $settings): ?array
    {
        $p = (array) ($case['probe'] ?? []);
        if (!is_array($p['paging'] ?? null) || !is_string($p['listing'] ?? null)) { return null; }
        $listing = (string) $p['listing'];
        $host = Cursor::hostOf($listing);
        $pages = self::pages($p['paging']);
        $followed = [$listing];
        for ($k = 2; $k <= self::PAGE_CAP; $k++) { $followed[] = $pages[$k]; }
        $next = $pages[self::PAGE_CAP + 1];
        $cpp = (float) ($case['probed']['walk_quote']['credits_per_page'] ?? 10);
        $api = new CoverageApi([]);
        $api->quote = ['estimate' => true, 'mode' => 'crawl', 'format' => (string) ($case['probed']['walk_quote']['format'] ?? 'markdown'),
            'js' => (bool) ($case['probed']['walk_quote']['js'] ?? true), 'credits_per_page' => $cpp, 'max_pages' => 30, 'max_depth' => 2, 'max_credits' => 300, 'credits_ceiling' => 30 * $cpp];
        $perPage = max(1, (int) ($p['paging']['rows_a_page'] ?? 20));
        $pass = self::pass($case, $api, $settings, $host, $listing, $perPage * self::PAGE_CAP);
        $c = new Cursor(Cursor::LISTING, $listing, $host, [], Cursor::FROM_PLAN);
        $c->pagesRead = self::PAGE_CAP;
        $c->newEntities = $perPage * self::PAGE_CAP;
        $c->page = self::PAGE_CAP + 1;
        $c->next = $next;
        $c->close(Cursor::EXHAUSTED);
        $pass['frontier']->add($c);
        // What the plan's own walk showed the tool: its pages' cost, and the pages it followed (its next page found).
        $pass['tool']->sawListing($host, $cpp * self::PAGE_CAP, self::PAGE_CAP, $c, [...$followed, $next]);
        $pass['tool']->afterHostStep($host, $pass['frontier'], $pass['tally'], $pass['scheduler'], $pass['events']);
        $body = $api->started();
        if ($body === null) {
            return ['started' => false, 'why' => self::why($pass['tool'], CrawlTool::TOOL)];
        }
        $include = array_values((array) ($body['scope']['include'] ?? []));
        $depth = (int) ($body['scope']['max_depth'] ?? 3);
        $maxPages = (int) ($body['scope']['max_pages'] ?? 100);
        $later = array_values(array_slice($pages, self::PAGE_CAP, null, true));   // pages after the seed (page cap + 2 ...)
        $covered = array_values(array_filter($later, static fn(string $u): bool => CrawlCases::inLayouts($u, $include)));
        // A walk of "next" links reaches its seed and one more page a link deep, at most its pages.
        $reach = 0;
        foreach (array_slice($later, 0, max(0, min($maxPages, $depth + 1) - 1)) as $u) {
            if (!CrawlCases::inLayouts($u, $include)) { break; }
            $reach++;
        }
        return ['started' => true, 'seeds' => array_values((array) $body['urls']), 'include' => $include, 'max_depth' => $depth, 'max_pages' => $maxPages,
            'later_pages' => count($later), 'later_covered' => count($covered), 'reach' => 1 + $reach,
            'covers_detail' => is_string($p['detail_example'] ?? null) && CrawlCases::inLayouts((string) $p['detail_example'], $include),
            'covers_page_1' => CrawlCases::inLayouts($listing, $include)];
    }

    /** @param array<string, mixed> $case @param array<string, int|float> $settings @return ?array<string, mixed> */
    private static function sitemap(array $case, array $settings): ?array
    {
        $p = (array) ($case['probe'] ?? []);
        if (!is_string($p['detail_example'] ?? null) || !is_string($p['listing'] ?? null)) { return null; }
        $example = (string) $p['detail_example'];
        $listing = (string) $p['listing'];
        $host = Cursor::hostOf($listing);
        $sample = array_values(array_map('strval', (array) ($case['probed']['sitemap']['listing']['sample'] ?? [])));
        $known = array_values(array_unique([$example, ...$sample]));
        $api = new CoverageApi($known);
        $pass = self::pass($case, $api, $settings, $host, $listing, 20);
        // The plan read the listing once (its walk goes on: no walk candidate) and the detail page.
        $c = new Cursor(Cursor::LISTING, $listing, $host, [], Cursor::FROM_PLAN);
        $c->pagesRead = 1;
        $c->newEntities = 20;
        $pass['frontier']->add($c);
        $pass['tool']->sawDetail($host, [$example]);
        $roots = $pass['tool']->afterHostStep($host, $pass['frontier'], $pass['tally'], $pass['scheduler'], $pass['events']);
        $body = $api->started();
        if ($roots === [] || $body === null) {
            return ['started' => false, 'why' => self::why($pass['tool'], CrawlTool::SITEMAP), 'known' => count($known)];
        }
        $include = array_values((array) ($body['scope']['include'] ?? []));
        $pass['frontier']->add($roots[0]);
        $read = $pass['tool']->step($roots[0], $pass['frontier'], $pass['events'], static fn(): bool => true, static fn(): bool => false);
        $listed = $api->listed($include);
        $quoted = null;
        $q = (array) ($case['probed']['sitemap'] ?? []);
        if ($include === array_values((array) ($q['include'] ?? []))) { $quoted = $q['in_scope_urls'] ?? null; }
        elseif ($include === array_values((array) ($q['tool_include'] ?? []))) { $quoted = $q['tool_include_in_scope'] ?? null; }
        return ['started' => true, 'include' => $include, 'known' => count($known), 'known_covered' => count($listed), 'in_scope_quoted' => $quoted,
            'fresh' => count(array_diff($listed, [$example])), 'reads' => array_values(array_map(static fn(Cursor $x): string => $x->value, $read))];
    }

    /**
     * A pass's state around the tool: a frontier, the host's rows that count (it is productive), the case's budget.
     *
     * @param array<string, mixed> $case
     * @param array<string, int|float> $settings
     * @return array{tool: CrawlTool, frontier: Frontier, tally: PassTally, scheduler: CampaignScheduler, events: PassEvents}
     */
    private static function pass(array $case, CoverageApi $api, array $settings, string $host, string $listing, int $rows): array
    {
        $meter = new CostMeter();
        $tally = new PassTally([new Field('name', 'string')]);
        for ($i = 0; $i < $rows; $i++) { $tally->inserted(new Row(['name' => "Row $i"], ['url' => $listing])); }
        $budget = ['max_credits' => (int) $case['max_credits'], 'target_rows' => (int) $case['max_rows'], 'max_iterations' => 10];
        $scheduler = CampaignScheduler::forBudget($budget, $meter, $tally, null, null, null, null);
        $events = new PassEvents($meter, $tally, $scheduler, (int) $case['max_rows'], null, null);
        $client = new UjeebuCrawlClient($api, 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
        $words = array_values(array_map('strval', (array) ($case['probe']['words'] ?? [])));
        $tool = new CrawlTool($client, new CrawlJobStore(), null, $meter, [], [], null, (string) $case['kind'], 'search', 'coverage', 'coverage-pass',
            $words, $budget, $settings + ['poll_seconds' => 0], [], self::PAGE_CAP, 'ujeebu', 0.0, static fn(): int => 1_795_000_000, static function (int $s): void {});
        return ['tool' => $tool, 'frontier' => new Frontier('coverage'), 'tally' => $tally, 'scheduler' => $scheduler, 'events' => $events];
    }

    /** The tool's last decision on $tool, for a request it did not send. */
    private static function why(CrawlTool $tool, string $which): string
    {
        $d = array_values(array_filter((array) ($tool->trace()['decisions'] ?? []), static fn(array $x): bool => ($x['tool'] ?? '') === $which));
        return $d === [] ? 'no candidate' : (string) end($d)['why'];
    }
}

/**
 * The crawl API as the coverage harness needs it, offline: the access answer, the quote it is
 * given, a job started, and a sitemap listing of the known addresses its include matches
 * (CrawlCases::matches). What was started is kept.
 */
final class CoverageApi implements CrawlTransport
{
    /** @var array<string, mixed> */
    public array $quote = [];
    /** @var ?array<string, mixed> */
    private ?array $start = null;

    /** @param list<string> $known the detail addresses the site's sitemaps are known to hold */
    public function __construct(private readonly array $known) {}

    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        return match (true) {
            $method === 'POST' && str_ends_with($path, '/crawl/quote') => self::json(200, $this->quote),
            $method === 'POST' && str_ends_with($path, '/crawl') => $this->start((array) json_decode($body, true)),
            $method === 'GET' && str_ends_with($path, '/crawl') => self::json(200, ['jobs' => []]),
            $method === 'GET' && str_ends_with($path, '/pages') => self::json(200, ['job_id' => 'c_cov', 'status' => 'completed', 'finished' => true,
                'pages' => array_map(static fn(int $i, string $u): array => ['seq' => $i + 1, 'url' => $u, 'state' => 'listed'],
                    array_keys($l = $this->listed((array) ($this->start['scope']['include'] ?? []))), $l), 'next_after' => count($l), 'has_more' => false]),
            $method === 'GET' => self::json(200, ['job_id' => 'c_cov', 'status' => 'completed', 'finished' => true, 'mode' => (string) ($this->start['mode'] ?? 'crawl'),
                'credits_used' => 0, 'errors' => (object) []]),
            default => self::json(404, ['error' => 'not found']),
        };
    }

    /** The body of the job started; null when none was. @return ?array<string, mixed> */
    public function started(): ?array
    {
        return $this->start;
    }

    /** @param array<string, mixed> $body */
    private function start(array $body): HttpResponse
    {
        $this->start = $body;
        return self::json(202, ['job_id' => 'c_cov', 'status' => 'pending']);
    }

    /** The known addresses within $include, as the API lists them. @param list<string> $include @return list<string> */
    public function listed(array $include): array
    {
        return array_values(array_filter($this->known, static fn(string $u): bool => CrawlCases::inLayouts($u, $include)));
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($body, JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
    }
}
