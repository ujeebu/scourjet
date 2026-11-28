<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\{CostMeter, Discoverer};
use App\Lib\Harvester\Frontier\{Cursor, Frontier, FrontierStore};

/**
 * Executes one step of a pass at a time and says what it did (StepResult): a cursor's step (its
 * pages through the page pipeline, then the detail pages of the rows it touched), a host's
 * backlog of detail pages, or the resolving of search links answered late. It keeps the
 * frontier current after each step (saved unless the run is halted), so a worker killed
 * mid-round resumes from there.
 */
final class CampaignStepper
{
    /** The cursor whose step is running (its pages' yield is credited to it). */
    private ?Cursor $cursor = null;
    /** @var list<string> detail links of the rows the running step inserted or merged into */
    private array $touched = [];
    /** @var list<string> queries searched this pass, in order */
    private array $usedQueries = [];

    /** @param array<string,scalar> $serpOpts the job's SERP options */
    public function __construct(
        private readonly Discoverer $discoverer,
        private readonly Frontier $frontier,
        private readonly FrontierStore $store,
        private readonly PagePipeline $pipeline,
        private readonly DetailReads $details,
        private readonly CampaignScheduler $scheduler,
        private readonly PassEvents $events,
        private readonly CostMeter $meter,
        private readonly array $serpOpts,
        private readonly int $pagesPerRound,
        private readonly int $queriesPerRound,
    ) {}

    /** The pass's accounting by tool (always kept: Knowledge\ToolOutcomes learns from it). */
    private ?ToolLedger $ledger = null;
    /** The parked tool policy (tool_policy), null when off: its tools take turns with the web searches, a paused tool waits. */
    private ?\App\Lib\Harvester\Discovery\ToolPolicy $policy = null;
    /** The tool of the step running (its pages' rows are that tool's). */
    private ?string $stepTool = null;

    public function useToolLedger(?ToolLedger $ledger): void { $this->ledger = $ledger; }

    public function useToolPolicy(?\App\Lib\Harvester\Discovery\ToolPolicy $policy): void { $this->policy = $policy; }

    /** The parked crawl tool (crawl_tool), null when off: its jobs' steps and pages run on its own share. */
    private ?CrawlTool $crawl = null;
    /** The pass's tally the crawl tool weighs a host's own rows by. */
    private ?PassTally $crawlTally = null;
    /** @var list<string> the listing pages the step's walk read (crawl tool on): what its pages' numbers are */
    private array $walkedPages = [];

    /** Engine v2 orders the crawl's pages by its action model (the parked v2_crawl), not by the crawl's own share of the steps. */
    private bool $crawlByModel = false;

    public function crawlOrderedByModel(bool $on): void
    {
        $this->crawlByModel = $on;
    }

    /** The pass's crawl tool (null: none). */
    public function crawl(): ?CrawlTool
    {
        return $this->crawl;
    }

    public function useCrawl(?CrawlTool $crawl, ?PassTally $tally = null): void
    {
        $this->crawl = $crawl;
        $this->crawlTally = $tally;
    }

    /** The plan's data API actions' tool (Engine\DataApi\DataApiTool, the parked data_apis), null when off or none planned. */
    private ?\App\Lib\Engine\DataApi\DataApiTool $dataApis = null;

    public function useDataApis(?\App\Lib\Engine\DataApi\DataApiTool $tool): void
    {
        $this->dataApis = $tool;
    }

    /** @var ?\Closure(list<array{data: array, provenance: array}>, array<string, mixed>, ?Cursor): void what sees each page handed to the pipeline (null: none) */
    private ?\Closure $pageObserver = null;

    /**
     * Something that sees each page a step hands to the pipeline, its candidates as the page gave them, before the pipeline's
     * checks (engine v2's first-answer reads: Engine\Scout\ScoutReads); null: none. It changes nothing the step does.
     */
    public function onPage(?\Closure $observer): void
    {
        $this->pageObserver = $observer;
    }

    /** The round's share of new searches (parked budgeted_frontier), null when off: a round then starts queries_per_round of them. */
    private ?SearchShare $share = null;

    public function useSearchShare(?SearchShare $share): void { $this->share = $share; }

    /** @var array<string, true> walks read again for a refresh that read nothing when stepped this pass */
    private array $refreshHeld = [];

    /** A cursor whose read failed this pass, or whose host yielded nothing or failed, waits for the next pass. */
    public function eligible(Cursor $c): bool
    {
        // A data API action (parked data_apis) is read only by its tool: with none (the switch off), it waits.
        if ($this->dataApis === null && \App\Lib\Engine\DataApi\DataApiTool::isApi($c)) { return false; }
        // A crawl job's cursor (parked crawl_tool) is read only by the crawl tool: with it off, or its tool paused, it waits; it
        // steps when its share of the pass's steps says so, or once nothing of the plan's own is left to step.
        if (CrawlTool::isCrawl($c)) {
            if ($this->crawl === null || $this->crawl->paused($c, $this->frontier)) { return false; }
            // Engine v2's action model orders a crawl's pages with every other action (the parked v2_crawl): only a job's own
            // step keeps its poll cadence.
            if ((!$this->crawlByModel || CrawlTool::isRoot($c)) && !$this->crawl->due($c, $this->frontier)
                && $this->frontier->hasOpen(fn(Cursor $x): bool => !CrawlTool::isCrawl($x) && $this->eligible($x))) { return false; }
        }
        if ($this->discoverer->waits($c)) { return false; }
        // A refresh session (the parked refresh_core) reads its proven sources again first: while one of them may be read in
        // this pass, the other sources wait (Frontier::refreshPending); one that read nothing when stepped waits for the next pass.
        if ($c->refreshing() && isset($this->refreshHeld[$c->id()])) { return false; }
        if (!$c->refreshing() && $this->frontier->refreshPending(fn(Cursor $x): bool => !isset($this->refreshHeld[$x->id()]) && !$this->discoverer->waits($x))) {
            return false;
        }
        // Tool policy (parked): a tool it paused for the pass is not read again in it.
        if ($this->policy !== null && $this->ledger !== null && $this->policy->paused($this->ledger->toolOf($c, $this->frontier), $c)) { return false; }
        // Past the lead reserve's mark, while leads are open, only their follow-ups are read: the reserve is theirs.
        if (!$c->isLeadFollowUp() && $this->scheduler->inLeadReserve() && $this->frontier->openLeads(fn(Cursor $l): bool => !$this->discoverer->waits($l)) > 0) {
            return false;
        }
        // The candidates in hand are at their bound: no new entries are collected, only leads followed (the fill comes after the round).
        return $c->isLeadFollowUp() || !$this->scheduler->fillFirst($this->frontier->openLeads(fn(Cursor $l): bool => !$this->discoverer->waits($l)));
    }

    /** Keep the frontier; once the run is halted it is left as it was before the halted page. */
    public function save(): void
    {
        if (!$this->scheduler->isHalted()) {
            $this->store->save($this->frontier);
        }
    }

    /** @return list<string> */
    public function usedQueries(): array { return $this->usedQueries; }

    /**
     * The round's next cursor and its page share: at most queries_per_round new queries (with a
     * search share, as many as it gives the round), then every other open cursor in priority
     * order, each host at most pages_per_round pages.
     *
     * @return ?array{0: Cursor, 1: int}
     */
    public function next(): ?array
    {
        // Parked (budgeted_frontier): the round's new searches are as many as the credits left for discovery cover; off, queries_per_round.
        $queries = $this->share?->perRound($this->frontier, $this->eligible(...), $this->scheduler->discoveryCreditsLeft(), $this->scheduler->round())
            ?? $this->queriesPerRound;
        // Tool policy (parked): its tools take turns with the web searches as typed_searches_first orders a plan's typed searches.
        // Its own tools run alongside the plan's searches, on their own share of the round (ToolPolicy::share); one that has not
        // earned it waits while the plan's searches still have links to resolve (their pages come first).
        // The crawl tool (parked) runs its steps on its own share the same way, behind the policy's own tools.
        $added = $this->policy !== null || $this->crawl !== null
            ? fn(Cursor $c, Frontier $f): ?array => $this->policy?->share($c, $f) ?? $this->crawl?->share($c, $f)
            : null;
        return $this->frontier->nextStep($this->pagesPerRound, $this->eligible(...), $queries, $this->policy?->preferred() ?? $this->typed,
            $added, ($this->policy !== null || $this->crawl !== null) && $this->discoverer->hasUnresolved());
    }

    /** @var ?callable(Cursor):bool the plan's typed searches, which take turns with the web searches (Frontier::nextStep) */
    private $typed = null;

    /**
     * The plan's typed searches take turns with its plain web searches from each round's first new
     * search, and its site searches go before the pages the searches found (Frontier::nextStep): a
     * typed search is a search of another type than the search's own ($ownType: jobs, news, maps on
     * a web search) or a site search. Null: the order is as it always was.
     */
    public function typedFirst(?string $ownType): void
    {
        $this->typed = $ownType === null ? null : self::typedSearches($ownType);
    }

    /**
     * Which cursors are the plan's typed searches on a search of type $ownType: a site search, or
     * a search (not a lead's) whose own search type is neither web search nor $ownType. On a maps
     * search every web search runs on maps too, so a maps search is not held back there.
     *
     * @return callable(Cursor):bool
     */
    public static function typedSearches(string $ownType): callable
    {
        $own = strtolower(trim($ownType)) ?: 'search';
        return static function (Cursor $c) use ($own): bool {
            if ($c->kind === Cursor::SITE_SEARCH) { return true; }
            $type = is_string($c->params['search_type'] ?? null) ? strtolower(trim($c->params['search_type'])) : '';
            return $c->isQuery() && !$c->isLeadFollowUp() && $type !== '' && $type !== 'search' && $type !== $own;
        };
    }

    /**
     * One cursor's step: up to $pages of its pages, then its rows' detail pages (at most $detailPages of them, within the
     * detail limits: engine v2 reads a source's sample before more is spent on it; null: the limits alone).
     */
    public function step(Cursor $cursor, int $pages, ?int $detailPages = null): StepResult
    {
        // An answer engine's prompt (the tool policy's) is no web search: its notice says what it gave (ToolPolicy::afterStep).
        $answer = is_string($cursor->params['answer_engine'] ?? null);
        if ($cursor->kind !== Cursor::LISTING && !$answer && !CrawlTool::isRoot($cursor)) {
            $this->events->emit('search: ' . $cursor->value);
        }
        if ($cursor->isQuery() && !$answer && !in_array($cursor->value, $this->usedQueries, true)) {
            $this->usedQueries[] = $cursor->value;
        }
        $creditsBefore = $this->meter->total();
        $pagesBefore = $cursor->pagesRead;
        $before = $this->ledger?->begin();
        $this->stepTool = $this->ledger?->toolOf($cursor, $this->frontier);
        [$newBefore, $mergedBefore] = [$cursor->newEntities, $cursor->roundMerged];
        $this->cursor = $cursor;
        $this->touched = [];
        $this->walkedPages = [];
        if ($this->crawl !== null && CrawlTool::isRoot($cursor)) {
            // A crawl job's step (parked crawl_tool): its settled pages are saved and handed on as pages to read.
            $found = $this->crawl->step($cursor, $this->frontier, $this->events,
                fn(): bool => $this->frontier->hasOpen(fn(Cursor $x): bool => $x !== $cursor && !CrawlTool::isRoot($x) && $this->eligible($x)),
                fn(): bool => $this->scheduler->discoveryStop());
        } elseif ($this->dataApis !== null && \App\Lib\Engine\DataApi\DataApiTool::isApi($cursor)) {
            // A data API action's step (parked data_apis): its pages of records, each record a candidate row through the pipeline.
            $found = $this->dataApis->step($cursor, $pages, $this->deliver(...), $this->events, fn(): bool => $this->scheduler->discoveryStop());
        } else {
            // A page a crawl handed on is read once: the crawl did its walk.
            if ($this->crawl !== null && CrawlTool::isCrawl($cursor)) { $pages = 1; }
            // Streaming: each page is processed (and its rows persisted) as soon as it arrives.
            $found = $this->discoverer->step($cursor, $pages, $this->serpOpts, $this->deliver(...));
            // A walk read again for a refresh that read nothing (its host paused or done with in this pass): it waits for the
            // next pass, and holds the other sources no longer.
            if ($cursor->refreshing() && $cursor->pagesRead === $pagesBefore) { $this->refreshHeld[$cursor->id()] = true; }
            if ($this->crawl !== null && CrawlTool::isCrawl($cursor) && $cursor->isOpen() && $cursor->pagesRead > 0) { $cursor->close(Cursor::EXHAUSTED); }
        }
        $joined = 0;
        foreach ($found as $c) {
            if ($this->frontier->add($c)) { $joined++; }
        }
        $cursor->roundExpanded = $cursor->roundExpanded || ($cursor->isQuery() && $joined > 0);
        $listingCredits = $this->meter->total() - $creditsBefore;
        $detail = ['rows' => 0, 'pages' => 0];
        // What the plan's own page reads cost on a host, and the detail pages they read there: what the crawl tool weighs a job by.
        if ($this->crawl !== null && !$cursor->isQuery() && $cursor->host !== '' && !CrawlTool::isCrawl($cursor)) {
            if (empty($cursor->params['follow'])) {
                $this->crawl->sawListing($cursor->host, $listingCredits, $cursor->pagesRead - $pagesBefore, $cursor, [...$this->walkedPages, ...(is_string($cursor->next) ? [$cursor->next] : [])]);
            }
            else { $this->crawl->sawDetail($cursor->host, [$cursor->value]); }
        }
        if (!$cursor->isQuery() && $cursor->host !== '' && !($this->crawl !== null && CrawlTool::isRoot($cursor))) {
            $this->details->listingSpend($cursor->host, $listingCredits);
            // The step's rows' detail pages belong to the step (not to the host's page share).
            $detail = $this->details->read($cursor->host, array_values(array_unique($this->touched)), $detailPages);
            // A single-record page the step read that left a wanted field behind a click.
            $single = $this->details->readSingles($cursor->host);
            $detail['pages'] += $single['pages'];
            $detail['rows'] += $single['rows'];
            $detail['filled_rows'] += $single['filled_rows'];
            $cursor->detailPages += $detail['rows'];
            $cursor->roundMerged += $detail['filled_rows'];   // rows the step's detail pages added to: its yield
            if ($this->crawl !== null && $detail['pages'] > 0) { $this->crawl->sawDetail($cursor->host, array_values(array_unique($this->touched))); }
        }
        $this->touched = [];
        $cursor->credits += $this->meter->total() - $creditsBefore;
        $listingPages = $cursor->pagesRead - $pagesBefore;
        $this->frontier->stepped($cursor, $listingPages);
        if ($this->ledger !== null && $before !== null && $this->stepTool !== null) {
            // What the step cost and gave is its tool's (accounting only), and the policy may pause a tool that gave nothing.
            $this->ledger->stepped($this->stepTool, $cursor, $before, $this->meter->total() - $creditsBefore,
                $cursor->newEntities - $newBefore, $cursor->roundMerged - $mergedBefore, $listingPages);
            $this->policy?->afterStep($this->stepTool, $cursor, $found, $this->ledger, $this->events);
            $this->crawl?->afterStep($this->stepTool, $this->ledger, $this->events);
        }
        // A host the step showed productive: a crawl of its pages the plan's own tools do not reach, weighed now (parked crawl_tool).
        if ($this->crawl !== null && $this->crawlTally !== null && !$cursor->isQuery() && $cursor->host !== '' && !CrawlTool::isCrawl($cursor)) {
            foreach ($this->crawl->afterHostStep($cursor->host, $this->frontier, $this->crawlTally, $this->scheduler, $this->events) as $c) {
                if ($this->frontier->add($c)) { $joined++; }
            }
        }
        $this->stepTool = null;
        $this->cursor = null;
        // The tool policy's added tools' shares count the pass's steps too (a round can last the whole pass).
        $this->policy?->tick($cursor, $this->frontier);
        if ($this->crawl !== null) {
            // The crawl's share counts the pass's steps; a job still running may poll again this round, when due.
            $this->crawl->tick($cursor, $this->frontier);
            if (CrawlTool::isRoot($cursor) && $cursor->isOpen() && $this->crawl->pollAgain($cursor)) { $this->frontier->again($cursor); }
        }
        $this->events->flushNotices();
        $this->save();   // a worker killed mid-round resumes from here
        return new StepResult($detail['pages'] + $listingPages, $joined);
    }

    /** A host's rows not read on their detail pages yet (a round starts with these). */
    public function backlog(string $host): StepResult
    {
        return new StepResult($this->details->read($host, null)['pages']);
    }

    /** True while web searches wait for their redirect links to resolve. */
    public function hasUnresolved(): bool
    {
        return $this->discoverer->hasUnresolved();
    }

    /** @return array<string, true> the ids of the searches whose links still wait to resolve */
    public function unresolvedIds(): array
    {
        return $this->discoverer->unresolvedIds();
    }

    /**
     * Web searches answered before their redirect links resolved: their links join the frontier
     * (free), so the round goes on with them. $stop is checked before each answer.
     *
     * @param callable():bool $stop
     */
    public function resolveLinks(callable $stop, bool $waitForDue = false): StepResult
    {
        $joined = 0;
        foreach ($this->discoverer->resolveUnresolved($stop, $waitForDue) as [$query, $found]) {
            $added = 0;
            foreach ($found as $c) {
                if ($this->frontier->add($c)) { $added++; }
            }
            $query->roundExpanded = $query->roundExpanded || $added > 0;
            $joined += $added;
        }
        if ($joined > 0) { $this->events->emit('search results resolved: ' . $joined . ' more ' . ($joined === 1 ? 'source' : 'sources')); }
        return new StepResult(joined: $joined);
    }

    /**
     * The pass is over: links of searches still unresolved join the frontier for the next pass
     * (each answer is tried at most twice, so this ends); past a halt or the deadline they are
     * given up, with a notice.
     */
    public function closeUnresolved(): void
    {
        $passOver = fn(): bool => $this->scheduler->passOver();
        for ($tries = 0; $tries < 2 && $this->discoverer->hasUnresolved() && !$passOver(); $tries++) {
            $this->resolveLinks($passOver, true);
        }
        $this->discoverer->dropUnresolved();
        $this->save();
    }

    /**
     * Each page a cursor hands over runs through the pipeline; what it added is the cursor's
     * yield. A listing page's rows teach the detail phase first.
     *
     * @param list<array{data:array,provenance:array}> $candidates
     * @param array<string,mixed> $meta
     * @return int the entities the page added (new or merged)
     */
    /** Most searches for a lead's own page a pass queues (each is one paid search). */
    public const LEAD_SEARCHES = 20;

    private string $leadEntity = '';
    private int $leadSearches = 0;

    /** What one row of the search is: a lead without a link is searched for as "<its name>" <that>. '' searches for none. */
    public function searchLeadsAs(string $entityType): void
    {
        $this->leadEntity = trim($entityType);
    }

    /**
     * The page's leads to its frontier: one with a link is followed (its page read as the record of
     * the entity it is or belongs to); one without is searched for its own page (at most
     * LEAD_SEARCHES a pass), whose result naming it is followed.
     *
     * @param list<array{name:string,link:string,origin?:string}> $leads
     */
    private function queueLeads(array $leads, ?Cursor $from): void
    {
        foreach ($leads as $l) {
            $name = trim((string) ($l['name'] ?? ''));
            if ($name === '') { continue; }
            if (($l['link'] ?? '') !== '') {
                // Where its link came from goes with it: only its own-page column's page is surely its own page.
                $this->frontier->add(new Cursor(Cursor::SEED_URL, $l['link'], Cursor::hostOf($l['link']),
                    ['follow' => true, 'lead' => $name, 'follow_origin' => (string) ($l['origin'] ?? PagePipeline::FOLLOW_CARD)] + self::ownHosts($l) + self::evidence($l), Cursor::FROM_PLAN, $from?->id()));
            } elseif ($this->leadEntity !== '' && $this->leadSearches < self::LEAD_SEARCHES) {
                if ($this->frontier->add(new Cursor(Cursor::SERP_QUERY, '"' . $name . '" ' . $this->leadEntity, '', ['lead' => $name] + self::ownHosts($l) + self::evidence($l), Cursor::FROM_PLAN, $from?->id()))) {
                    $this->leadSearches++;
                }
            }
        }
    }

    /** The listing's words naming the lead a user of the request's subject (buyer_sources), carried to its follow-up: none when it has none. */
    private static function evidence(array $lead): array
    {
        return is_array($lead['evidence'] ?? null) && is_string($lead['evidence']['quote'] ?? null) ? ['evidence' => $lead['evidence']] : [];
    }

    /** Where the lead's listing shows such entries' own pages live (PagePipeline::ownLinkHosts), carried to its follow-up: none when it showed none. */
    private static function ownHosts(array $lead): array
    {
        $hosts = array_values(array_filter((array) ($lead['own_hosts'] ?? []), 'is_string'));
        return $hosts !== [] ? ['own_hosts' => $hosts] : [];
    }

    private function deliver(array $candidates, array $meta = []): int
    {
        $cursor = $this->cursor;
        if ($this->pageObserver !== null) { ($this->pageObserver)($candidates, $meta, $cursor); }
        if ($this->stepTool !== null) { $this->ledger?->sawPage($this->stepTool, $meta); }
        // A listing page the walk read (crawl tool on): its address tells the crawl what the listing's pages' numbers are.
        if ($this->crawl !== null && $cursor !== null && !$cursor->isQuery() && ($meta['source'] ?? '') === 'extract' && is_string($meta['url'] ?? null)) { $this->walkedPages[] = $meta['url']; }
        if ($cursor !== null && !$cursor->isQuery() && ($meta['source'] ?? '') === 'extract') {
            $this->details->learn(Cursor::hostOf((string) ($meta['url'] ?? '')) ?: $cursor->host, $candidates);
        }
        $page = $this->pipeline->process($candidates, $meta);
        array_push($this->touched, ...$page['touched']);
        $this->queueLeads($page['leads'] ?? [], $cursor);
        if ($cursor !== null) {
            $cursor->newEntities += $page['new'];
            $cursor->roundNew += $page['new'];
            $cursor->merged += $page['merged'];
            $cursor->roundMerged += $page['merged'];
        }
        return $page['new'] + $page['merged'];
    }
}
