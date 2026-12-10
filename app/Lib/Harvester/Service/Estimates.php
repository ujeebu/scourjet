<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Campaign\CampaignScheduler;
use App\Lib\Harvester\Domain\{Dataset, SearchState, TimeLimit};
use App\Lib\Harvester\Enrich\{DetailPhase, GapFillCandidates, PageLinks, RevealCandidates, RowPages};
use App\Lib\Harvester\Entity\{EntityIndex, Normalizer};
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\{HarvesterConfig, JobConfig};
use App\Lib\Harvester\Knowledge\{HostKnowledge, KnowledgeScope};
use App\Lib\Harvester\Read\{PageCache, PageCountry, UjeebuPageReader};
use App\Lib\Harvester\Reveal\{PageLayout, RevealControls, RevealDrivers, RevealPageReader, RevealRecipe, RevealVocabulary};

/**
 * What a pass will take, worked out with the code the pass runs: the pass, fill, relink and
 * detail-backlog estimates and the measured cost per page. Which detail pages a search still
 * reads is DetailPhase's answer, over the search's own frontier; which pages a fill reads for a
 * row is GapFillCandidates' (the detail phase's drops honoured).
 */
final class Estimates
{
    /** Credits per page read when neither the search, the dataset nor the host knowledge measured any. */
    public const DEFAULT_CREDITS_PER_PAGE = 10.0;
    /** Seconds per page read when no pass has recorded its pages yet. */
    private const DEFAULT_SECONDS_PER_PAGE = 5.0;

    public function __construct(
        private readonly HarvesterConfig $config,
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly FrontierService $frontiers,
        HostKnowledge|KnowledgeScope $hostKnowledge,
        private readonly PageCacheService $pageCaches,
        private readonly RunJournal $journal,
        private readonly BudgetLedger $ledger,
        /** The credits a search's credit limits count (Dataset => Spend\LimitCredits: the search loop's); null: as LimitCredits::of with no rate. */
        private readonly ?\Closure $limitCredits = null,
    ) {
        $this->knowledge = $hostKnowledge instanceof KnowledgeScope ? $hostKnowledge : KnowledgeScope::single($hostKnowledge);
    }

    /** Whose host knowledge a dataset's estimates read: its workspace's (KnowledgeScope). */
    private readonly KnowledgeScope $knowledge;

    private function knowledgeOf(Dataset $ds): HostKnowledge
    {
        return $this->knowledge->forDataset($ds);
    }

    /**
     * What the next pass of the search is expected to take, and what is left to finish. The work:
     * the pages a pass reads (this search's recent passes, else the dataset's earlier runs; detail
     * pages included) plus, for a new search's first pass ($newSearch: Find more), the detail
     * pages the hosts' earlier rows still need and the reveal reads (revealPages, priced as the
     * host knowledge measured reveals). A page served from a saved copy the pass may use
     * costs no credits and no fetch time (as in fillEstimate); a new search reads fresh, so none of
     * its pages is saved yet.
     *
     * The top-level figures are **this pass**: what fits in the pass's caps (its credit cap and
     * what is left of the search's, and its time less the closing fill's reserve, within what is
     * left of the search's time). `to_finish` is the whole of it: the pages, credits, time and
     * reading-LLM cost, the passes it takes at a pass's caps, and whether the search's own credit
     * and time limits leave room for it. Null when no pass ever recorded its pages.
     *
     * @return array{credits: float, seconds: float, pages: int, llm_usd: float,
     *     to_finish: array{credits: float, seconds: float, pages: int, llm_usd: float, passes: int, within_limits: bool, in_time: float}}|null
     */
    public function passEstimate(string $datasetId, bool $newSearch = false): ?array
    {
        return $this->estimateOf($this->records->get($datasetId), $newSearch, $this->ledger->llmUsdPerPage($datasetId));
    }

    /** passEstimate of $ds as given (its search as the caller holds it), its reading AI at $llmPerPage a page. */
    private function estimateOf(Dataset $ds, bool $newSearch, float $llmPerPage): ?array
    {
        $datasetId = $ds->id;
        $log = $newSearch ? [] : array_slice(array_values(array_filter((array) ($ds->search['passLog'] ?? []), static fn($p) => (int) ($p['pages'] ?? 0) > 0)), -5);
        $reveal = 0;
        if ($log !== []) {
            $pages = (int) round(array_sum(array_map(static fn($p) => (int) $p['pages'], $log)) / count($log));
            $fresh = $pages;
        } else {
            $history = $this->journal->runHistory($datasetId);
            if ($history['runs'] === 0) {
                return null;
            }
            $listing = (int) round($history['pages'] / $history['runs']);
            // The detail and reveal pages read every row with its saved pages (seconds on a large search): worked out once per
            // change to what they read (the rows, the runs, the frontier, the columns, the day for pages that expire), not on
            // every page that says the price (Start over's confirm, the Find more card).
            [$detailN, $detailFresh, $revealN, $reveal] = $this->rows->cached($datasetId, $newSearch ? 'estimate_new' : 'estimate', self::pagesKey($ds, $newSearch, $history, $this->frontiers->frontier($datasetId)), function () use ($ds, $newSearch): array {
                $prepared = $this->prepared($ds, $newSearch);
                $detail = $this->detailPages($ds, $newSearch, $prepared);
                $revealed = $this->revealPages($ds, $newSearch, $prepared);
                return [$detail['pages'], $detail['fresh'], $revealed['pages'], $revealed['fresh']];
            });
            $pages = $listing + (int) $detailN + (int) $revealN;
            $fresh = $listing + (int) $detailFresh + (int) $reveal;
        }
        [$perPage, $secondsPerPage] = $this->perPage($ds);
        if ($reveal > 0 && $fresh > 0) {
            // A reveal is a rendered scrape with a script: priced as reveals were measured (else as
            // the saved JS pages cost, else as any page), blended into the pass's price per page.
            $price = $this->revealPrice($ds) ?? $perPage;
            $perPage = (($fresh - $reveal) * $perPage + $reveal * $price) / $fresh;
        }
        return $this->fit($ds, $newSearch, $pages, $fresh, $perPage, $secondsPerPage, $llmPerPage);
    }

    /**
     * The search's next run, the one estimate every place that says it reads (the decision past a limit, Retry, the
     * plan-ready card, Find more and its card made again): passEstimate's ($newSearch: of a new search, Find more), else
     * what the search's own passes took on average (their page credits, seconds and AI), so a search that ran always
     * says what its runs took. Its AI a page leaves the planning out (BudgetLedger::readingUsdPerPage): a one-off, charged
     * with run 1, it never scales with the pages a run reads. Its AI, when the estimate has none, is the passes' average, as
     * the run gate has always taken it; at four places, as every estimate's. Null when no pass spent or took anything.
     *
     * $as: the search as the caller holds it, when that is ahead of the stored one (the run gate decides on the search with
     * its latest run folded in, before it is saved): the estimate, what finishing takes and whether the limits leave room
     * for it read that run too.
     *
     * @return array{credits: float, seconds: float, llm_usd: float, to_finish?: array}|null
     */
    public function nextRun(string $datasetId, bool $newSearch = false, ?SearchState $as = null): ?array
    {
        $ds = $this->records->get($datasetId);
        if ($as !== null) { $ds = $ds->with(['search' => $as->toArray()]); }
        $average = self::onAverage($as ?? (isset($ds->search['id'], $ds->search['status']) ? SearchState::fromArray($ds->search) : null));
        $est = $this->estimateOf($ds, $newSearch, $this->ledger->readingUsdPerPage($datasetId));
        if ($est === null) { return $average; }
        $ai = (float) ($est['llm_usd'] ?? 0.0);
        return array_replace($est, ['llm_usd' => round($ai > 0.0 ? $ai : (float) ($average['llm_usd'] ?? 0.0), 4)]);
    }

    /**
     * What a pass of the search session $s took on average: its page credits, seconds and AI over its passes; null with
     * no pass, or none that spent or took anything.
     *
     * @return array{credits: float, seconds: float, llm_usd: float}|null
     */
    private static function onAverage(?SearchState $s): ?array
    {
        if ($s === null || $s->passes <= 0) { return null; }
        $avg = ['credits' => $s->credits / $s->passes, 'seconds' => (float) $s->activeSeconds / $s->passes, 'llm_usd' => round($s->aiUsd() / $s->passes, 4)];
        return $avg['credits'] > 0.0 || $avg['seconds'] > 0.0 || $avg['llm_usd'] > 0.0 ? $avg : null;
    }

    /**
     * A first pass no pass of the dataset has measured yet (a new search, or one started over):
     * the plan's own credit estimate ($plannedCredits, PlanVersion::creditEstimate perCycle) as
     * pages at the cost per page the host knowledge gives, fitted to the pass's caps like
     * passEstimate. Null without a planned figure.
     *
     * @return array{credits: float, seconds: float, pages: int, llm_usd: float, to_finish: array}|null
     */
    public function plannedFirstPass(string $datasetId, float $plannedCredits): ?array
    {
        if ($plannedCredits <= 0) { return null; }
        $ds = $this->records->get($datasetId);
        [$perPage, $secondsPerPage] = $this->perPage($ds);
        $pages = max(1, (int) round($plannedCredits / max(0.01, $perPage)));
        return $this->fit($ds, true, $pages, $pages, $perPage, $secondsPerPage, $this->ledger->llmUsdPerPage($datasetId));
    }

    /**
     * $pages pages ($fresh of them fetched, the rest saved and free) against the caps of the next
     * pass and of the search (see passEstimate).
     */
    private function fit(Dataset $ds, bool $newSearch, int $pages, int $fresh, float $perPage, float $secondsPerPage, float $llmPerPage): array
    {
        $state = !$newSearch && is_array($ds->search) && isset($ds->search['id']) ? SearchState::fromArray($ds->search) : null;
        // A new search (Find more) starts from the dataset's saved limits; the current one from its own.
        $limits = SearchLoop::budgeted($state?->limits ?? array_replace(SearchState::defaultLimits(), self::savedLimits($ds)));
        // No credit limit (SearchState::NO_CREDIT_LIMIT): nothing ends it on credits, its passes read in the engine's default credits.
        $limited = SearchState::creditsLimited($limits);
        $creditsLeft = $limited ? max(0.0, (float) $limits['max_credits'] - ($state?->credits ?? 0.0)) : INF;
        // The run's time limit (TimeLimit): what its passes have not run yet.
        $secondsLeft = max(0, TimeLimit::clamp((int) $limits['max_seconds']) - ($state?->activeSeconds ?? 0));
        // A pass's own caps (EngineRunExecutor): its credit cap, and its deadline (the time its run has left) less the share
        // of time kept for the closing gap fill (discovery, detail reads included, stops before it).
        $passCredits = $limited ? (float) (EngineRunExecutor::engineBudget($ds->budget)['max_credits'] ?? JobConfig::DEFAULT_MAX_CREDITS) : (float) JobConfig::DEFAULT_MAX_CREDITS;
        $discovery = $secondsLeft * (1 - CampaignScheduler::FILL_RESERVE);
        $capacity = static fn(float $credits, float $seconds): int => (int) min(
            $perPage > 0 ? floor($credits / $perPage) : PHP_INT_MAX,
            $secondsPerPage > 0 ? floor($seconds / $secondsPerPage) : PHP_INT_MAX);
        $fits = min($fresh, $capacity(min($passCredits, $creditsLeft), $discovery));
        // The pass the search's credit limit does not cut short: what an OK to go past the limit starts (SearchLoop rule 9).
        $whole = min($fresh, $capacity($passCredits, $discovery));
        $perPass = max(1, $capacity($passCredits, $discovery));
        $thisPages = $pages - $fresh + $fits;
        // The share of the work the run reads before its time limit, when the time is what stops it (the credits it may spend
        // last longer): 1 when the work fits in its time, or its credit limit comes first.
        $inTime = $secondsPerPage > 0 ? floor($discovery / $secondsPerPage) : INF;
        $byCredits = $perPage > 0 ? floor($creditsLeft / $perPage) : INF;
        $timeShare = $fresh > 0 && $inTime < $fresh && $inTime < $byCredits ? round($inTime / $fresh, 4) : 1.0;
        return [
            'credits' => $fits * $perPage,
            'seconds' => $fits * $secondsPerPage,
            // Entries only named, not rows yet: the next pass follows them (Campaign\LeadBook).
            'leads' => (int) ($ds->stats['leads']['count'] ?? 0),
            'pages' => $thisPages,
            'llm_usd' => round($thisPages * $llmPerPage, 4),
            'to_finish' => [
                'credits' => $fresh * $perPage,
                'seconds' => $fresh * $secondsPerPage,
                'pages' => $pages,
                'llm_usd' => round($pages * $llmPerPage, 4),
                'passes' => max(1, (int) ceil($fresh / $perPass)),
                // Finishing against the search's credit cap in the credits its limits count (hosted the AI too: the card says
                // what finishing takes in those credits, so it says whether the limits allow it in them).
                'within_limits' => (!$limited || $this->limitsOf($ds)->fitsCap($ds, $state, $fresh * $perPage, $pages * $llmPerPage, (float) $limits['max_credits']))
                    && $fresh * $secondsPerPage <= $secondsLeft,
                // Below 1: the run likely stops at its time limit, this share of the way (the plan card says it, its rows follow).
                'in_time' => $timeShare,
            ],
        ] + ($whole > $fits ? ['past_limit' => [
            // What the run takes when the search's credit limit leaves it less than a whole pass: the whole pass, which an OK
            // to go past the limit starts, as the limit is raised past it (SearchLoop::approvedLimits).
            'credits' => $whole * $perPage,
            'seconds' => $whole * $secondsPerPage,
            'pages' => $pages - $fresh + $whole,
            'llm_usd' => round(($pages - $fresh + $whole) * $llmPerPage, 4),
        ]] : []);
    }

    /** The credits $ds's search's credit limits count (Spend\LimitCredits). */
    private function limitsOf(Dataset $ds): Spend\LimitCredits
    {
        return $this->limitCredits !== null ? ($this->limitCredits)($ds) : Spend\LimitCredits::of($ds, null);
    }

    /** The search limits the dataset's budget sets, as the search loop reads them (SearchLoop::limitsOfBudget). */
    private static function savedLimits(Dataset $ds): array
    {
        return SearchLoop::limitsOfBudget($ds->budget);
    }

    /**
     * What filling $fields for the existing rows would take. A row is usable when it has a page
     * to read: its detail page (1 page), and its own site's home and contact pages (2 pages)
     * when a url, email or phone field is wanted. Ujeebu credits = the pages of rows that need a
     * fresh read times the recent credits per page read (the search's passLog); every page is
     * one reading-LLM read, priced apart in USD. A row counts as from saved pages only when all
     * its known pages are saved and fresh (the contact page is found on the home page, and is
     * taken as saved with it).
     *
     * @param list<string> $fields
     * @return array{rows:int, usable:int, cached:int, fresh:int, pages:int, credits:int, llm_usd:float, seconds:int}
     */
    public function fillEstimate(string $datasetId, array $fields): array
    {
        $ds = $this->records->get($datasetId);
        $all = $this->rows->rows($datasetId, ['includeCut' => true]);
        $normalizer = Normalizer::forLocation($ds->sources['serp_location'] ?? null, EntityIndex::listingHostsOf($all, $ds->schema));
        $key = (string) ($ds->search['id'] ?? '');
        $drops = $this->detailPhase($ds, false)->drops();   // the gap fill honours the detail phase's drops
        $cache = $this->pageCaches->pageCache($ds);
        $rows = 0; $usable = 0; $cached = 0; $pages = 0; $freshPages = 0;
        foreach ($all as $row) {
            if ($row->reviewState === 'cut') { continue; }
            $rows++;
            $want = GapFillCandidates::wantedFields($row, $ds->schema, $key, $fields);
            $plan = $want !== [] ? GapFillCandidates::plan($row, $ds->schema, $want, $normalizer, $drops) : ['pages' => 0];
            if ($plan['pages'] === 0) { continue; }
            $usable++;
            $pages += $plan['pages'];
            $saved = $cache !== null;
            foreach (['detail', 'site'] as $k) {
                if ($saved && $plan[$k] !== null && !$this->servedFromCache($cache, $plan[$k], $ds)) { $saved = false; }
            }
            if ($saved) { $cached++; } else { $freshPages += $plan['pages']; }
        }
        [$perPage, $secondsPerPage] = $this->perPage($ds);
        return [
            'rows' => $rows,
            'usable' => $usable,
            'cached' => $cached,
            'fresh' => $usable - $cached,
            'pages' => $pages,
            'credits' => (int) ceil($freshPages * $perPage),
            'llm_usd' => round($pages * BudgetLedger::LLM_USD_PER_READ, 4),
            'seconds' => (int) ceil($freshPages * $secondsPerPage),
        ];
    }

    /** A record read of $url would be answered from a saved copy (the modes the reader looks up for its host, from the page's country). */
    private function servedFromCache(PageCache $cache, string $url, Dataset $ds): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $cache->has($url, UjeebuPageReader::recordCacheModes($cache->hostOptions($host), $this->config->ujeebuRouterMode(), $this->pageCountry($ds)?->of($url)));
    }

    /** @var array<string, ?PageCountry> what decides a search's page countries (its place, request and routing) => them */
    private array $pageCountries = [];

    /**
     * The countries $ds's pages are read from, as its pass reads them (Read\PageCountry; EngineRunExecutor::pageCountryOn):
     * its saved copies are keyed by them. Null where a pass sends none.
     */
    private function pageCountry(Dataset $ds): ?PageCountry
    {
        $src = (array) $ds->sources;
        $key = md5((string) json_encode([$src['serp_location'] ?? null, $src['location'] ?? null, (string) $ds->objective, (array) $ds->providers]));
        if (!array_key_exists($key, $this->pageCountries)) {
            $this->pageCountries[$key] = EngineRunExecutor::pageCountryOn(\App\Lib\Harvester\Llm\ActiveLlmTape::get())
                ? PageCountry::installed($src, (string) $ds->objective, (array) $ds->providers) : null;
        }
        return $this->pageCountries[$key];
    }

    /**
     * Measured credits and seconds per page fetched (fresh reads only — saved copies are free —
     * proxy step-ups and searches included in the credits): this search's recent passes, else
     * the dataset's earlier runs, else what the host knowledge measured on the hosts of the
     * dataset's frontier (any host when none of those), else DEFAULT_CREDITS_PER_PAGE. A self-hosted install whose search
     * and page providers bill in their own units (no Ujeebu key: Credits\CreditsService::apply) meters no credit: none a page.
     *
     * @return array{0: float, 1: float}
     */
    public function perPage(Dataset $ds): array
    {
        [$credits, $seconds] = $this->measuredPerPage($ds);
        return [\App\Lib\Credits\CreditsService::apply($ds->workspaceId) ? $credits : 0.0, $seconds];
    }

    /** perPage(), its credits whatever the install's providers. @return array{0: float, 1: float} */
    private function measuredPerPage(Dataset $ds): array
    {
        $recent = array_slice(array_values(array_filter((array) ($ds->search['passLog'] ?? []), static fn($p) => (int) ($p['pages'] ?? 0) > 0)), -5);
        $pages = array_sum(array_map(static fn($p) => (int) $p['pages'], $recent));
        if ($pages > 0) {
            return [
                array_sum(array_map(static fn($p) => (float) ($p['credits'] ?? 0), $recent)) / $pages,
                array_sum(array_map(static fn($p) => (float) ($p['seconds'] ?? 0), $recent)) / $pages,
            ];
        }
        $history = $this->journal->runHistory($ds->id);
        if ($history['pages'] > 0) {
            return [$history['credits'] / $history['pages'], $history['seconds'] / $history['pages']];
        }
        $hosts = array_values(array_filter(array_map(static fn(array $c): string => (string) ($c['host'] ?? ''),
            (array) ($this->frontiers->frontier($ds->id)['cursors'] ?? []))));
        return [$this->knowledgeOf($ds)->creditsPerPage($hosts) ?? self::DEFAULT_CREDITS_PER_PAGE, self::DEFAULT_SECONDS_PER_PAGE];
    }

    /**
     * The detail-phase pages a pass would read beyond its listings ($newSearch: the next search's
     * first pass), and how many of them are fetched: the free links from saved copies first, as
     * the pass gets them; then, when the search relinks (its first pass over an earlier search's
     * frontier), the listing pages read again; and per host the backlog's detail pages and the
     * relinked rows'. A detail page the pass may take from a saved copy is read but not fetched;
     * at most detail.max_per_host_pass pages are fetched on a host.
     *
     * @return array{pages: int, fresh: int}
     */
    public function detailPages(Dataset $ds, bool $newSearch = false, ?array $prepared = null): array
    {
        [$phase, $rows] = $prepared ?? $this->prepared($ds, $newSearch);
        $relink = $phase->rolledOver() ? $phase->relinkLinks($rows) : ['pages' => 0, 'details' => []];
        $byHost = $phase->backlogLinks($rows);
        foreach ($relink['details'] as $h => $links) {
            $byHost[$h] = array_merge($byHost[$h] ?? [], $links);
        }
        // A new search reads fresh: no page saved before it is used (SearchState::$freshReads).
        $cache = $newSearch ? null : $this->pageCaches->pageCache($ds);
        $cap = $this->config->detailMaxPerHostPass();
        $pages = $relink['pages'];
        $fresh = $relink['pages'];
        foreach ($byHost as $links) {
            $saved = $cache === null ? 0 : count(array_filter($links, fn(?string $u): bool => $u !== null && $this->servedFromCache($cache, $u, $ds)));
            $fetched = min($cap, count($links) - $saved);
            $pages += $saved + $fetched;
            $fresh += $fetched;
        }
        return ['pages' => $pages, 'fresh' => $fresh];
    }

    /**
     * The reveal reads a pass would add (harvester.yml reveal.enabled), and how many are fetched,
     * per host and page layout, for detail pages (rows lacking a field the host's detail pages
     * don't give) and single-record pages (rows read from one page of their own that left a
     * wanted field empty):
     *
     * - a layout with a working recipe in the host knowledge: each such page (at most
     *   detail.max_per_host_pass); one whose reveal under that same recipe is saved (page and
     *   log, RevealPageReader::cacheKey) is read but not fetched;
     * - a layout not tried yet (no recent failure on the host) whose saved pages show a reveal
     *   control of the fields' kinds: its probe, reveal.probe_pages pages.
     *
     * @return array{pages: int, fresh: int}
     */
    public function revealPages(Dataset $ds, bool $newSearch = false, ?array $prepared = null): array
    {
        $out = ['pages' => 0, 'fresh' => 0];
        if (!$this->config->revealEnabled()) {
            return $out;
        }
        [$phase, $rows] = $prepared ?? $this->prepared($ds, $newSearch);
        if ($phase->candidates() === []) {
            return $out;
        }
        $types = [];
        foreach ($ds->schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name !== '') {
                $types[$name] = $type;
            }
        }
        $cache = $newSearch ? null : $this->pageCaches->pageCache($ds);
        $driver = RevealDrivers::nameOf($this->config->revealDriver());
        $kindsOf = static fn(array $fields): array => array_values(array_unique(array_map(
            static fn(string $f): string => in_array($types[$f] ?? 'string', ['phone', 'email', 'url'], true) ? 'contact' : 'expand', $fields)));
        $controls = new RevealControls(RevealVocabulary::installed());
        $shows = static function (array $links, array $kinds) use ($cache, $controls): bool {
            foreach (array_slice($links, 0, 5) as $l) {
                foreach ($cache?->copiesOf($l) ?? [] as $c) {
                    if ($controls->has($c['body'], $kinds)) {
                        return true;
                    }
                }
            }
            return false;
        };
        // Per host and page layout: the pages to reveal, the fields wanted, and whether they are
        // detail pages (fields the detail pages don't give) or single-record pages.
        $groups = [];
        foreach ($rows as $row) {
            if ($row->reviewState === 'cut') {
                continue;
            }
            if (($row->source['source'] ?? '') === 'single-page') {
                $url = (string) ($row->source['url'] ?? '');
                $host = PageLinks::bare((string) parse_url($url, PHP_URL_HOST));
                $want = RevealCandidates::wantedOf($row, $phase->candidates());
                if ($host !== '' && $want !== []) {
                    $g = &$groups[$host . "\n" . PageLayout::of($url) . "\nsingle"];
                    $g['host'] = $host;
                    $g['layout'] = PageLayout::of($url);
                    $g['links'][] = $url;
                    $g['fields'] = array_values(array_unique(array_merge($g['fields'] ?? [], $want)));
                    unset($g);
                }
                continue;
            }
            $host = RowPages::listingHostOf($row);
            if ($host === null) {
                continue;
            }
            $dropped = array_values(array_intersect($phase->candidates(), $phase->dropped($host)));
            if ($dropped === [] || RevealCandidates::wantedOf($row, $dropped) === [] || ($l = RowPages::detailLinkOn($row, $ds->schema, $host)) === null) {
                continue;
            }
            $g = &$groups[$host . "\n" . PageLayout::of($l) . "\ndetail"];
            $g['host'] = $host;
            $g['layout'] = PageLayout::of($l);
            $g['links'][] = $l;
            $g['fields'] = array_values(array_unique(array_merge($g['fields'] ?? [], RevealCandidates::wantedOf($row, $dropped))));
            unset($g);
        }
        foreach ($groups as $g) {
            $working = $this->knowledgeOf($ds)->reveal($g['host'], $g['layout'], Frontier::DROP_TTL);
            $recipe = $working !== null ? RevealRecipe::tryFrom($working['recipe'], RevealVocabulary::installed()) : null;
            if ($recipe === null) {
                // Not tried yet: probed when no reveal failed there lately and a saved page shows a control.
                if (!$this->knowledgeOf($ds)->revealFailed($g['host'], Frontier::DROP_TTL) && $shows($g['links'], $kindsOf($g['fields']))) {
                    $n = min($this->config->revealProbePages(), count($g['links']));
                    $out['pages'] += $n;
                    $out['fresh'] += $n;
                }
                continue;
            }
            $links = array_slice($g['links'], 0, $this->config->detailMaxPerHostPass());
            // A page whose reveal under this very recipe is saved (page and log) is read for free.
            $key = RevealPageReader::cacheKey($driver, $recipe);
            $country = $this->pageCountry($ds);
            $saved = $cache === null ? 0 : count(array_filter($links, static function (string $u) use ($cache, $key, $country): bool {
                $mode = $key . PageCountry::modeSuffix($country?->of($u));   // as the reveal saves it (RevealPageReader::read)
                return $cache->get($u, $mode) !== null && $cache->get($u, $mode . RevealPageReader::LOG_SUFFIX) !== null;
            }));
            $out['pages'] += count($links);
            $out['fresh'] += count($links) - $saved;
        }
        return $out;
    }

    /**
     * What a reveal costs: as the host knowledge measured reveals, else as the dataset's saved
     * JS pages cost (a reveal is a rendered scrape), else null.
     */
    public function revealPrice(Dataset $ds): ?float
    {
        return $this->knowledgeOf($ds)->revealCreditsPerPage() ?? $this->pageCaches->pageCache($ds)?->meanCredits(';js');
    }

    /**
     * What a new search's re-reading of listing pages for detail links (see
     * CampaignOrchestrator, Find more) would take, after the free links from saved copies: the
     * listing pages its cursors read again, and at most one detail page per row that lacks its
     * link and a wanted field.
     *
     * @return array{pages: int, details: int}
     */
    public function relinkEstimate(Dataset $ds): array
    {
        [$phase, $rows] = $this->prepared($ds, true);
        return $phase->relinkEstimate($rows);
    }

    /**
     * The detail pages the dataset's rows still need: rows on a host whose detail pages hold
     * wanted fields (learned by the search's frontier, the host knowledge, or a relink, less
     * those dropped) that lack such a field never read there, after the free links from saved
     * copies.
     */
    public function detailBacklog(Dataset $ds, bool $newSearch = false): int
    {
        [$phase, $rows] = $this->prepared($ds, $newSearch);
        return $phase->backlog($rows);
    }

    /**
     * The dataset's detail phase as a pass of its search would see it ($newSearch: of the next
     * search, its frontier rolled over), the one the passes run, and the rows as they stand
     * once the pass gave them their links from saved copies (nothing is written).
     *
     * @return array{0: DetailPhase, 1: list<\App\Lib\Harvester\Domain\DatasetRow>}
     */
    private function prepared(Dataset $ds, bool $newSearch): array
    {
        $phase = $this->detailPhase($ds, $newSearch);
        $rows = $phase->start($this->rows->rows($ds->id))['rows'];
        return [$phase, $phase->attachBacklog($rows)['rows']];
    }

    /**
     * What the detail and reveal pages of an estimate read besides the rows: the runs so far ($history), the frontier, the
     * host knowledge (its file as written: any search's pass may teach a host), the columns and the settings the phases take,
     * the search it is for, and the day (saved pages expire).
     * @param array<string, mixed> $history @param array<string, mixed> $frontier
     */
    private function pagesKey(Dataset $ds, bool $newSearch, array $history, array $frontier): string
    {
        $file = $this->knowledgeOf($ds)->rules()->file();
        if ($file !== null) { clearstatcache(true, $file); }
        $knowledge = $file !== null && is_file($file) ? @filemtime($file) . ':' . @filesize($file) : '';
        return md5((string) json_encode([$newSearch, $newSearch ? null : ($ds->search['id'] ?? null), $history, $frontier, $knowledge, $ds->schema,
            $this->config->detailMaxPerHostPass(), $this->config->revealEnabled(), $this->config->detailLearnAfter(), $this->config->detailMissingShare(),
            gmdate('Y-m-d', \App\Lib\Clock::now())], JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** The dataset's detail phase for a pass of its search ($newSearch: of the next search). */
    private function detailPhase(Dataset $ds, bool $newSearch): DetailPhase
    {
        $searchId = $newSearch ? "\0estimate" : (string) ($ds->search['id'] ?? '');
        $cache = $this->pageCaches->pageCache($ds);
        return new DetailPhase($ds->schema, Frontier::fromArray($this->frontiers->frontier($ds->id), $searchId), $this->knowledgeOf($ds),
            $this->config->detailLearnAfter(), $this->config->detailMissingShare(),
            $cache === null ? null : static fn(string $url): array => array_column($cache->copiesOf($url), 'body'));
    }
}
