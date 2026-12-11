<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Clock;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Enrich\PageLinks;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Knowledge\{HostKnowledge, ToolOutcomes};
use App\Lib\Harvester\Provider\Crawl\{CrawlError, CrawlHostTally, CrawlJobRecord, CrawlJobStore, CrawlPage, CrawlRequest, UjeebuCrawlClient};
use App\Lib\Harvester\Read\{PageCache, PageLinkList};

/**
 * Ujeebu's crawl jobs as one more tool of a pass (parked: crawl_tool; docs/crawl-tool.md). Judged
 * like every tool on what it gives, quality first (the share of its rows right), then credits per
 * right row, then time. It never replaces the plan's own searches or page reads: it is considered
 * only for a host the data shows productive, for pages those tools do not reach, and its steps run
 * on a share of each round of their own (share(), Frontier::nextStep's $added), earned by its
 * learned outcomes against the plan's own searches; with none it explores on a small share once
 * the plan's own work of the round is done.
 *
 * A host is productive for the row's kind when this pass's own rows from it count toward the row
 * target (min_rows or more), or earlier searches confirmed its rows (RulesStore::productiveFor). No
 * rule names a kind of row, a host or a language: candidacy comes from the pass's data, the learned
 * outcomes (per tool, kind of row and host) and the quote. After each step of the plan's own tools
 * on a host (afterHostStep: a round can last the whole pass) and after each round (afterRound), at
 * most max_jobs jobs a pass:
 *
 * - (b) a listing walk: a productive host's listing whose walk ended (at the plan's page cap with a
 *   next page, or with no next page found) while its saved copies link more pages of the same
 *   listing that no cursor read. The crawl starts from those pages, within the listing's own pages:
 *   the number that varies between the pages the walk followed a "*", wherever it stands
 *   (CrawlScope::walk: `page-*.html`, `?page=*`, `/page/*\/`), as many links deep as the pages it
 *   may read. It reads in full (markdown filter raw: a listing is read for its entries' contact
 *   details, as a page read reads it). The free quote must fit the pass's remaining credits, at
 *   credits a page no worse than the host's own measured listing reads (so its cost per expected row
 *   is no worse: the same rows a page are expected), capped with max_pages (the rows still wanted
 *   over the host's measured rows a page) and max_credits (its share of what the pass has left).
 * - (a) a sitemap listing: a productive host whose detail pages the pass already read gets a free
 *   sitemap listing, within those pages' layouts as the API matches them (CrawlScope::detail: each
 *   entity segment a "*", the trailing slash kept). A listed address of the detail pages' address
 *   shape is read as an entity's own page, as a followed link is, when those pages sit right under
 *   a listing the pass read (the listing is their collection: an id or a name is one of its
 *   entries), or when it names the request's own words (subject, place), or once the listing has
 *   learned precision for the kind (queueListed()).
 *
 * Pages go into the existing reading path, never a second extraction: a crawled page is saved in the
 * search's page cache under the key a /markdown read of it uses, and handed to the frontier as a
 * listing page (read once, its walk done by the crawl); a listed address is a page to follow. Their
 * rows are the tool's (ToolLedger: crawl, crawl:sitemap), learned per tool, kind and host
 * (ToolOutcomes). A job's page records give each host an honest verdict (CrawlHostTally), kept in the
 * host knowledge: a refused site (blocked, robots) is out of the crawl's reach, never a site with
 * nothing on it, and is not crawled again within refused_days. The job outlives its pass
 * (CrawlJobStore): a stopped pass leaves its record and cursor, and the next pass reads on from it
 * (its root cursor stays in the frontier). At the pass end a job still running is cancelled, so no
 * billing runs on; its pages already read stay readable until the retention.
 *
 * Every call goes through the run's recording (Provider\Crawl\TapedCrawlTransport), so a pass replays
 * exactly; waits are counted in polls, never in seconds, so a replay makes the run's calls.
 */
final class CrawlTool
{
    public const TOOL = 'crawl';
    public const SITEMAP = 'crawl:sitemap';

    private const DEFAULTS = [
        'min_rows' => 3, 'min_rows_per_page' => 1.0, 'max_jobs' => 2, 'max_pages' => 30, 'max_depth' => 2, 'max_share' => 0.5,
        'max_credits' => 300, 'concurrency' => 2, 'max_seeds' => 20, 'sitemap_batches' => 10, 'sitemap_reads' => 20,
        'poll_seconds' => 4, 'max_polls' => 8, 'batches_per_step' => 4, 'pause_after_pages' => 6, 'refused_days' => 30, 'busy_tries' => 3,
        'credits_per_page' => 10, 'poll_every_steps' => 4, 'max_step_share' => 0.5, 'worse_share' => 0.1, 'max_polls_per_pass' => 120,
    ];

    /** @var array<string, array{credits: float, pages: int}> bare host => what its own listing reads cost this pass (fresh pages) */
    private array $listing = [];
    /** @var array<string, array<string, true>> bare host => its detail pages the pass read */
    private array $detail = [];
    /** @var array<string, array<string, mixed>> root cursor id => its job: record, request, tool, host, tally, listed, queued, resumed */
    private array $jobs = [];
    /** @var array<string, true> host|tool tried this pass (a job started, refused or not fitting) */
    private array $tried = [];
    /** @var array<string, int> host|tool => busy answers */
    private array $busy = [];
    private bool $noAccess = false;
    private int $started = 0;
    /** @var list<array<string,mixed>> what was decided, for the pass's tool trace */
    private array $decisions = [];
    /** @var array<string, string> tool => why it is paused for the rest of the pass */
    private array $paused = [];
    /** @var callable():int */
    private $clock;
    /** @var callable(int):void */
    private $sleep;

    /**
     * @param array<string, array<string, array<string, mixed>>> $outcomes RulesStore::toolOutcomes()
     * @param list<string> $productive the hosts earlier searches confirmed productive for the kind (bare)
     * @param list<string> $words the request's own words (subject, place), folded: what a listed address is screened by
     * @param array<string,mixed> $budget the pass's budget (target_rows, max_credits)
     * @param array<string, int|float> $settings the catalog's crawl block over DEFAULTS
     * @param array<string, int|float> $policy the catalog's policy knobs (explore_per_round, earned_share_max...)
     */
    public function __construct(
        private readonly UjeebuCrawlClient $client,
        private readonly CrawlJobStore $store,
        private readonly ?PageCache $cache,
        private readonly CostMeter $meter,
        private readonly array $outcomes,
        private readonly array $productive,
        private readonly ?HostKnowledge $hosts,
        private readonly ?string $kind,
        private readonly string $ownType,
        private readonly string $owner,
        private readonly string $passId,
        private readonly array $words,
        private readonly array $budget,
        private readonly array $settings = [],
        private readonly array $policy = [],
        private readonly int $pageCap = 10,
        private readonly string $instance = 'ujeebu',
        private readonly float $usdPer1000 = 0.0,
        ?callable $clock = null,
        ?callable $sleep = null,
        /** Ujeebu's render router is on (ujeebu.router_mode): no automatic proxy_type. */
        private readonly bool $routerMode = false,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
        $this->sleep = $sleep ?? static function (int $s): void { sleep($s); };
    }

    /** True when the cursor is a crawl job's step or a page it handed on. */
    public static function isCrawl(Cursor $c): bool
    {
        return is_string($c->params['crawl'] ?? null) && $c->params['crawl'] !== '';
    }

    /** True when the cursor is a crawl job itself (its steps start, poll and read the job). */
    public static function isRoot(Cursor $c): bool
    {
        return self::isCrawl($c) && is_array($c->params['crawl_request'] ?? null);
    }

    /** True when the cursor is a crawl job the plan asked for (startPlanned; its role in `crawl_planned`). */
    public static function isPlanned(Cursor $c): bool
    {
        return self::isRoot($c) && is_string($c->params['crawl_planned'] ?? null) && $c->params['crawl_planned'] !== '';
    }

    // ---- what the pass's other steps show ----

    /**
     * A listing step of the plan's own tools read $pages fresh pages of $host for $credits: the
     * host's measured page reads. $urls are the listing pages the step followed (and the next page it
     * found), kept for $listing's walk: what its pages' numbers are (CrawlScope::walk).
     *
     * @param list<string> $urls
     */
    public function sawListing(string $host, float $credits, int $pages, ?Cursor $listing = null, array $urls = []): void
    {
        $h = self::bare($host);
        if ($listing !== null) {
            $seen = $this->walked[$listing->id()] ?? [];
            foreach ($urls as $u) {
                if (is_string($u) && $u !== '' && count($seen) < self::WALKED_CAP) { $seen[$u] = true; }
            }
            $this->walked[$listing->id()] = $seen;
        }
        if ($h === '' || $pages <= 0) { return; }
        $this->listing[$h] = ['credits' => ($this->listing[$h]['credits'] ?? 0.0) + max(0.0, $credits), 'pages' => ($this->listing[$h]['pages'] ?? 0) + $pages];
    }

    /** Listing pages kept a walk (enough to tell its pages' numbers). */
    private const WALKED_CAP = 60;
    /** @var array<string, array<string, true>> listing cursor id => the pages its walk followed */
    private array $walked = [];

    /**
     * Pages of $host read as entities' own pages (detail reads, followed pages, and the gap fill's
     * reads of the rows' own pages: GapFiller::onDetailPage): saved copies only, so only pages
     * really read count. A host whose pages grew is weighed again (afterFill, when the fill showed it).
     * @param list<string> $urls
     */
    public function sawDetail(string $host, array $urls): void
    {
        $h = self::bare($host);
        foreach ($urls as $u) {
            if (!is_string($u) || self::bare(Cursor::hostOf($u)) !== $h || $h === '') { continue; }
            if ($this->cache !== null && !$this->cache->has($u)) { continue; }
            if (count($this->detail[$h] ?? []) < 50 && !isset($this->detail[$h][$u])) {
                $this->detail[$h][$u] = true;
                $this->unweighed[$h] = true;
            }
        }
    }

    /** @var array<string, true> bare host => its detail pages grew since it was last weighed */
    private array $unweighed = [];

    /**
     * After a gap fill round: the hosts whose detail pages the fill read (and no step weighed since)
     * are weighed now, as a step of the plan's own tools on them is (afterHostStep). The fill reads
     * the rows' own pages after each round, outside any step: in the jobs passes of the first live
     * evaluation it read a job board's own job pages, and the sitemap trigger never saw them.
     *
     * @return list<Cursor> the job started, if any
     */
    public function afterFill(Frontier $frontier, PassTally $tally, CampaignScheduler $scheduler, PassEvents $events): array
    {
        foreach (array_keys($this->unweighed) as $h) {
            $out = $this->consider($frontier, $tally, $scheduler, $events, (string) $h);
            if ($out !== []) { return $out; }
        }
        return [];
    }

    // ---- candidacy ----

    /**
     * After a round: the crawl jobs the data makes candidates of on any host, started now (the job
     * runs while the pass goes on) and returned as root cursors for the frontier. At most one a call.
     *
     * @return list<Cursor>
     */
    public function afterRound(Frontier $frontier, PassTally $tally, CampaignScheduler $scheduler, PassEvents $events): array
    {
        return $this->consider($frontier, $tally, $scheduler, $events, null);
    }

    /**
     * After a step of the plan's own tools on $host (a listing page, an entity's own page, its rows'
     * detail pages): a crawl of that host when the data now makes it a candidate. A round can last
     * the whole pass (many searches and the pages they found), so a host proven productive early is
     * weighed as soon as its own step shows it, not only at the round's end.
     *
     * @return list<Cursor>
     */
    public function afterHostStep(string $host, Frontier $frontier, PassTally $tally, CampaignScheduler $scheduler, PassEvents $events): array
    {
        $h = self::bare($host);
        return $h === '' ? [] : $this->consider($frontier, $tally, $scheduler, $events, $h);
    }

    // ---- the plan's own crawls (the parked planner_crawl) ----

    /** @var list<array{url: string, include: list<string>, role: string, pages: int, why: string}> the crawls the plan asks for */
    private array $planned = [];

    /**
     * The crawls the approved plan asks for (Engine\Plan\CrawlSite::ofBody, the parked planner_crawl): each its start page, the
     * patterns of the pages that hold the rows, their role, the pages the plan sized it at (0: the tool's max_pages) and why.
     *
     * @param list<array{url: string, include: list<string>, role: string, pages: int, why: string}> $planned
     */
    public function usePlanned(array $planned): void
    {
        $this->planned = array_values($planned);
    }

    /**
     * At the pass's start: the crawls the plan asks for, started now, without waiting for their host to prove productive (the
     * plan chose them: a site that holds many rows on its own pages, with no search and no listing of them all). Each within
     * the tool's caps, as a walk is: at most max_jobs jobs a pass; at most max_pages pages (and the plan's own size); as many
     * links deep as those pages; read in full; its credits the lower of max_credits and max_share of what the pass has left,
     * which its free quote must fit. A host that refused a crawl within refused_days, a kind of row the tool's learned
     * outcomes rule out, an account without crawl access, or a quote that does not fit ends it, with a notice; a busy account
     * tries it again after a later step (consider()). A crawl an earlier pass started is read on from its root cursor; one the
     * plan no longer asks for is closed. Off (no crawl planned): nothing, no call.
     *
     * @return list<Cursor> the jobs started, as root cursors for the frontier
     */
    public function startPlanned(Frontier $frontier, CampaignScheduler $scheduler, PassEvents $events): array
    {
        $requests = [];
        foreach ($this->planned as $i => $p) {
            if (($r = $this->plannedRequest($p)) !== null) { $requests[$i] = $r; }
        }
        $wanted = [];
        foreach ($requests as $r) { $wanted[self::rootValue(self::TOOL, $r)] = true; }
        foreach ($frontier->all() as $c) {
            if (self::isPlanned($c) && $c->isOpen() && !isset($wanted[$c->value])) { $c->close(Cursor::EXHAUSTED, 'its crawl is no longer in the plan'); }
        }
        $out = [];
        foreach ($requests as $i => $r) {
            if ($this->noAccess) { break; }
            if (($c = $this->startOnePlanned($this->planned[$i], $r, $frontier, $scheduler, $events)) !== null) { $out[] = $c; }
        }
        return $out;
    }

    /**
     * A planned crawl's request, before its credits are known: its start page, its patterns, max_pages (at most the plan's
     * size), as many links deep as the tool's max_pages may read (so a later pass, whatever its budget, finds the same job),
     * read in full (a page is read for its rows' contact details); null when the API would refuse it.
     *
     * @param array{url: string, include: list<string>, role: string, pages: int, why: string} $p
     */
    private function plannedRequest(array $p): ?CrawlRequest
    {
        $s = $this->settings();
        $max = (int) $s['max_pages'];
        $options = $this->cache?->hostOptions(Cursor::hostOf($p['url'])) ?? [];
        try {
            return new CrawlRequest(urls: [$p['url']], maxPages: max(1, $p['pages'] > 0 ? min($max, $p['pages']) : $max),
                maxDepth: min(CrawlRequest::MAX_DEPTH, max((int) $s['max_depth'], $max - 1)), filter: 'raw', include: $p['include'],
                page: !$this->routerMode && isset($options['proxy']) ? ['proxy_type' => 'advanced'] : [], concurrency: (int) $s['concurrency']);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * One planned crawl started (its root cursor), or null: tried already this pass, started by an earlier pass (its root
     * cursor reads on), or ended with a notice saying why.
     *
     * @param array{url: string, include: list<string>, role: string, pages: int, why: string} $p
     */
    private function startOnePlanned(array $p, CrawlRequest $request, Frontier $frontier, CampaignScheduler $scheduler, PassEvents $events): ?Cursor
    {
        $host = self::bare($request->host());
        $key = $host . '|' . self::TOOL;
        if (isset($this->tried[$key]) || $scheduler->discoveryStop()) { return null; }
        if ($frontier->get(Cursor::idFor(Cursor::SEED_URL, self::rootValue(self::TOOL, $request))) !== null) {
            $this->tried[$key] = true;   // an earlier pass started it: its root cursor reads on (or was read to its end)
            return null;
        }
        $s = $this->settings();
        $skip = function (string $why, array $extra = []) use ($key, $host, $events): ?Cursor {
            $this->tried[$key] = true;
            $this->decide(self::TOOL, $host, 'skip', $why, ['planned' => true] + $extra);
            $events->notice('Not crawling ' . $host . ' as planned: ' . $why);
            return null;
        };
        if ($this->started >= (int) $s['max_jobs']) { return $skip('the pass runs its ' . (int) $s['max_jobs'] . ' crawl jobs already'); }
        if (($why = $this->refused($host)) !== null || ($why = $this->unfit(self::TOOL, $host)) !== null) { return $skip($why); }
        $remaining = (int) ($this->budget['max_credits'] ?? 0) > 0
            ? ($this->meter->left() ?? $this->meter->remaining((int) $this->budget['max_credits'])) : PHP_INT_MAX;
        $share = (int) floor(min((float) $s['max_credits'], $remaining * (float) $s['max_share']));
        if ($share < (float) $s['credits_per_page']) {
            return $skip('it does not fit: ' . $share . ' credits are its share of the ' . $remaining . ' the pass has left');
        }
        $request = $request->cappedAt(max(1, $share));
        try {
            $quote = $this->client->quote($request);
        } catch (CrawlError $e) {
            $this->failedStart($key, self::TOOL, $host, $e, $events);
            if (isset($this->tried[$key]) && $e->kind !== CrawlError::NO_ACCESS) { $events->notice('Not crawling ' . $host . ' as planned: the crawl API did not take it (' . $e->kind . ')'); }
            return null;
        }
        $cpp = $quote->creditsPerPage;
        if ($share < $cpp) {
            return $skip('it does not fit: ' . $share . ' credits are its share of the ' . $remaining . ' the pass has left, a page costs ' . $cpp, ['quote' => $quote->raw]);
        }
        $request = $request->cappedAt(max(1, (int) min($share, (int) floor($quote->creditsCeiling))));
        $why = 'the plan asked for it: its pages ' . implode(', ', $request->include) . ' hold the rows' . (trim($p['why']) !== '' ? ' (' . trim($p['why']) . ')' : '');
        return $this->start($key, self::TOOL, $host, $request, $quote, $why, $events, $p['role'] !== '' ? $p['role'] : 'lists_rows');
    }

    /** True when $url is one of the addresses a job started from (its scheme, www and trailing slash aside). @param list<string> $urls */
    private static function startedFrom(string $url, array $urls): bool
    {
        $norm = static fn(string $u): string => rtrim((string) preg_replace(['#^https?://#i', '#^www\.#i'], '', strtolower(trim($u))), '/');
        return in_array($norm($url), array_map($norm, $urls), true);
    }

    /** @return list<Cursor> the job started, if any: on $only, or on the productive hosts most counting rows first */
    private function consider(Frontier $frontier, PassTally $tally, CampaignScheduler $scheduler, PassEvents $events, ?string $only): array
    {
        // Weighed now: $only, or every host (a round's end).
        if ($only === null) { $this->unweighed = []; } else { unset($this->unweighed[$only]); }
        $s = $this->settings();
        if ($this->noAccess || $this->started >= (int) $s['max_jobs'] || $scheduler->discoveryStop()) { return []; }
        $target = (int) ($this->budget['target_rows'] ?? 0);
        $wanted = $target > 0 ? $target - $tally->counted() : PHP_INT_MAX;
        if ($wanted <= 0) { return []; }
        // A planned crawl the account was too busy to start (its two jobs running) is tried again first (planner_crawl).
        foreach ($this->planned as $p) {
            $key = self::bare(Cursor::hostOf($p['url'])) . '|' . self::TOOL;
            if (!isset($this->busy[$key]) || isset($this->tried[$key]) || ($r = $this->plannedRequest($p)) === null) { continue; }
            if (($c = $this->startOnePlanned($p, $r, $frontier, $scheduler, $events)) !== null) { return [$c]; }
            if ($this->noAccess) { return []; }
        }
        // What the pass's cap leaves, less what other jobs and requests out hold on the meter.
        $remaining = (int) ($this->budget['max_credits'] ?? 0) > 0
            ? ($this->meter->left() ?? $this->meter->remaining((int) $this->budget['max_credits'])) : PHP_INT_MAX;
        $counted = $tally->countedBy();
        $hosts = [];
        foreach ($counted as $h => $n) { if ($n >= (int) $s['min_rows']) { $hosts[$h] = $n; } }
        foreach ($this->productive as $h) { $hosts[self::bare($h)] ??= (int) ($counted[self::bare($h)] ?? 0); }
        if ($only !== null) { $hosts = array_intersect_key($hosts, [$only => true]); }
        arsort($hosts);
        foreach (array_keys($hosts) as $host) {
            $host = (string) $host;
            foreach ([self::TOOL, self::SITEMAP] as $tool) {
                if (isset($this->tried[$host . '|' . $tool]) || isset($this->paused[$tool])) { continue; }
                $c = $tool === self::TOOL ? $this->walkCandidate($host, $frontier, $wanted, $remaining, $counted, $events)
                    : $this->sitemapCandidate($host, $frontier, $events);
                if ($c !== null) { return [$c]; }
                if ($this->noAccess) { return []; }
            }
        }
        return [];
    }

    /** A listing walk of $host the data makes a candidate of, started; null when none. @param array<string,int> $counted */
    private function walkCandidate(string $host, Frontier $frontier, int $wanted, int $remaining, array $counted, PassEvents $events): ?Cursor
    {
        $s = $this->settings();
        [$listing, $seeds, $followed] = $this->unreadListingPages($host, $frontier);
        if ($listing === null || $seeds === []) { return null; }
        $key = $host . '|' . self::TOOL;
        if (($why = $this->unfit(self::TOOL, $host)) !== null || ($why = $this->refused($host)) !== null) {
            $this->tried[$key] = true;
            $this->decide(self::TOOL, $host, 'skip', $why);
            return null;
        }
        $measured = $this->listing[$host] ?? ['credits' => 0.0, 'pages' => 0];
        $perPage = $measured['pages'] > 0 ? (int) ($counted[$host] ?? 0) / $measured['pages'] : 0.0;
        if ($perPage < (float) $s['min_rows_per_page']) {
            $this->tried[$key] = true;
            $this->decide(self::TOOL, $host, 'skip', 'its listing pages gave ' . round($perPage, 1) . ' rows a page, under the ' . $s['min_rows_per_page'] . ' a crawl needs');
            return null;
        }
        $hostPerPage = $measured['credits'] / $measured['pages'];
        $pages = (int) max(1, min((int) $s['max_pages'], $wanted === PHP_INT_MAX ? (int) $s['max_pages'] : (int) ceil($wanted / $perPage) + 1));
        $share = (int) floor(min((float) $s['max_credits'], $remaining * (float) $s['max_share']));
        if ($share < (float) $s['credits_per_page']) {
            $this->tried[$key] = true;
            $this->decide(self::TOOL, $host, 'skip', 'it does not fit: ' . $share . ' credits are its share of the ' . $remaining . ' the pass has left');
            return null;
        }
        // Within the listing's own pages (the number that varies between the pages it followed, a "*"): each link one more
        // page of it, so the walk goes as many links deep as the pages it may read (a "next" link at a time).
        [$include, $paging] = CrawlScope::walk($listing, $seeds, $followed);
        $depth = $paging ? min(CrawlRequest::MAX_DEPTH, max((int) $s['max_depth'], $pages - 1)) : (int) $s['max_depth'];
        $options = $this->cache?->hostOptions(Cursor::hostOf($listing)) ?? [];
        $page = !$this->routerMode && isset($options['proxy']) ? ['proxy_type' => 'advanced'] : [];
        $request = new CrawlRequest(urls: array_slice($seeds, 0, (int) $s['max_seeds']), maxPages: $pages, maxDepth: $depth,
            maxCredits: max(1, $share), filter: 'raw', include: $include, page: $page, concurrency: (int) $s['concurrency']);
        try {
            $quote = $this->client->quote($request);
        } catch (CrawlError $e) {
            return $this->failedStart($key, self::TOOL, $host, $e, $events);
        }
        $cpp = $quote->creditsPerPage;
        $why = match (true) {
            $share < $cpp => 'it does not fit: ' . $share . ' credits are its share of the ' . $remaining . ' the pass has left, a page costs ' . $cpp,
            $cpp > $hostPerPage => 'a crawled page costs ' . $cpp . ' credits, more than the ' . round($hostPerPage, 1) . ' its own listing pages cost to read',
            // Engine v2's action model weighs the crawl against every other action the pass may run (Engine\Run\CrawlAction).
            $this->gate !== null => ($this->gate)(self::TOOL, $host, (float) $cpp, $perPage),
            default => null,
        };
        if ($why !== null) {
            $this->tried[$key] = true;
            $this->decide(self::TOOL, $host, 'skip', $why, ['quote' => $quote->raw]);
            $events->notice('Not crawling ' . $host . ': ' . $why);
            return null;
        }
        $request = $request->cappedAt((int) min($share, (int) floor($quote->creditsCeiling)));
        $why = 'its listing ' . $listing . ' ended its walk with ' . count($seeds) . ' more ' . (count($seeds) === 1 ? 'page' : 'pages')
            . ' of it unread; ' . round($perPage, 1) . ' rows a page so far, ' . $cpp . ' credits a page against ' . round($hostPerPage, 1) . ' for its own reads';
        return $this->start($key, self::TOOL, $host, $request, $quote, $why, $events);
    }

    /** A sitemap listing of $host the data makes a candidate of, started; null when none. */
    private function sitemapCandidate(string $host, Frontier $frontier, PassEvents $events): ?Cursor
    {
        $pages = array_keys($this->detail[$host] ?? []);
        if ($pages === []) { return null; }
        $key = $host . '|' . self::SITEMAP;
        if (($why = $this->unfit(self::SITEMAP, $host)) !== null || ($why = $this->refused($host)) !== null) {
            $this->tried[$key] = true;
            $this->decide(self::SITEMAP, $host, 'skip', $why);
            return null;
        }
        // Each page's own layout as the API matches it: its entity segments a "*", the rest as written, its trailing slash kept.
        $include = [];
        foreach ($pages as $u) {
            if (($p = CrawlScope::detail($u)) !== null) { $include[$p] = true; }
        }
        if ($include === []) { return null; }
        $include = array_slice(array_keys($include), 0, 5);
        $base = 'https://' . Cursor::hostOf($pages[0]) . '/';
        $request = new CrawlRequest(urls: [$base], mode: 'sitemap', maxPages: CrawlRequest::MAX_PAGES, maxDepth: 0, include: $include);
        $why = count($pages) . ' of its detail pages were read this pass (' . implode(', ', $include) . '): its sitemap lists the others, free';
        return $this->start($key, self::SITEMAP, $host, $request, null, $why, $events);
    }

    /**
     * The unread pages of a productive host's ended listing walk: the listing cursor, the pages to
     * start from, and the pages its walk followed this pass. A walk that stopped at the plan's page
     * cap gives its next page; one that ended with no next page found gives the links of its saved
     * copies to more pages of the same listing (CrawlScope::pageOf: the form of the pages it followed
     * but their page numbers; or one page number set apart from the listing's own address) that no
     * cursor holds and the walk did not read.
     *
     * @return array{0: ?string, 1: list<string>, 2: list<string>}
     */
    private function unreadListingPages(string $host, Frontier $frontier): array
    {
        foreach ($frontier->all() as $c) {
            if (!in_array($c->kind, [Cursor::LISTING, Cursor::SEED_URL], true) || self::isCrawl($c) || !empty($c->params['follow']) || $c->isLeadFollowUp()) { continue; }
            if (self::bare($c->host) !== $host || $c->pagesRead < 1 || $c->newEntities + $c->merged <= 0 || $c->state !== Cursor::EXHAUSTED) { continue; }
            $followed = array_keys($this->walked[$c->id()] ?? []);
            if ($c->page > $this->pageCap && is_string($c->next) && $c->next !== '' && $frontier->get(Cursor::idFor(Cursor::LISTING, $c->next)) === null) {
                return [$c->value, [$c->next], array_values(array_diff($followed, [$c->next]))];
            }
            $seen = [];
            foreach ($this->cache?->copiesOf($c->value) ?? [] as $copy) {
                foreach (PageLinks::links((string) $copy['body'], '', $c->value) as [$u]) {
                    $u = self::absolute((string) $u, $c->value);
                    if ($u === null || isset($seen[$u]) || !CrawlScope::pageOf($c->value, $u, $followed)) { continue; }
                    $seen[$u] = true;
                }
            }
            $unread = array_values(array_filter(array_keys($seen), static fn(string $u): bool => $frontier->get(Cursor::idFor(Cursor::LISTING, $u)) === null
                && $u !== $c->value && $u !== $c->next && !in_array($u, $followed, true)));
            if ($unread !== []) { return [$c->value, $unread, $followed]; }
        }
        return [null, [], []];
    }

    /** An address of a link, absolute, http(s), without its fragment; null when it is none. */
    private static function absolute(string $u, string $base): ?string
    {
        $u = trim($u);
        if ($u === '' || str_starts_with($u, '#') || preg_match('#^(mailto|tel|javascript):#i', $u)) { return null; }
        if (str_starts_with($u, '//')) { $u = 'https:' . $u; }
        elseif (str_starts_with($u, '/')) { $u = (string) parse_url($base, PHP_URL_SCHEME) . '://' . (string) parse_url($base, PHP_URL_HOST) . $u; }
        elseif (!preg_match('#^https?://#i', $u)) { return null; }
        $hash = strpos($u, '#');
        return $hash === false ? $u : substr($u, 0, $hash);
    }

    /**
     * Start a job (or a sitemap listing) and its root cursor; null when it could not start.
     *
     * @param string $planned a planned crawl's role (startPlanned: kept on its root cursor, `crawl_planned`); '' for the tool's own
     */
    private function start(string $key, string $tool, string $host, CrawlRequest $request, ?\App\Lib\Harvester\Provider\Crawl\CrawlQuote $quote, string $why, PassEvents $events,
        string $planned = ''): ?Cursor
    {
        $now = ($this->clock)();
        $found = $this->store->find($this->owner, $request, $now);
        try {
            if ($found !== null) {
                $record = $found->withPass($this->passId, $now);
            } else {
                if (!$this->client->hasAccess()) {
                    $this->noAccess = true;
                    $this->decide($tool, $host, 'skip', 'this account has no crawl access');
                    if ($planned !== '') { $events->notice('Not crawling ' . $host . ' as planned: crawl jobs are not available for this account'); }
                    return null;
                }
                $idem = CrawlJobRecord::idempotencyKey($this->passId, $request->host(), $request->fingerprint());
                StepStarted::say(($request->isSitemap() ? 'Listing the pages of ' : 'Starting a crawl of ') . StepStarted::host('https://' . $host . '/'));
                $job = $request->isSitemap() ? $this->client->listSitemap($request, $idem) : $this->client->start($request, $idem);
                $record = CrawlJobRecord::started($this->owner, $this->passId, $request, $job, $idem, $quote, $now);
            }
        } catch (CrawlError $e) {
            return $this->failedStart($key, $tool, $host, $e, $events);
        }
        $this->store->save($record);
        $this->tried[$key] = true;
        $this->started++;
        // The job's own cursor reads no page of the host: no host, so its polls take none of the host's page share.
        $root = new Cursor(Cursor::SEED_URL, self::rootValue($tool, $request), '',
            ['crawl' => $tool, 'crawl_request' => $request->toArray()] + ($planned !== '' ? ['crawl_planned' => $planned] : []), Cursor::FROM_POLICY);
        $this->jobs[$root->id()] = ['record' => $record, 'request' => $request, 'tool' => $tool, 'host' => $host, 'tally' => new CrawlHostTally(),
            'listed' => [], 'batches' => 0, 'queued' => 0, 'resumed' => $found !== null, 'handled' => 0, 'metered' => 0.0, 'hold' => $this->holdFor($record, $request),
            'role' => $planned];
        $this->decide($tool, $host, $found !== null ? 'resume' : 'start', $why, ['job' => $record->jobId, 'max_pages' => $request->maxPages, 'max_credits' => $request->maxCredits]
            + ($planned !== '' ? ['planned' => true] : []));
        $events->notice($tool === self::SITEMAP
            ? 'Listing the sitemap of ' . $host . ' for more of its detail pages (free): ' . $why
            : 'Crawling ' . $host . ' (up to ' . $request->maxPages . ' pages, ' . (int) $request->maxCredits . ' credits at most): ' . $why);
        return $root;
    }

    /** A job's root cursor's value: its tool, host and what it reads (the same job, the same cursor, in any pass). */
    private static function rootValue(string $tool, CrawlRequest $request): string
    {
        return 'crawl:' . $tool . ':' . $request->host() . ':' . $request->fingerprint();
    }

    /** A start the API did not take: busy (tried again in a later round), no access (no crawl again this pass), refused. */
    private function failedStart(string $key, string $tool, string $host, CrawlError $e, PassEvents $events): ?Cursor
    {
        if ($e->kind === CrawlError::NO_ACCESS) {
            $this->noAccess = true;
            $this->decide($tool, $host, 'skip', 'this account has no crawl access');
            $events->notice('Crawl jobs are not available for this account: ' . $host . ' is read with the plan\'s own tools only');
            return null;
        }
        if ($e->kind === CrawlError::BUSY && ($this->busy[$key] = ($this->busy[$key] ?? 0) + 1) < (int) $this->settings()['busy_tries']) {
            $this->decide($tool, $host, 'wait', 'the account runs its two crawl jobs already: tried again after the next round');
            return null;
        }
        $this->tried[$key] = true;
        $this->decide($tool, $host, 'skip', 'the crawl API did not take it (' . $e->kind . ': ' . mb_substr($e->getMessage(), 0, 160) . ')');
        return null;
    }

    /** Why the learned outcomes rule the tool out for this kind (null: they do not): its precision under the bar, no right row after its calls, or a host it gave more cut rows than kept. */
    private function unfit(string $tool, string $host): ?string
    {
        $p = $this->policySettings();
        $st = ToolOutcomes::stats($this->outcomes, $tool, $this->kind, (int) $p['min_rows_for_precision']);
        if ($st['precision'] !== null && $st['precision'] < (float) $p['min_precision']) {
            return 'earlier searches of this kind found ' . (int) round($st['precision'] * 100) . '% of its rows right, under the ' . (int) round((float) $p['min_precision'] * 100) . '% it needs';
        }
        if ($st['kind_data'] && $st['calls'] >= (int) $p['pause_after_calls'] && $st['correct'] <= 0) {
            return (int) $st['calls'] . ' calls for earlier searches of this kind gave no right row';
        }
        $h = (array) ($this->outcomes[$tool][$this->kind ?? '_any']['hosts'][$host] ?? []);
        if ((int) ($h['rows'] ?? 0) >= (int) $p['min_rows_for_precision'] && (int) ($h['kept'] ?? 0) - (int) ($h['cut'] ?? 0) <= 0) {
            return 'its rows from ' . $host . ' were cut as often as kept in earlier searches of this kind';
        }
        return null;
    }

    /** Why the host is not crawled now (null: it may be): its last crawl was refused within refused_days. */
    private function refused(string $host): ?string
    {
        $c = $this->hosts?->crawl($host, (int) $this->settings()['refused_days'] * 86400, ($this->clock)());
        return $c !== null && $c['verdict'] === CrawlHostTally::REFUSED ? 'it refused a crawl ' . (int) floor((($this->clock)() - $c['at']) / 86400) . ' days ago (blocked or robots): out of reach, not empty' : null;
    }

    // ---- the job's steps ----

    /**
     * One step of a crawl job's root cursor: its settled page records read on from the cursor (a
     * page list carries at most 8 MB, so has_more decides), each page handed to the reading path.
     * When nothing settled yet and no other step waits ($othersWaiting), it polls again a few times
     * (max_polls), counted in polls, never in seconds. A job of an earlier pass is read on from its
     * record; one past its retention, or read to its end, closes.
     *
     * @param callable():bool $othersWaiting
     * @param callable():bool $stop the pass's discovery stop
     * @return list<Cursor> the pages it hands on
     */
    public function step(Cursor $root, Frontier $frontier, PassEvents $events, callable $othersWaiting, callable $stop): array
    {
        $id = $root->id();
        $now = ($this->clock)();
        if (!isset($this->jobs[$id])) {
            // A stopped pass's job: read on from its record, never started again.
            $request = CrawlRequest::fromArray((array) $root->params['crawl_request']);
            $found = $this->store->find($this->owner, $request, $now);
            if ($found === null) {
                $root->close(Cursor::EXHAUSTED, 'its crawl job was read to its end, or is past its retention');
                return [];
            }
            $tool = (string) $root->params['crawl'];
            $this->jobs[$id] = ['record' => $found->withPass($this->passId, $now), 'request' => $request, 'tool' => $tool, 'host' => $found->host,
                'tally' => new CrawlHostTally(), 'listed' => [], 'batches' => 0, 'queued' => 0, 'resumed' => true, 'handled' => 0, 'metered' => 0.0,
                'hold' => $this->holdFor($found, $request), 'role' => self::isPlanned($root) ? (string) $root->params['crawl_planned'] : ''];
            $this->decide($tool, $found->host, 'resume', 'a job an earlier pass started: read on from page record ' . $found->cursor, ['job' => $found->jobId]);
            $events->notice('Reading on from the crawl job an earlier pass started on ' . $found->host . ' (' . $found->pagesHandled . ' page records handled)');
        }
        $j = &$this->jobs[$id];
        $out = [];
        $polls = 0;
        $s = $this->settings();
        unset($this->unanswered[$id]);
        StepStarted::say('Reading the crawl of ' . StepStarted::host('https://' . $j['host'] . '/'));
        while (true) {
            $calls = 0;
            $handled = 0;
            do {
                try {
                    $j['polls'] = ($j['polls'] ?? 0) + 1;
                    $batch = $this->client->pages($j['record']->jobId, $j['record']->cursor, UjeebuCrawlClient::PAGE_LIMIT, $j['tool'] === self::TOOL);
                } catch (CrawlError $e) {
                    if (in_array($e->kind, [CrawlError::GONE, CrawlError::EXPIRED, CrawlError::NO_ACCESS], true)) {
                        $root->close(Cursor::EXHAUSTED, 'its crawl job is gone (' . $e->kind . ')');
                        $this->closeJob($id, $events, false);
                        unset($j);
                        return $out;
                    }
                    $this->unanswered[$id] = true;
                    unset($j);
                    return $out;   // busy or unavailable: read again in a later round
                }
                $calls++;
                foreach ($batch->settled() as $page) {
                    $handled++;
                    $child = $this->handle($id, $root, $page, $frontier);
                    if ($child !== null) { $out[] = $child; }
                }
                $j['record'] = $j['record']->withPages($batch, ($this->clock)());
                $j['handled'] += count($batch->settled());
                if ($j['tool'] === self::SITEMAP) { $j['batches']++; }
                $this->store->save($j['record']);
            } while ($batch->hasMore && $calls < (int) $s['batches_per_step'] && !($j['tool'] === self::SITEMAP && $j['batches'] >= (int) $s['sitemap_batches']));
            $listedEnough = $j['tool'] === self::SITEMAP && $j['batches'] >= (int) $s['sitemap_batches'];
            if ($batch->isLast() || $listedEnough) {
                if ($j['tool'] === self::SITEMAP) { $out = [...$out, ...$this->queueListed($id, $root, $frontier, $events)]; }
                $root->close(Cursor::EXHAUSTED);
                $this->closeJob($id, $events, $listedEnough && !$batch->isLast());
                break;
            }
            if ($handled > 0 || $out !== [] || $othersWaiting() || $stop() || $polls >= (int) $s['max_polls']) { break; }
            $polls++;
            ($this->sleep)((int) $s['poll_seconds']);
        }
        unset($j);
        return $out;
    }

    /** One settled page record: tallied, metered, and a page with content handed to the reading path. */
    private function handle(string $id, Cursor $root, CrawlPage $page, Frontier $frontier): ?Cursor
    {
        $j = &$this->jobs[$id];
        $j['tally']->add($page);
        if ($page->credits > 0) { $this->meterCredits($id, $page->credits); }
        if ($j['tool'] === self::SITEMAP) {
            if ($page->state === CrawlPage::LISTED) { $j['listed'][] = $page->address(); }
            unset($j);
            return null;
        }
        if (!$page->isDone()) { unset($j); return null; }
        try {
            $page = $this->client->content($page, $j['request']->format);
        } catch (CrawlError) {
            unset($j);
            return null;
        }
        $body = (string) $page->content();
        // A planned crawl of rows' own pages (holds_detail): each page past its start pages is one row's (a record read); its
        // start page is only its way in (saved, not read: a section's index read as a listing that gave nothing would leave
        // the host's pages unread for the pass).
        $record = ($j['role'] ?? '') === \App\Lib\Engine\Plan\CrawlSite::HOLDS_DETAIL;
        $wayIn = $record && self::startedFrom($page->address(), $j['request']->urls);
        unset($j);
        if (PageCache::looksBlocked($body)) { return null; }
        // A page whose text keeps no link is followed by its links, as a /markdown read gives them (with_links).
        if ($page->links !== [] && !preg_match('/\]\(\s*https?:/i', $body)) {
            $body .= PageLinkList::HEADING . implode("\n", array_map(static fn(string $u): string => '- [' . $u . '](' . $u . ')', array_slice($page->links, 0, 400)));
        }
        $url = $page->address();
        // Saved under the keys a listing read of the page looks up: the full copy, as read with js (it is) and as a plain read's.
        foreach (['markdown-full', 'markdown-full;js'] as $mode) { $this->cache?->put($url, $mode, $body, (int) round($page->credits), 'crawl'); }
        if ($wayIn) { return null; }
        $child = $record
            // Read as an entity's own page, from its saved copy (a record read looks the full copy up too), as a sitemap's address is.
            ? new Cursor(Cursor::SEED_URL, $url, Cursor::hostOf($url), ['follow' => true, 'crawl' => self::TOOL, 'query' => (string) $root->value], Cursor::FROM_POLICY, $root->id())
            : new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['crawl' => self::TOOL, 'query' => (string) $root->value], Cursor::FROM_POLICY, $root->id());
        return $frontier->add($child) ? $child : null;
    }

    /**
     * A sitemap listing's addresses, screened by the detail pages the pass read on the host, queued
     * as pages to follow. An address is one of those pages' kind when it has the address shape of one
     * (CrawlScope::sameShape: the same segments, an entity segment where the page read has one; what
     * the address says does not count, so an id or a name is read like any address). It is read when:
     * - that page sits right under a listing the pass read on the host (CrawlScope::under: `/members`
     *   and `/members/<id>`): the listing is the collection those pages belong to, so every address
     *   of their shape is one of its entries;
     * - or it names the request's own words (its subject, its place), where the pages of that shape
     *   are not one listing's (a shop's product pages, a store's apps at its root: most are another
     *   subject's), so nothing else tells which fit the request;
     * - or the listing tool learned its precision for the kind.
     * Those naming the request's words go first, then the listing's order.
     *
     * @return list<Cursor>
     */
    private function queueListed(string $id, Cursor $root, Frontier $frontier, PassEvents $events): array
    {
        $j = &$this->jobs[$id];
        $host = $j['host'];
        $listed = array_values(array_unique($j['listed']));
        $fresh = array_values(array_filter($listed, fn(string $u): bool => $frontier->get(Cursor::idFor(Cursor::SEED_URL, $u)) === null && !isset($this->detail[$host][$u])));
        $read = array_keys($this->detail[$host] ?? []);
        $listings = $this->listingsRead($host, $frontier);
        $whole = [];
        foreach ($read as $r) {
            foreach ($listings as $l) {
                if (CrawlScope::under($r, $l)) { $whole[$r] = true; break; }
            }
        }
        $learned = ToolOutcomes::stats($this->outcomes, self::SITEMAP, $this->kind, (int) $this->policySettings()['min_rows_for_precision']);
        $trusted = $learned['precision'] !== null && $learned['precision'] >= (float) $this->policySettings()['min_precision'];
        $scored = [];
        $worded = 0;
        $shaped = 0;
        foreach ($fresh as $i => $u) {
            $shape = false;
            $inListing = false;
            foreach ($read as $r) {
                if (!CrawlScope::sameShape($r, $u)) { continue; }
                $shape = true;
                if (isset($whole[$r])) { $inListing = true; break; }
            }
            if (!$shape) { continue; }
            $shaped++;
            $w = self::urlWords($u);
            if ($w !== []) { $worded++; }
            $hit = count(array_intersect($w, $this->words));
            if ($hit > 0 || $inListing || $trusted) { $scored[] = [-$hit, $i, $u]; }
        }
        sort($scored);
        $target = (int) ($this->budget['target_rows'] ?? 0);
        $max = (int) min((int) $this->settings()['sitemap_reads'], $target > 0 ? 2 * $target : PHP_INT_MAX);
        $out = [];
        foreach (array_slice($scored, 0, $max) as [, , $u]) {
            $c = new Cursor(Cursor::SEED_URL, $u, Cursor::hostOf($u), ['follow' => true, 'crawl' => self::SITEMAP, 'query' => (string) $root->value], Cursor::FROM_POLICY, $root->id());
            if ($frontier->add($c)) { $out[] = $c; }
        }
        $j['queued'] = count($out);
        $include = $j['request']->include;
        unset($j);
        if ($listed === []) {
            $msg = 'The sitemaps of ' . $host . ' list no address of its detail pages\' layout (' . implode(', ', $include) . '): nothing to read';
        } else {
            $named = count(array_filter(array_slice($scored, 0, count($out)), static fn(array $x): bool => $x[0] < 0));
            $msg = count($listed) . ' ' . (count($listed) === 1 ? 'address' : 'addresses') . ' listed on ' . $host . ', ' . count($fresh) . ' not read yet: ';
            $msg .= match (true) {
                $out !== [] => count($out) . ' of its detail pages\' shape to read' . ($named > 0 ? ' (' . $named . ' naming the request\'s words)' : ''),
                $shaped === 0 => 'none has the address shape of its detail pages read, none read',
                $worded === 0 => 'their addresses carry no words to tell which fit the request, none read',
                default => 'none names the request\'s words, none read',
            };
        }
        $events->notice($msg);
        $this->decide(self::SITEMAP, $host, 'listed', $msg, ['listed' => count($listed), 'queued' => count($out)]);
        return $out;
    }

    /** The listings the pass read on $host (the plan's own walks, not a crawl's pages or a followed page). @return list<string> */
    private function listingsRead(string $host, Frontier $frontier): array
    {
        $out = [];
        foreach ($frontier->all() as $c) {
            if (!in_array($c->kind, [Cursor::LISTING, Cursor::SEED_URL], true) || self::isCrawl($c) || !empty($c->params['follow']) || $c->isLeadFollowUp()) { continue; }
            if (self::bare($c->host) === $host && $c->pagesRead >= 1) { $out[] = $c->value; }
        }
        return $out;
    }

    /** The words of an address's path, folded: words of 3 letters or more, and numbers of 4 digits (a year; a longer number is an id). @return list<string> */
    public static function urlWords(string $url): array
    {
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        return array_values(array_unique(array_filter(self::fold($path), [self::class, 'telling'])));
    }

    /** A word that tells pages apart: 3 letters or more with no digit, or a number of 4 digits (a year the request names). */
    public static function telling(string $w): bool
    {
        return preg_match('/^\d{4}$/', $w) === 1 || (mb_strlen($w) >= 3 && preg_match('/\d/', $w) !== 1);
    }

    /** Words of a text, lower case, accents left out (an address writes them so). @return list<string> */
    public static function fold(string $text): array
    {
        $t = function_exists('transliterator_transliterate') ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text) : mb_strtolower($text);
        return preg_split('/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Credits a job used, on the pass's meter, each once across passes (CrawlJobRecord::meter): a
     * handled page's credits as it is handled; $used, the job's credits_used, at its end.
     */
    private function meterCredits(string $id, float $handled, ?float $used = null): void
    {
        [$record, $due] = $this->jobs[$id]['record']->meter($handled, $used);
        $this->jobs[$id]['record'] = $record;
        $n = (int) round($due);
        if ($n <= 0) { return; }
        $this->meter->record($this->instance, '/crawl', $n, $n * $this->usdPer1000 / 1000);
        $this->meter->holdLess($this->jobs[$id]['hold'] ?? null, $n);   // billed now: no longer held for the job
        $this->jobs[$id]['metered'] += $n;
    }

    /**
     * What a job may still bill (its own cap less what its earlier passes metered) held on the pass's meter while it runs, so
     * that the pass's reads never spend it too (CostMeter::hold: the pass's credit cap); at most what the cap leaves (a job
     * an earlier pass started bills whatever this pass does). Its hold id; 0 with no cap or nothing to hold.
     */
    private function holdFor(CrawlJobRecord $record, CrawlRequest $request): int
    {
        $rest = $request->maxCredits === null ? 0 : max(0, (int) ceil($request->maxCredits - $record->creditsMetered));
        $left = $this->meter->left();
        if ($left === null || $rest === 0) { return 0; }
        return $this->meter->hold(min($rest, $left)) ?? 0;
    }

    /**
     * The job is over for this pass: its status read (what it used past the pages handled is metered
     * too: billed is billed), and the host's verdict kept in the host knowledge. $cancel: the job is
     * still running and is cancelled (nothing new starts; its pages stay readable until the retention).
     */
    private function closeJob(string $id, PassEvents $events, bool $cancel): void
    {
        $j = &$this->jobs[$id];
        if (!empty($j['closed'])) { unset($j); return; }
        $j['closed'] = true;
        $now = ($this->clock)();
        try {
            $job = $cancel ? $this->client->cancel($j['record']->jobId) : $this->client->status($j['record']->jobId);
            $j['record'] = ($cancel ? $j['record']->withCancelAsked($now) : $j['record'])->withJob($job, $now);
            $j['counts'] = $job->counts;
            // Billed past the pages handled (pages in flight, or read after the cursor): on the meter too, once.
            $this->meterCredits($id, 0.0, $job->creditsUsed);
        } catch (CrawlError) {
            // The job is gone or the API did not answer: its verdict is what its pages said.
        }
        $this->store->save($j['record']);
        $this->meter->release($j['hold'] ?? null);   // the job is over for this pass: what it billed is on the meter
        $tally = $j['tally'];
        $verdict = $tally->verdict($j['host']);
        $counts = $tally->counts($j['host']);
        $reasons = array_intersect_key($counts, array_flip([...CrawlPage::SITE_CLASSES, ...CrawlPage::JOB_CLASSES]));
        $read = (int) ($counts['done'] ?? 0);
        if ($counts['pages'] > 0) { $this->hosts?->noteCrawl($j['host'], $verdict, $j['tool'], $read, $reasons, $now); }
        $j['verdict'] = $verdict;
        $tool = $j['tool'];
        $host = $j['host'];
        $credits = $j['metered'];
        $stop = $j['record']->stopReason;
        unset($j);
        if ($verdict === CrawlHostTally::REFUSED) {
            $events->notice($host . ' refused the crawl (' . implode(', ', array_keys(array_filter($reasons))) . '): out of reach for it, not counted as a site without rows');
        } elseif ($tool === self::TOOL) {
            $events->notice('Crawl of ' . $host . ': ' . $read . ' ' . ($read === 1 ? 'page' : 'pages') . ' read for ' . (int) $credits . ' credits'
                . ($stop !== null ? ' (it stopped: ' . str_replace('_', ' ', $stop) . ')' : '') . ($cancel ? ', cancelled at the pass end' : ''));
        }
        $this->decide($tool, $host, 'done', 'verdict ' . $verdict, ['read' => $read, 'credits' => $credits, 'stop' => $stop, 'reasons' => $reasons]);
    }

    // ---- the share and the pauses ----

    /** Steps of the pass so far (tick()), the steps the crawl's pages took, and the step each job last polled at. */
    private int $steps = 0;
    private int $crawlSteps = 0;
    /** @var array<string, int> root cursor id => the pass's step it last polled at */
    private array $polledAt = [];

    /**
     * A step of the pass ran ($c's): the crawl's share is counted in the pass's own steps, never in
     * rounds (a round can last the whole pass, and a share of each round would then never come).
     */
    public function tick(Cursor $c, Frontier $f): void
    {
        $this->steps++;
        $root = self::rootOf($c, $f);
        if ($root === null) { return; }
        if ($root === $c) { $this->polledAt[$c->id()] = $this->steps; return; }
        $this->crawlSteps++;
    }

    /**
     * How a crawl's steps run (Frontier::nextStep's $added): when due (due()), they take turns
     * with the plan's own pages, never ahead of its new searches; a job's own step (a poll, free)
     * is due every poll_every_steps steps of the pass; the pages it handed on are due while they
     * took less than the tool's share of the pass's steps (fraction()). Null for any other cursor.
     *
     * @return ?array{tool: string, share: int, ahead: bool}
     */
    public function share(Cursor $c, Frontier $f): ?array
    {
        $root = self::rootOf($c, $f);
        if ($root === null) { return null; }
        $tool = (string) $root->params['crawl'];
        return ['tool' => $c === $root ? $tool . '#job' : $tool, 'share' => PHP_INT_MAX, 'ahead' => true];
    }

    /** True when a crawl cursor may step now: its job's poll every poll_every_steps steps; its pages within the tool's share of the pass's steps. */
    public function due(Cursor $c, Frontier $f): bool
    {
        $root = self::rootOf($c, $f);
        if ($root === null) { return true; }
        if ($root === $c) {
            $at = $this->polledAt[$c->id()] ?? null;
            return $at === null || $this->steps - $at >= (int) $this->settings()['poll_every_steps'];
        }
        return $this->crawlSteps < max(1, (int) ceil($this->fraction((string) $root->params['crawl']) * $this->steps));
    }

    /**
     * The tool's share of the pass's steps, earned by its learned value (right rows per 100 credits)
     * for the kind against the plan's own searches': no data, explore_share (a quarter); as good or
     * better, that share times its value over theirs, at most max_step_share (a half); worse,
     * worse_share (a tenth). The plan's own new searches always go first.
     */
    public function fraction(string $tool): float
    {
        $p = $this->policySettings();
        $s = $this->settings();
        $st = ToolOutcomes::stats($this->outcomes, $tool, $this->kind, (int) $p['min_rows_for_precision']);
        if (!$st['kind_data']) { return (float) $p['explore_share']; }
        $value = (float) ($st['correct_per_100_credits'] ?? 0.0);
        $plan = null;
        foreach (array_unique(['serp:' . $this->ownType, 'serp:search']) as $t) {
            $x = ToolOutcomes::stats($this->outcomes, $t, $this->kind, (int) $p['min_rows_for_precision']);
            if ($x['kind_data']) { $plan = max($plan ?? 0.0, (float) ($x['correct_per_100_credits'] ?? 0.0)); }
        }
        if ($plan === null || $value >= $plan) {
            $ratio = $plan === null || $plan <= 0.0 ? PHP_FLOAT_MAX : $value / $plan;
            return (float) min((float) $s['max_step_share'], (float) $p['explore_share'] * $ratio);
        }
        return (float) $s['worse_share'];
    }

    /** The crawl job a cursor is, or was handed on by; null for any other cursor. */
    private static function rootOf(Cursor $c, Frontier $f): ?Cursor
    {
        $root = $c;
        for ($i = 0; $i < 4 && $root->parent !== null; $i++) {
            $up = $f->get($root->parent);
            if ($up === null) { break; }
            $root = $up;
        }
        return self::isRoot($root) ? $root : null;
    }

    /** @var array<string, true> root cursor id => its last step got no answer (busy, unavailable) */
    private array $unanswered = [];

    /**
     * True when a job still running may poll again in the same round: its last step was answered and
     * it polled fewer than max_polls_per_pass times. A job the API did not answer waits for the next
     * round, so a pass never loops on a job it cannot read.
     */
    public function pollAgain(Cursor $root): bool
    {
        $id = $root->id();
        return !isset($this->unanswered[$id]) && (int) ($this->jobs[$id]['polls'] ?? 0) < (int) $this->settings()['max_polls_per_pass'];
    }

    /** True when the cursor's crawl tool is paused for the rest of the pass. */
    public function paused(Cursor $c, Frontier $f): bool
    {
        $root = self::rootOf($c, $f);
        return $root !== null && isset($this->paused[(string) $root->params['crawl']]);
    }

    /** After a step of a crawl's pages: a tool whose pages gave no row after pause_after_pages pages is paused for the pass, its jobs cancelled. */
    public function afterStep(string $tool, ToolLedger $ledger, PassEvents $events): void
    {
        if (!in_array($tool, [self::TOOL, self::SITEMAP], true) || isset($this->paused[$tool])) { return; }
        $t = $ledger->totals($tool);
        if ($t['entities'] + $t['merged'] > 0 || $t['pages'] < (int) $this->settings()['pause_after_pages']) { return; }
        $this->paused[$tool] = $t['pages'] . ' pages read gave no row';
        $events->notice('Stopped reading ' . ($tool === self::SITEMAP ? 'sitemap-listed pages' : 'crawled pages') . ' for the rest of this pass: ' . $this->paused[$tool]);
        foreach ($this->jobs as $id => $j) {
            if ($j['tool'] === $tool && empty($j['closed'])) { $this->closeJob((string) $id, $events, !$j['record']->finished); }
        }
        $this->decide($tool, '', 'pause', $this->paused[$tool]);
    }

    /** @var ?\Closure(string, string, float, float): ?string the last word on a walk the quote fits (useStartGate) */
    private ?\Closure $gate = null;

    /**
     * Engine v2 (the parked v2_crawl): a walk whose quote fits starts only when $gate (the tool, the host, the quote's credits a
     * page, the host's measured rows a page) says nothing against it; what it says is the walk's reason to be skipped.
     *
     * @param ?\Closure(string, string, float, float): ?string $gate
     */
    public function useStartGate(?\Closure $gate): void
    {
        $this->gate = $gate;
    }

    /**
     * Engine v2 (the parked v2_crawl): the jobs of $tool on $host stop for the rest of the pass, a running one cancelled (no
     * billing runs on), its verdict kept as at a pass's end; the host is not crawled again with that tool in this pass.
     */
    public function stopHost(string $tool, string $host, string $why, PassEvents $events): void
    {
        $host = self::bare($host);
        $this->tried[$host . '|' . $tool] = true;
        foreach ($this->jobs as $id => $j) {
            if ($j['tool'] !== $tool || self::bare((string) $j['host']) !== $host || !empty($j['closed'])) { continue; }
            $this->decide($tool, $host, 'stop', $why);
            $this->closeJob((string) $id, $events, !$j['record']->finished);
        }
    }

    /** The pass is over: a job still running is cancelled (no billing runs on), each job's verdict kept; its record stays for the next pass. */
    public function finish(PassEvents $events): void
    {
        foreach ($this->jobs as $id => $j) {
            if (empty($j['closed'])) { $this->closeJob((string) $id, $events, !$j['record']->finished); }
        }
    }

    /** True when the crawl did anything this pass (a decision or a job): only then is it said in the pass's tool trace. */
    public function active(): bool
    {
        return $this->decisions !== [] || $this->jobs !== [];
    }

    /** The pass's crawl decisions and jobs, for its tool trace. @return array<string,mixed> */
    public function trace(): array
    {
        $jobs = [];
        foreach ($this->jobs as $j) {
            $r = $j['record'];
            $jobs[] = ['tool' => $j['tool'], 'host' => $j['host'], 'job' => $r->jobId, 'status' => $r->status, 'stop' => $r->stopReason, 'resumed' => $j['resumed'],
                'pages_handled' => $j['handled'], 'listed' => count($j['listed']), 'queued' => $j['queued'], 'credits' => $j['metered'],
                'verdict' => $j['verdict'] ?? null, 'max_pages' => $j['request']->maxPages, 'max_credits' => $j['request']->maxCredits,
                'job_counts' => $j['counts'] ?? null, 'polls' => $j['polls'] ?? 0] + (($j['role'] ?? '') !== '' ? ['planned' => $j['role']] : []);
        }
        return ['decisions' => $this->decisions, 'jobs' => $jobs, 'paused' => $this->paused, 'no_access' => $this->noAccess];
    }

    /** @param array<string,mixed> $extra */
    private function decide(string $tool, string $host, string $action, string $why, array $extra = []): void
    {
        $this->decisions[] = ['tool' => $tool, 'host' => $host, 'action' => $action, 'why' => $why] + $extra;
    }

    /** @return array<string, int|float> */
    private function settings(): array
    {
        return self::settingsOver($this->settings);
    }

    /**
     * The tool's knobs: the catalog's `crawl` block over its defaults (what a planned crawl is sized by at plan time too).
     *
     * @param array<string, int|float> $catalog
     * @return array<string, int|float>
     */
    public static function settingsOver(array $catalog): array
    {
        return array_replace(self::DEFAULTS, $catalog);
    }

    /** @return array<string, int|float> the tool policy's shared knobs this tool is judged by */
    private function policySettings(): array
    {
        return array_replace(['min_precision' => 0.5, 'min_rows_for_precision' => 10, 'pause_after_calls' => 3, 'explore_share' => 0.25], $this->policy);
    }

    private static function bare(string $host): string
    {
        $h = strtolower(trim($host));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
