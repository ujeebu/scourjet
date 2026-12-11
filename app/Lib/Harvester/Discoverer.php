<?php
namespace App\Lib\Harvester;

use App\Lib\Clock;
use App\Lib\Harvester\Discovery\{CandidateRows, SiteSearchStrategy, SourceHosts};
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Refresh\RefreshTape;
use App\Lib\Harvester\Knowledge\SearchRecipe;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Paginate\ParamPaginator;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\DeferredSerpProvider;
use App\Lib\Harvester\Read\{PageInProgress, PageReader};
use App\Lib\Harvester\Read\RecipeFieldMapper;

/**
 * Finds and ranks the URLs to read and walks the frontier's cursors: a search's result links
 * become listing cursors (in result order, within the query's listing slots), a listing or site
 * search is read page by page through the page reader and its pagination followed, and searches
 * answered before their links resolved are resolved later. Which hosts may be read is
 * SourceHosts'; turning reads and search records into candidate rows is CandidateRows'; reading a
 * page (fetching, the saved copies, the credits) stays behind the PageReader.
 */
final class Discoverer
{
    /** @var list<array<string,mixed>> non-fatal per-source errors from the last discover() */
    public array $errors = [];

    /** @var callable|null fn(array{url:string,page:int,candidates:int,fresh?:bool}): void — optional per-page progress hook (fresh: the page was fetched now and read) */
    private $progress = null;

    /** @var callable|null fn(): bool — when it returns true (e.g. credit cap met) discovery stops paginating. */
    private $stopWhen = null;

    /** @var callable|null fn(array{stage:string,error:string,query?:string,url?:string}): void — per provider error */
    private $onError = null;

    /** Minimum rows a markdown + LLM read of page 1 must return to be treated as a real directory. */
    private const LISTING_MIN = 2;

    /** Pages in a row that added nothing to the dataset before a cursor is dead. */
    private const DEAD_AFTER_EMPTY_PAGES = 2;

    /** @var list<array{stage:string,message:string,url:string}> non-error events from the last walks (e.g. a repeated page) */
    public array $notices = [];

    /** @var callable|null fn(array{stage:string,message:string,url:string}): void */
    private $onNotice = null;

    /** Site guides: site search recipes (the access policy is SourceHosts'). */
    private ?UjeebuKnowledge $knowledge = null;

    /** Which hosts may be read this pass. */
    private readonly SourceHosts $hosts;

    /** What reads and searches return, as candidate rows. */
    private readonly CandidateRows $rows;

    /** True once a read said the run's LLM budget is spent (pages that need the LLM are no longer read). */
    private bool $llmBudgetSpent = false;
    /** True when the last walk ended on the LLM budget, not on what its host yielded. */
    private bool $walkStoppedOnBudget = false;
    /** True when the last walk ended on an address the site said does not exist (notFound). */
    private bool $walkNotFound = false;
    /** True when the last walk ended on a read the AI provider could not serve (aiProviderFailed): it says nothing of its host. */
    private bool $walkAiFailed = false;

    /** The stage of an error that is the AI provider's (Llm\AiProviderFailure): the pass's, never the source's. */
    public const AI_PROVIDER = 'ai_provider';

    /** @var array<string, true> cursor ids whose AI provider failure this pass was noted (once each, a rate limit's requeues included) */
    private array $aiNoted = [];
    /** @var array<string, array{0: Cursor, 1: string}> cursor id => the cursor and the outage it met this pass, owed against it unless the provider was down (settleAiFailures) */
    private array $aiOwed = [];
    /** Provider failures in a row this pass with no AI call answered between them (aiBroken), and the answered calls at the last one. */
    private int $aiStreak = 0;
    private int $aiServedMark = 0;
    private bool $aiBreakSaid = false;

    /** @var array<string,true> cursor ids whose read or search failed this pass (they wait for the next one) */
    private array $waiting = [];

    /** Times a rate-limited search or read is tried again within the pass (after the transport waited the limit out). */
    public const RATE_LIMIT_RETRIES = 2;

    /** @var array<string,int> cursor id => rate-limited tries this pass */
    private array $rateLimited = [];
    /**
     * Web searches answered before their redirect links resolved: what is left to resolve, not
     * before `due` (unix time); `retried` once a resolve left links unresolved.
     * @var list<array{cursor:Cursor, query:string, used:int, taken:array<string,true>, pending:array, due:int, retried:bool}>
     */
    private array $unresolved = [];
    /** @var callable():int */
    private $now;
    /** @var callable(int):void */
    private $sleep;

    private readonly PageReader $reader;
    private readonly Paginator $paginator;

    /**
     * @param int $maxListingsPerQuery SERP result links per query to extract. Directories AND
     *   single-practice sites both count (each practice page = 1 row), so keep this generous.
     * @param int $maxPagesPerListing pagination depth per listing. walkListing() stops early the
     *   moment a page yields nothing new, so this is only a safety ceiling — set it high enough to
     *   drain real directories (some run ~25-35 pages of 15 entries each).
     */
    public function __construct(
        private readonly \App\Lib\Harvester\Provider\SerpProvider $serp,
        PageReader $reader,
        ?Paginator $paginator = null,
        private readonly int $maxListingsPerQuery = 8,
        private readonly int $maxPagesPerListing = 50,
    ) {
        $this->reader = $reader;
        $this->paginator = $paginator ?? new ParamPaginator();
        $this->hosts = new SourceHosts($this->notice(...));
        $this->rows = new CandidateRows($this->notice(...));
        $this->now = static fn(): int => Clock::now();
        $this->sleep = static function (int $s): void { sleep($s); };
    }

    /** Clock and sleep for resolving search links later (tests). @param callable():int $now @param callable(int):void $sleep */
    public function useClock(callable $now, callable $sleep): void
    {
        $this->now = $now;
        $this->sleep = $sleep;
    }

    /**
     * Hosts to never re-extract — typically the exploration profile's drained domains. Prevents
     * paying extract/scrape credits to re-walk a directory that has no new rows left.
     *
     * @param list<string> $hosts bare hostnames, e.g. ['www.directory.example']
     */
    public function skipHosts(array $hosts): void
    {
        $this->hosts->drained($hosts);
    }

    /** Opt in (per job) to turning non-directory pages into single-record leads. */
    public function captureSinglePages(bool $on): void
    {
        $this->rows->captureSinglePages($on);
    }

    /** Inject the robust single-record extractor (deterministic + LLM fallback). */
    public function useSingleRecordExtractor(SingleRecordExtractor $e): void
    {
        $this->rows->useSingleRecordExtractor($e);
    }

    /** @param list<Field>|list<string> $schema the dataset's fields: pages are read against them */
    public function useSchema(array $schema): void
    {
        $this->rows->useSchema($schema);
    }

    /** What one row of the search is ('' when not said): listing reads are told, so items of another kind make no rows. */
    private string $entityType = '';

    /** @var list<string> the list noun and synonyms the sources use for the entity */
    private array $entityTerms = [];

    /** @var list<string> the search's languages (Read\PageLanguage::ofSearch): a page in another one is read in one of them when it has its own version in it; [] when the search names none */
    private array $languages = [];

    /** @param list<string> $terms the list noun and synonyms the sources use for it */
    private string $stepSearchType = 'search';
    /** @var array<string,string> a search result's url => the search type it came from (this pass) */
    private array $resultType = [];
    /** @var ?callable(string $type, string $host, string $outcome): void told what a search result resolved to */
    private $onResolved = null;

    /** Told what each search result's first page resolved to (Knowledge\RulesStore::RESOLVES), when the search says what one row is. */
    public function onResolved(?callable $cb): void
    {
        $this->onResolved = $cb;
    }

    /**
     * What a search result read resolved to: one entry (the entity's own page), several (a list),
     * or only things of another kind to follow (another kind). Only for a search that says what one
     * row is, and a result of a search (its type kept on the cursor).
     */
    private function noteResolved(Cursor $c, string $url, array $result): void
    {
        $type = $this->resultType[$c->value] ?? null;
        if ($this->onResolved === null || $this->entityType === '' || !is_string($type) || !empty($c->params['follow'])) { return; }
        $n = count((array) ($result['entries'] ?? []));
        $outcome = $n === 1 ? 'entity' : ($n > 1 ? 'list' : (!empty($result['follow']) ? 'other' : null));
        if ($outcome !== null) { ($this->onResolved)($type, Cursor::hostOf($url), $outcome); }
    }

    /** @var list<string> the columns under a range the request names (RequestRanges::of) */
    private array $rangeFields = [];
    /** @var list<string> those of them that hold a year (RequestRanges::yearFields) */
    private array $yearFields = [];

    /**
     * The columns under a range the request names, and those that hold a year: a page followed as
     * one entity's own page is read for them past the copy it reads (Read\UjeebuPageReader's range
     * values: the page's full copy, the date its own node carries in its structured data).
     *
     * @param list<string> $fields
     * @param list<string> $years
     */
    public function useRanges(array $fields, array $years = []): void
    {
        $this->rangeFields = array_values(array_map('strval', $fields));
        $this->yearFields = array_values(array_intersect(array_map('strval', $years), $this->rangeFields));
    }

    /** The request and the words of what it is about, for site searches on an entity parameter (null: not checked). */
    private ?string $siteSearchRequest = null;
    /** @var list<string> */
    private array $siteSearchTopic = [];

    /**
     * A site search on a parameter that names one specific entity (a company's board name) runs
     * only with a name $request states, never with a word of what it is about ($topicWords:
     * Discovery\SiteSearchEntities); another is searched on the web instead. Not called: not checked.
     *
     * @param list<string> $topicWords
     */
    public function siteSearchesFor(string $request, array $topicWords): void
    {
        $this->siteSearchRequest = $request;
        $this->siteSearchTopic = array_values(array_map('strval', $topicWords));
    }

    /** @param list<string> $languages the search's languages, primary subtags (Read\PageLanguage::ofSearch) */
    public function useLanguages(array $languages): void
    {
        $this->languages = array_values(array_filter(array_map('strval', $languages), 'strlen'));
    }

    /** @var ?array{word: string, subject: string} the relation whose users or buyers the rows are (buyer_sources, parked): null off */
    private ?array $relation = null;

    /** @var array<string, true> the subject's sellers this pass found (bare hosts): their customer pages are searched once */
    private array $vendorHosts = [];

    /**
     * The rows are the users or buyers of a subject (Discovery\BuyerSources, parked): the reader quotes the page's words naming
     * each entry one, a job ad's sentence naming the tool is its evidence, and a vendor search's results are the subject's
     * sellers, whose own customer pages are searched. Null: off, every read as before.
     *
     * @param ?array{word: string, subject: string} $relation
     */
    public function useRelationEvidence(?array $relation): void
    {
        $this->relation = $relation;
        $this->rows->quoteJobs($relation !== null);
    }

    public function useEntityType(string $entityType, array $terms = []): void
    {
        $this->entityType = trim($entityType);
        $this->entityTerms = array_values(array_filter(array_map(static fn($t): string => trim((string) $t), $terms), 'strlen'));
    }

    /** The answer engine a prompt cursor asks (the tool policy's: Discovery\ToolPolicy); null: none, and such a cursor finds nothing. */
    private ?\App\Lib\Harvester\Provider\AnswerEngine $answers = null;
    /** The request: a name an answer gives that the request itself states (its subject) is no candidate. */
    private string $answerRequest = '';

    /** Rows' own pages read through /extract (the tool policy's match for an article-shaped row): Read\UjeebuPageReader's hint `article`. */
    private bool $articleReads = false;

    public function useArticleReads(bool $on): void
    {
        $this->articleReads = $on;
    }

    public function useAnswerEngine(?\App\Lib\Harvester\Provider\AnswerEngine $answers, string $request = ''): void
    {
        $this->answers = $answers;
        $this->answerRequest = $request;
    }

    /**
     * A prompt cursor's step (the tool policy's answer engine input, params answer_engine and max):
     * the engine's reply is read for names (Discovery\AnswerCandidates), and each name becomes a
     * search for its own page (a lead's follow-up, as CampaignStepper queues a lead with no link),
     * whose result naming it is read as the entity's own page. The reply itself is no row and is
     * handed to no pipeline: a name counts once its own page is read. One call; failed, it is tried
     * again next pass (blocked after repeated failures), like a search.
     *
     * @return list<Cursor> the names' searches
     */
    private function answerStep(Cursor $c): array
    {
        $engine = (string) $c->params['answer_engine'];
        if ($this->answers === null || !in_array($engine, $this->answers->answerEngines(), true)) {
            $c->close(Cursor::EXHAUSTED, 'no answer engine ' . $engine . ' in this pass');
            return [];
        }
        try {
            $reply = $this->answers->answer($engine, $c->value);
        } catch (\Throwable $e) {
            if ($this->aiProviderFailed($c, $e, ['query' => $engine], 'answer of ' . $engine)) { return []; }
            if ($this->requeuedAfterRateLimit($c, $e->getMessage(), 'answer of ' . $engine)) { return []; }
            $this->recordError(['stage' => 'answer', 'query' => $engine, 'error' => $e->getMessage()]);
            if (!self::isRateLimit($e->getMessage())) { $this->sourceFailed($c, $e->getMessage()); }
            $this->waiting[$c->id()] = true;
            return [];
        }
        $c->succeeded();
        $c->pagesRead++;
        $c->page = 2;
        $c->close(Cursor::EXHAUSTED);
        if ($this->entityType === '') { return []; }
        $subject = \App\Lib\Harvester\Discovery\SiteSearchEntities::topicWords(['entity_type' => $this->entityType, 'entity_terms' => $this->entityTerms]);
        $out = [];
        foreach (\App\Lib\Harvester\Discovery\AnswerCandidates::names($reply, max(1, (int) ($c->params['max'] ?? 20)), $subject) as $name) {
            if ($this->answerRequest !== '' && \App\Lib\Harvester\Discovery\SiteSearchEntities::names($name, $this->answerRequest)) { continue; }   // the request's own subject
            $out[] = new Cursor(Cursor::SERP_QUERY, '"' . $name . '" ' . $this->entityType, '', ['lead' => $name], $c->origin, $c->id());
        }
        return $out;
    }

    /** The field mapper for SERP rows (shared with the page reader, so their mapping cache is one file). */
    public function useFieldMapper(?RecipeFieldMapper $mapper): void
    {
        $this->rows->useFieldMapper($mapper);
    }

    /** Site guides for the access policy (blocked hosts skipped, partial ones via auto proxy) and site searches. */
    public function useKnowledge(?UjeebuKnowledge $knowledge): void
    {
        $this->knowledge = $knowledge;
        $this->hosts->useKnowledge($knowledge);
    }

    /**
     * More hosts no page is read from this pass, like the ones the site guides mark blocked
     * (hosted: the hosts Ujeebu's checks cannot reach). @param array<string,string> $hosts host => blocked | login_wall
     */
    public function skipUnreachable(array $hosts): void
    {
        $this->hosts->skipUnreachable($hosts);
    }

    /** @return list<string> hosts skipped as blocked for scraping (blocked or login wall), in order seen */
    public function skippedHosts(): array
    {
        return $this->hosts->skipped();
    }

    /** True when the site guides mark the URL's host blocked or login-walled (no notice; see offLimits). */
    public function isOffLimits(string $url): bool
    {
        return $this->hosts->isOffLimits($url);
    }

    /** Register a hook for non-error events (e.g. "page repeated on <host>, stopped"). */
    public function onNotice(?callable $cb): void { $this->onNotice = $cb; }

    /** @param array{stage:string,message:string,url:string} $n */
    private function notice(array $n): void
    {
        $this->notices[] = $n;
        if ($this->onNotice !== null) { ($this->onNotice)($n); }
    }

    /** Register a per-page callback fired after each walked page with url, page number, and running candidate count. */
    public function onProgress(callable $cb): void { $this->progress = $cb; }

    /** Register a predicate (e.g. credit-cap check) that, once true, stops pagination/discovery mid-flight. */
    public function stopWhen(?callable $pred): void { $this->stopWhen = $pred; }

    /** @var callable(Cursor):bool|null a step of this cursor reads no further page (the pass's lead reserve) */
    private $pageStopWhen = null;

    /**
     * Past the pass's lead reserve, a step reads its first page and no more: the cursor stays open
     * on its next page, read in a later round, so the leads found meanwhile are followed first and
     * one listing's long walk never takes the time and credits kept for them (CS35).
     *
     * @param ?callable(Cursor):bool $pred
     */
    public function pageStopWhen(?callable $pred): void { $this->pageStopWhen = $pred; }

    /** Register a hook fired for every caught provider error (SERP, page read, recipe) so it can be surfaced. */
    public function onError(?callable $cb): void { $this->onError = $cb; }

    private function budgetStop(): bool { return $this->stopWhen !== null && ($this->stopWhen)(); }

    /** @param array{stage:string,error:string,query?:string,url?:string} $err */
    private function recordError(array $err): void
    {
        $this->errors[] = $err;
        if ($this->onError !== null) { ($this->onError)($err); }
    }

    /** Add job-configured domain suffixes to the built-in social/aggregator blocklist. @param list<string> $suffixes */
    /** A never-source platform the search's own words name is read as a source (SourceHosts::allowNamedIn). */
    public function allowHostsNamedIn(string $text): void
    {
        $this->hosts->allowNamedIn($text);
    }

    public function excludeHosts(array $suffixes): void
    {
        $this->hosts->exclude($suffixes);
    }

    /** What a walk from $url produced, for the dead-source heuristic (not when the walk stopped on the LLM budget). */
    private function noteYield(string $url, int $produced): void
    {
        // A walk that ended on the LLM budget, on an address the site says does not exist, or on a read the AI provider could
        // not serve, says nothing of its host.
        if (!$this->walkStoppedOnBudget && !$this->walkNotFound && !$this->walkAiFailed) {
            $this->hosts->noteYield($url, $produced);
        }
    }

    /**
     * Discover candidates for the given queries / seed URLs.
     *
     * Streaming: when $onPage is given, candidates are handed over ONE PAGE AT A TIME —
     * each listing page, each SERP/Maps result set, each single-record capture — as
     * fn(list<candidate> $candidates, array{source:string,url?:string,page?:int,query:string} $meta),
     * and nothing is accumulated (the return value is []). The caller can persist each page
     * before the next one is fetched, so a deadline/kill never loses what was already found.
     * Without $onPage, every candidate is collected and returned (batch mode).
     *
     * A query is a SERP query, a URL (a seed listing page), or a site search
     * {site: <domain>, search: {<param>: <value>}} built from the site's search recipe.
     * Hosts the site guides mark blocked or login-walled are skipped (visibly, once per host).
     * Maps and jobs results are rows already; they are handed over without walking.
     *
     * @param list<string|array{site:string,search:array<string,mixed>}> $queries
     * @param array<string,scalar> $serpOpts
     * @param ?callable(list<array{data:array<string,mixed>,provenance:array<string,mixed>}>,array<string,mixed>):void $onPage
     * @return list<array{data:array<string,mixed>,provenance:array<string,mixed>}>
     */
    public function discover(array $queries, array $serpOpts = [], ?int $maxListingsPerQuery = null, ?int $maxPagesPerListing = null, ?callable $onPage = null): array
    {
        $maxListingsPerQuery ??= $this->maxListingsPerQuery;
        $maxPagesPerListing ??= $this->maxPagesPerListing;
        $rows = [];
        $deliver = $onPage ?? static function (array $page) use (&$rows): void {
            foreach ($page as $r) { $rows[] = $r; }
        };
        foreach ($queries as $query) {
            if ($this->budgetStop()) { break; }   // credit cap met — stop discovering more
            if (is_array($query)) {
                if (is_string($query['site'] ?? null) && is_array($query['search'] ?? null)) {
                    $this->siteSearch(strtolower(trim($query['site'])), $query['search'], $maxPagesPerListing, $deliver);
                }
                continue;
            }
            $query = (string) $query;
            // A "query" that is already a URL is a seed listing page: extract + paginate it
            // directly, bypassing SERP entirely (resilient when SERP is down, and lets the
            // job config / planner point straight at known directories).
            if (preg_match('#^https?://#i', $query)) {
                if ($this->hosts->notASource($query) || $this->hosts->offLimits($query)) {
                    continue;   // drained / blocklisted / dead-this-run (no yield) / blocked for scraping — skip
                }
                $this->noteYield($query, $this->walkListing($query, $query, $maxPagesPerListing, $deliver));
                continue;
            }
            \App\Lib\Harvester\Campaign\StepStarted::search($query);
            try {
                $links = $this->serp->search($query, \App\Lib\Harvester\Discovery\SerpPlace::settled($serpOpts));
            } catch (\Throwable $e) {
                $this->recordError(['stage' => 'serp', 'query' => $query, 'error' => $e->getMessage()]);
                continue;
            }
            $used = 0;
            $maps = [];   // the Maps result set — handed over as one page
            $flushMaps = function () use (&$maps, $deliver, $query): void {
                if ($maps === []) { return; }
                $page = $this->rows->serpRows('maps', $maps, $query);
                $maps = [];
                if ($page !== []) { $deliver($page, ['source' => 'maps', 'query' => $query]); }
            };
            // Job postings are rows already (title, company, location, link…): the whole result
            // set is handed over as one page, uncapped — they cost nothing more than the search.
            $jobs = array_values(array_filter($links, static fn($l) => is_array($l) && !empty($l['jobs'])));
            if ($jobs !== []) {
                $page = $this->rows->serpRows('jobs', $jobs, $query);
                if ($page !== []) { $deliver($page, ['source' => 'jobs', 'query' => $query]); }
                continue;
            }
            $whole = self::rowResultsWhole();
            foreach ($links as $link) {
                // Maps records are direct leads — no link to walk. Emit immediately. With the parked change
                // search_result_rows they are all kept: the cap is on links to walk, not on rows already paid for.
                $isRow = self::isRowRecord($link);
                if ($isRow && $whole) {
                    $maps[] = $link;
                    continue;
                }
                if ($used >= $maxListingsPerQuery) {
                    if ($whole) { continue; }
                    break;
                }
                if ($isRow) {
                    $used++;
                    $maps[] = $link;
                    continue;
                }
                $url = $link['link'] ?? null;
                if (!$url) {
                    continue;
                }
                if ($this->hosts->notASource((string) $url) || $this->hosts->offLimits((string) $url)) {
                    continue;   // drained / blocklisted / dead-this-run / blocked for scraping — skip without spending a slot
                }
                if ($this->screen !== null && \App\Lib\Harvester\Strictness::on('topic_relevance') && $this->screen->off((array) $link) && !$this->trustedResult((string) $url)) {
                    $this->searchTally['off_subject']++;
                    continue;   // its title and snippet name nothing of the request's subject: not read
                }
                $flushMaps();
                if ($this->budgetStop()) { break; }   // out of credits/time — don't open another source
                $used++;
                $this->noteYield((string) $url, $this->walkListing((string) $url, $query, $maxPagesPerListing, $deliver));
            }
            $flushMaps();
        }
        return $rows;
    }

    /**
     * A site search: the site's search recipe builds the listing URL from the params (invalid
     * values fall back to their default, with a notice), then the listing is walked with the
     * result recipe. Pages after the first come from the reader's next link, else the recipe's
     * pagination param.
     *
     * @param array<string,mixed> $search
     */
    private function siteSearch(string $site, array $search, int $maxPages, callable $deliver): void
    {
        $label = SiteSearchStrategy::label($site, $search);
        $c = new Cursor(Cursor::SITE_SEARCH, $label, $site, ['site' => $site, 'search' => $search]);
        $start = $this->siteSearchStart($c);
        if ($start === null) {
            return;
        }
        [$url, $hints, $pager] = $start;
        if ($this->hosts->isExhausted($url) || $this->hosts->isDead($url)) {
            return;
        }
        $this->noteYield($url, $this->walkCursor($c, $url, $label, $maxPages, $deliver, $hints, $pager));
    }

    /** Page N+1 of a site search from its recipe's pagination param, when it has one. */
    private static function searchPager(SearchRecipe $recipe, array $search): ?callable
    {
        $param = $recipe->pagination['param'] ?? null;
        if (!is_string($param) || $param === '') {
            return null;
        }
        $start = (int) ($recipe->pagination['start'] ?? 1);
        return static function (int $page) use ($recipe, $search, $param, $start): ?string {
            $built = $recipe->buildUrl([$param => $start + $page] + $search);
            return $built['url'] !== '' && $built['warnings'] === [] ? $built['url'] : null;
        };
    }

    /**
     * Read a listing and follow its pagination to the end (up to $maxPages): a cursor walked in
     * one go. See walkCursor for when a walk ends.
     *
     * @param array<string,mixed> $hints read hints for every page (e.g. the recipe to read with)
     * @param ?callable(int $page):?string $pager the URL after page N when the reader gives no next link
     * @return int candidates produced by this walk (for the dead-source heuristic)
     */
    private function walkListing(string $url, string $query, int $maxPages, callable $deliver, array $hints = [], ?callable $pager = null): int
    {
        $c = new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['query' => $query]);
        return $this->walkCursor($c, $url, $query, $maxPages, $deliver, $hints, $pager);
    }

    /**
     * One step of a cursor in the frontier: read up to $pages of its pages from where it stands
     * and leave it where the walk now stands (next URL and page, state, page-1 hash). A SERP
     * query is searched once: Maps and jobs results are handed over as rows, and the result
     * links come back as new listing cursors (at most maxListingsPerQuery; a host that may not
     * be read joins as a blocked cursor without taking a slot). A web search whose redirect links
     * are not resolved yet answers with its real links now; the rest come from resolveUnresolved().
     *
     * $deliver may answer how many entities a page added to the dataset (new or merged): two
     * pages in a row that add nothing close the cursor as dead.
     *
     * @param array<string,scalar> $serpOpts the job's SERP options (a query's own params win)
     * @param callable(list<array{data:array,provenance:array}>,array<string,mixed>):(int|null|void) $deliver
     * @return list<Cursor> cursors the step found
     */
    public function step(Cursor $c, int $pages, array $serpOpts, callable $deliver): array
    {
        if (!$c->isOpen()) {
            return [];
        }
        if ($c->isQuery()) {
            return $this->searchStep($c, $serpOpts, $deliver);
        }
        if (!empty($c->params['follow'])) {
            return $this->followStep($c, $deliver);
        }
        $hints = [];
        $pager = null;
        $start = $c->value;
        $label = (string) ($c->params['query'] ?? $c->value);
        if ($c->kind === Cursor::SITE_SEARCH) {
            $web = $this->entityNotNamed($c);
            if ($web !== null) {
                return $web;
            }
            $site = $this->siteSearchStart($c);
            if ($site === null) {
                return [];
            }
            [$start, $hints, $pager] = $site;
        }
        if ($this->hosts->offLimits($start)) {
            $c->close(Cursor::BLOCKED, 'blocked for scraping');
            return [];
        }
        // A site search reads the site's own search on purpose, even on a host that is never a
        // source as a link (a social or aggregator host).
        // A seller's customer page (buyer_sources) is read on purpose, like a site search's, even on a host never read otherwise.
        $vendorPage = $this->relation !== null && is_string($c->params['vendor'] ?? null) && \App\Lib\Harvester\Discovery\BuyerSources::onHost($start, (string) $c->params['vendor']);
        if (($c->kind !== Cursor::SITE_SEARCH && !$vendorPage && $this->hosts->isBlocked($start)) || $this->hosts->isExhausted($start)) {
            $c->close(Cursor::EXHAUSTED, 'not a source to read');
            return [];
        }
        if ($this->hosts->isDead($start)) {
            return [];   // the host yielded nothing this pass: it waits for the next one
        }
        $fromStart = $c->page === 1;
        $produced = $this->walkCursor($c, $start, $label, $pages, $deliver, $hints, $pager);
        if ($fromStart) {
            $this->noteYield($start, $produced);
        }
        // Pages a list of another kind handed on (its items' own pages): each is read for the entity.
        $found = $this->followed;
        $this->followed = [];
        return $found;
    }

    /** @var array{searches: int, results: int, listings: int, not_sources: int, off_limits: int} what the pass's searches gave (searchTally) */
    private array $searchTally = ['searches' => 0, 'results' => 0, 'listings' => 0, 'not_sources' => 0, 'off_limits' => 0, 'off_subject' => 0];

    /** The request's subject words search results are screened against before they are read (null: none). */
    private ?\App\Lib\Harvester\Discovery\ResultScreen $screen = null;

    /** @var array<string, true> hosts that gave rows to this dataset before: their results are never screened out */
    private array $productiveHosts = [];

    /** The hosts that gave this dataset rows in earlier passes (the frontier as stored). @param list<string> $hosts */
    public function trustHosts(array $hosts): void
    {
        $this->productiveHosts = array_fill_keys(array_map(static fn(string $h): string => preg_replace('/^www\./', '', strtolower($h)) ?? '', $hosts), true);
    }

    /**
     * A result the subject screen does not judge: its host gave this dataset rows (this pass or an
     * earlier one), or the site guides know it (a directory or listing host learned for its layout).
     */
    private function trustedResult(string $url): bool
    {
        $host = preg_replace('/^www\./', '', strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''))) ?? '';
        return $host !== '' && (isset($this->productiveHosts[$host]) || $this->hosts->produced($url) || $this->knowledge?->site($url) !== null);
    }

    /**
     * @param list<array<string,mixed>> $terms the drafter's subject and entity terms per language (sources.terms)
     * @param list<string> $languages the search's languages (sources.languages)
     */
    public function screenResultsBy(string $objective, array $terms = [], array $languages = [], string $requestLanguage = ''): void
    {
        $s = new \App\Lib\Harvester\Discovery\ResultScreen($objective, $terms, $languages, $requestLanguage);
        $this->screen = $s->active() ? $s : null;
    }

    /** @return array{searches: int, results: int, listings: int, not_sources: int, off_limits: int} searches answered, their results, the results that joined as pages to read, and those left out as never sources or blocked for scraping */
    public function searchTally(): array
    {
        return $this->searchTally;
    }

    /** @var list<Cursor> pages to follow that the step's reads handed on */
    private array $followed = [];

    /**
     * A page handed on by a list whose items are another kind than one row of the search (a
     * video's page, for a search of channels): read as one record of the entity it is or belongs
     * to, delivered as one candidate row; the cursor closes.
     *
     * @return list<Cursor>
     */
    private function followStep(Cursor $c, callable $deliver): array
    {
        $url = $c->value;
        if ($this->hosts->offLimits($url)) {
            $c->close(Cursor::BLOCKED, 'blocked for scraping');
            return [];
        }
        $hints = $this->hosts->accessHints($url) + ['stop' => fn(): bool => $this->budgetStop()];
        if ($this->entityType !== '') { $hints['entity'] = $this->entityType; $hints['entity_terms'] = $this->entityTerms; }
        if ($this->languages !== []) { $hints['languages'] = $this->languages; }
        if ($this->relation !== null) { $hints['relation'] = $this->relation; }
        if ($this->articleReads) { $hints['article'] = true; }
        if ($this->rangeFields !== []) {
            // Read as the entity's own page: the requested ranges' values the read leaves empty are looked
            // for in what the read has in hand (the page HTML's structured data), never in another copy
            // fetched for them (a follow-up is no fill: it pays for no second copy of the page).
            $hints['ranges'] = $this->rangeFields;
            $hints['range_fields'] = $this->rangeFields;
            $hints['ranges_in_hand'] = true;
            if ($this->yearFields !== []) { $hints['range_years'] = $this->yearFields; }
        }
        PageInProgress::step($url);
        try {
            $result = $this->reader->read($url, $this->rows->schema(), 'record', $hints);
        } catch (\Throwable $e) {
            if ($this->aiProviderFailed($c, $e, ['url' => $url], 'read of ' . $url)) { return []; }
            if ($this->requeuedAfterRateLimit($c, $e->getMessage(), 'read of ' . $url)) { return []; }
            $this->recordError(['stage' => 'extract', 'url' => $url, 'error' => $e->getMessage()]);
            if (!self::isRateLimit($e->getMessage())) { $this->sourceFailed($c, $e->getMessage()); }
            $this->waiting[$c->id()] = true;
            return [];
        }
        $c->succeeded();
        $c->pagesRead++;
        // The page's own version in the search's language read instead (Read\PageLanguage): its values are that page's.
        if (is_string($result['read_url'] ?? null) && $result['read_url'] !== '') {
            $this->notice(['stage' => 'version', 'url' => $url, 'message' => "read {$result['read_url']} instead of {$url}: the page's own version in the search's language"]);
            $url = $result['read_url'];
        }
        [$datas] = $this->rows->entries(array_slice(array_values(array_filter($result['entries'] ?? [], 'is_array')), 0, 1));
        [$rows] = $this->rows->pageRows($datas, $c, $url, (string) ($c->params['query'] ?? $url), 1, is_string($result['via'] ?? null) ? $result['via'] : null, self::lang($result));
        if ($rows !== []) {
            // How the page was reached (a lead's own-page column, its card link, a search result; none: a list of
            // another kind handed it on): the pipeline takes the page as the entry's own only when it surely is.
            $deliver($rows, ['source' => 'followed', 'url' => $url, 'page' => 1, 'page_text' => self::pageText($result),
                'follow_origin' => (string) ($c->params['follow_origin'] ?? ''), 'lead' => (string) ($c->params['lead'] ?? ''),
                'own_hosts' => (array) ($c->params['own_hosts'] ?? [])] + (is_array($c->params['evidence'] ?? null) ? ['evidence' => $c->params['evidence']] : []));
        }
        $c->close(Cursor::EXHAUSTED);
        return [];
    }

    /**
     * A search, read or answer that failed because the AI provider could not serve ScourJet (Llm\AiProviderFailure: a
     * refusal, a rate limit, an outage, no connection, an account it cannot bill), whatever the source: the failure is the
     * pass's. It is recorded (stage AI_PROVIDER), the cursor is left exactly as it was (its failures, state, last error and
     * place: it is read again from there), and it waits for the next pass, or is tried again later in this one after a rate
     * limit; its host is neither paused nor taken as barren. An outage is owed against the source at the pass's end unless the
     * provider was down for the pass (settleAiFailures). A refusal is noted (Account\AiRefusal), so a hosted pass halts before
     * its next page. False, and nothing done, for any other failure.
     *
     * @param array{url?:string, query?:string} $where
     */
    private function aiProviderFailed(Cursor $c, \Throwable $e, array $where, string $what): bool
    {
        $cause = \App\Lib\Harvester\Llm\AiProviderFailure::of($e);
        if ($cause === null) { return false; }
        \App\Lib\Account\AiRefusal::note($cause);
        $id = $c->id();
        if (!isset($this->aiNoted[$id])) {
            // Once per source a pass (a rate limit's tries again in the pass are one), and the breaker's count (aiBroken).
            $this->aiNoted[$id] = true;
            \App\Lib\Harvester\Llm\AiProviderFailure::note($cause);
            $served = \App\Lib\Harvester\Llm\AiProviderFailure::served();
            $this->aiStreak = $served > $this->aiServedMark ? 1 : $this->aiStreak + 1;
            $this->aiServedMark = $served;
            if (!$this->aiBreakSaid && $this->aiBroken()) {
                $this->aiBreakSaid = true;
                $this->notice(['stage' => self::AI_PROVIDER, 'message' => 'the AI that reads the pages failed ' . $this->aiStreak
                    . ' reads in a row: no further page is read in this run']);
            }
        }
        // An outage may be the page's own (a long page that always times out): owed against the source unless the pass shows the
        // provider was down (settleAiFailures). A refusal and a rate limit are the provider's for everyone: never owed.
        if (!\App\Lib\Harvester\Llm\AiProviderFailure::excused($cause)) { $this->aiOwed[$id] = [$c, $e->getMessage()]; }
        $this->recordError(['stage' => self::AI_PROVIDER] + $where + ['error' => $e->getMessage(), 'provider' => $cause->getMessage()]);
        if (!$this->requeuedAfterRateLimit($c, $e->getMessage(), $what)) {
            $this->waiting[$c->id()] = true;
        }
        return true;
    }

    /**
     * The discovery breaker: this many AI provider failures in a row this pass (thresholds.json ai_provider.breaker_failures),
     * with no AI call answered since the first of them: the provider is down for this pass, and no further source the AI
     * must read is read in it (waits()), so no page is paid for that the AI cannot read. Any answered call closes it again;
     * the pass counts as down all the same (aiTripped: CampaignOrchestrator).
     */
    public function aiBroken(): bool
    {
        return $this->aiStreak >= (int) \App\Lib\Engine\Thresholds::get('ai_provider.breaker_failures')
            && \App\Lib\Harvester\Llm\AiProviderFailure::served() === $this->aiServedMark;
    }

    /** True when the breaker tripped at some point this pass (aiBroken): the provider was down for it, whatever it answered before. */
    public function aiTripped(): bool
    {
        return $this->aiBreakSaid;
    }

    /** True when the AI provider failed a read of $c this pass (aiProviderFailed): a source that says nothing of itself this pass. */
    public function aiFailed(Cursor $c): bool
    {
        return isset($this->aiNoted[$c->id()]);
    }

    /** A pass starts: what the last one noted of the AI provider is let go (aiProviderFailed, aiBroken, settleAiFailures). */
    public function startPass(): void
    {
        $this->aiNoted = [];
        $this->aiOwed = [];
        $this->aiStreak = 0;
        $this->aiServedMark = \App\Lib\Harvester\Llm\AiProviderFailure::served();
        $this->aiBreakSaid = false;
    }

    /**
     * The pass is over: the outages its sources met (aiProviderFailed) count against them, once each, as any failed read
     * (Cursor::failed: blocked after repeated failures), unless the provider was down for the pass ($providerDown: it failed
     * more than it answered, CampaignOrchestrator). A page that makes the provider fail every time is so blocked in time,
     * while an outage for everyone is never counted. @return int the sources it counted against
     */
    public function settleAiFailures(bool $providerDown): int
    {
        $owed = $this->aiOwed;
        $this->aiOwed = [];
        if ($providerDown) { return 0; }
        foreach ($owed as [$c, $error]) { $this->sourceFailed($c, $error); }
        return count($owed);
    }

    /** A read or search failed on its source: counted against the cursor (Cursor::failed). */
    private function sourceFailed(Cursor $c, string $error): void
    {
        $c->failed($error);
    }

    /** True when a provider said its account's rate limit was reached (HTTP 429, or the transport's cooldown). */
    public static function isRateLimit(string $error): bool
    {
        return (bool) preg_match('/\bHTTP 429\b|rate limit exceeded|cooling down after rate limiting/i', $error);
    }

    /**
     * A search or read the account's rate limit refused is tried again later in the pass, at most
     * RATE_LIMIT_RETRIES times (the transport waits the limit out before the next call): the
     * cursor stays open and eligible, never counted as failed. False once its tries are used up.
     */
    private function requeuedAfterRateLimit(Cursor $c, string $error, string $what): bool
    {
        if (!self::isRateLimit($error) || ($this->rateLimited[$c->id()] ?? 0) >= self::RATE_LIMIT_RETRIES) {
            return false;
        }
        $this->rateLimited[$c->id()] = ($this->rateLimited[$c->id()] ?? 0) + 1;
        $this->notice(['stage' => 'rate-limit', 'message' => "rate limited: the {$what} is tried again after the wait"]);
        return true;
    }

    /**
     * True when the host's cursors wait for the next pass: it yielded nothing this pass, a read
     * on it failed, or its pages need the LLM budget that is spent.
     */
    public function isPaused(string $host): bool
    {
        return $this->hosts->isPaused($host);
    }

    /** True when the cursor waits for the next pass: it failed this pass, its host is paused, or the AI provider is down this pass. */
    public function waits(Cursor $c): bool
    {
        return isset($this->waiting[$c->id()]) || (!$c->isQuery() && $this->isPaused($c->host))
            // The AI provider failed reads in a row with none answered: no further source the AI must read is read this pass
            // (aiBroken); a search whose results are rows themselves (Maps, jobs) and a data API's records still run.
            || ($this->aiBroken() && !in_array($c->kind, [Cursor::MAPS_QUERY, Cursor::JOBS_QUERY, Cursor::DATA_API], true))
            // A web search whose results only the AI could read waits for the next pass once this one can no longer read
            // (stop_when_no_read); a search whose results are rows themselves (Maps, jobs) still runs.
            || ($c->kind === Cursor::SERP_QUERY && $this->cannotRead());
    }

    /**
     * The parked change stop_when_no_read: the pass's AI budget is spent (a page without a recipe answered llm_budget,
     * unfetched), so what a web search would find can no longer be read in this pass.
     */
    public function cannotRead(): bool
    {
        return $this->llmBudgetSpent && \App\Lib\Harvester\Parked::on('stop_when_no_read');
    }

    /**
     * A SERP query's one step (see step()).
     *
     * @return list<Cursor>
     */
    private function searchStep(Cursor $c, array $serpOpts, callable $deliver): array
    {
        if (is_string($c->params['answer_engine'] ?? null) && $c->params['answer_engine'] !== '') {
            return $this->answerStep($c);
        }
        $query = $c->value;
        $pending = null;
        $places = (array) ($serpOpts['locations'] ?? []);
        // A search for a lead's own page (CampaignStepper::queueLeads): the lead and its listing's evidence are ours, never sent.
        $params = array_diff_key($c->params, ['lead' => true, 'own_hosts' => true] + \App\Lib\Harvester\Discovery\BuyerSources::OWN_PARAMS);
        // The search type its results come from (what they resolve to is learned, noteResolved).
        $this->stepSearchType = strtolower((string) ($params['search_type'] ?? $serpOpts['search_type'] ?? 'search'));
        unset($serpOpts['locations']);
        // A search whose results are rows, read page by page (the parked change search_result_rows): its page past the first.
        $pageNo = max(1, $c->page);
        $multiPlace = $places !== [] && !isset($c->params['location']);
        if ($pageNo > 1 && !$multiPlace) { $params['page'] = $pageNo; }
        \App\Lib\Harvester\Campaign\StepStarted::search($query);
        try {
            if ($multiPlace) {
                // A search over several places: searched in each, its results joined (each link once). A place that is no place
                // the provider searches in (a group of countries, "worldwide") runs in one it does (SerpPlace; parked:
                // multi_country_reading), each place it gives searched once.
                $links = [];
                $seen = [];
                $searched = [];
                foreach ($places as $place) {
                    $opts = \App\Lib\Harvester\Discovery\SerpPlace::settled(array_merge($serpOpts, ['location' => (string) $place], $params));
                    $where = (string) ($opts['location'] ?? '');
                    if (isset($searched[$where])) { continue; }
                    $searched[$where] = true;
                    foreach ($this->serp->search($query, $opts) as $l) {
                        $key = is_array($l) ? (string) ($l['link'] ?? '') : (string) $l;
                        if ($key === '' || !isset($seen[$key])) { $links[] = $l; $seen[$key] = true; }
                    }
                }
            } elseif ($this->serp instanceof DeferredSerpProvider) {
                ['links' => $links, 'pending' => $pending] = $this->serp->searchDeferred($query, \App\Lib\Harvester\Discovery\SerpPlace::settled(array_merge($serpOpts, $params)));
            } else {
                $links = $this->serp->search($query, \App\Lib\Harvester\Discovery\SerpPlace::settled(array_merge($serpOpts, $params)));
            }
        } catch (\Throwable $e) {
            if ($this->aiProviderFailed($c, $e, ['query' => $query], 'search ' . $query)) { return []; }
            if ($this->requeuedAfterRateLimit($c, $e->getMessage(), 'search ' . $query)) {
                return [];
            }
            $this->recordError(['stage' => 'serp', 'query' => $query, 'error' => $e->getMessage()]);
            if (!self::isRateLimit($e->getMessage())) {
                $this->sourceFailed($c, $e->getMessage());   // open: tried again next pass (blocked after repeated failures)
            }
            $this->waiting[$c->id()] = true;
            return [];
        }
        $c->succeeded();
        $c->pagesRead++;
        $c->page = $pageNo + 1;
        $c->walked = max($c->walked, $pageNo);
        // A search whose results are rows, run again page by page for a refresh session (Cursor::reopenToRefresh): its pages
        // are run as far as they were, whatever they add (afterRefreshPage).
        $refreshLeft = $c->refreshing() ? $c->refreshLeft : 0;
        $refreshState = $c->refreshState;
        if ($pageNo === 1) {
            $hash = md5((string) json_encode(array_map(static fn($l) => is_array($l) ? [$l['link'] ?? null, $l['title'] ?? null] : $l, $links)));
            if ($c->recheck && $c->page1Hash === $hash) {
                $c->recheck = false;
                $c->close(Cursor::EXHAUSTED);   // the same results as before: nothing new to follow
                return [];
            }
            $c->recheck = false;
            $c->page1Hash = $hash;
        }
        $c->close(Cursor::EXHAUSTED);   // a query is searched once; its listings carry on
        $jobs = array_values(array_filter($links, static fn($l) => is_array($l) && !empty($l['jobs'])));
        if ($jobs !== []) {
            $page = $this->rows->serpRows('jobs', $jobs, $query);
            $added = $page !== [] ? $deliver($page, ['source' => 'jobs', 'query' => $query]) : 0;
            $this->pageOnward($c, $pageNo, $multiPlace, count($jobs), $added);
            $this->afterRefreshPage($c, $refreshLeft, $refreshState, count($jobs));
            return [];
        }
        $used = 0;
        $taken = [];
        $maps = [];
        $this->searchTally['searches']++;
        $this->searchTally['results'] += count($links);
        $found = $this->listingsFrom($c, $query, $links, $used, $taken, $maps);
        if ($maps !== []) {
            $page = $this->rows->serpRows('maps', $maps, $query);
            $added = $page !== [] ? $deliver($page, ['source' => 'maps', 'query' => $query]) : 0;
            $this->pageOnward($c, $pageNo, $multiPlace, count($maps), $added);
        }
        $this->afterRefreshPage($c, $refreshLeft, $refreshState, count($maps));
        if ($pending !== null && $used < $this->maxListingsPerQuery) {
            $this->unresolved[] = ['cursor' => $c, 'query' => $query, 'used' => $used, 'taken' => $taken, 'pending' => $pending,
                'due' => ($this->now)(), 'retried' => false];
        }
        return $found;
    }

    /**
     * After a page of a search whose results are rows run again for a refresh ($refreshLeft pages of it were left, the walk's
     * state to go back to $refreshState): while pages are left and the page gave results, the search stays open for its next
     * page, whatever the page added (its rows are seen again, not new); after its last page it goes back to its state (an
     * open one walks on; else as the page left it). Nothing for any other search.
     */
    private function afterRefreshPage(Cursor $c, int $refreshLeft, ?string $refreshState, int $results): void
    {
        if ($refreshLeft <= 0) { return; }
        $left = $refreshLeft - 1;
        if ($left > 0 && $results > 0) {
            $c->state = Cursor::OPEN;
            $c->refreshLeft = $left;
            $c->refreshState = $refreshState;
            $c->roundRelinked = true;   // run again to see its rows: expected to add little, not dry
            return;
        }
        $c->refreshLeft = 0;
        $c->refreshState = null;
        if ($refreshState === Cursor::OPEN) { $c->state = Cursor::OPEN; }
    }

    /** Most pages a search whose results are rows is read to (the API pages a search up to 40). */
    public const MAX_ROW_RESULT_PAGES = 10;

    /**
     * A search whose results are rows themselves (Maps places, job postings) stays open for its next page while its
     * pages add rows to the dataset (the parked change search_result_rows): a page that gave no result, or none the
     * dataset kept or merged, ends it, as do the page cap and a search over several places (its pages do not line up).
     * Off, a query is searched once, as before.
     *
     * @param int|null $added what the page's rows added to the dataset ($deliver's answer; null: not said)
     */
    private function pageOnward(Cursor $c, int $pageNo, bool $multiPlace, int $results, ?int $added): void
    {
        if (!self::rowResultsWhole() || $multiPlace || $results === 0 || ($added ?? 0) <= 0
            || $pageNo >= min($this->maxPagesPerListing, self::MAX_ROW_RESULT_PAGES)) {
            return;
        }
        $c->state = Cursor::OPEN;
    }

    /** True for a search result that is a row already (a Maps place): nothing to walk. @param mixed $link */
    private static function isRowRecord(mixed $link): bool
    {
        return is_array($link) && (!empty($link['maps']) || (!array_key_exists('link', $link) && isset($link['title'])));
    }

    /** The parked change search_result_rows: a search's row results are all kept, and paged while they add rows. */
    private static function rowResultsWhole(): bool
    {
        return \App\Lib\Harvester\Parked::on('search_result_rows');
    }

    /**
     * A query's result links as listing cursors, in result order, while it has listing slots
     * (maxListingsPerQuery). Maps records take a slot and go to $maps (they are rows already).
     * Links in $taken were handled already; drained, blocklisted or dead links take no slot, and
     * a host that may not be read joins as a blocked cursor without taking one.
     *
     * @param array<string,true> $taken
     * @param list<array<string,mixed>> $maps
     * @return list<Cursor>
     */
    private function listingsFrom(Cursor $c, string $query, array $links, int &$used, array &$taken, array &$maps): array
    {
        $found = [];
        if (is_string($c->params['lead'] ?? null) && $c->params['lead'] !== '') {
            return $this->leadPage($c, $query, $links, $taken);
        }
        $whole = self::rowResultsWhole();
        // The subject's sellers (buyer_sources): never pages to read, each a search of its own site's customer pages.
        if (!empty($c->params['vendors']) && $this->relation !== null) {
            return $this->vendorSearches($c, $links);
        }
        // A seller's own site searched for its customer pages: only its own pages, read on purpose even on a host the search
        // never reads otherwise (the subject's own site), as a site search reads its site.
        $vendor = $this->relation !== null && is_string($c->params['vendor'] ?? null) ? $c->params['vendor'] : '';
        foreach ($links as $link) {
            // Maps records are direct leads — no link to walk. With the parked change search_result_rows they are
            // all kept and take no listing slot: the cap is on links to walk, not on rows the search already paid for.
            $isRow = self::isRowRecord($link);
            if ($isRow && $whole) {
                $maps[] = $link;
                continue;
            }
            if ($used >= $this->maxListingsPerQuery) {
                if ($whole) { continue; }
                break;
            }
            if ($isRow) {
                $used++;
                $maps[] = $link;
                continue;
            }
            $url = (string) ($link['link'] ?? '');
            // Parked listing_from_page_one: a result that is a later page of a paginated list starts the list at its first page,
            // so the walk reads it in order from its start, not from the middle the search engine landed on.
            $pagePath = false;
            if ($url !== '' && \App\Lib\Harvester\Parked::on('listing_from_page_one')
                && ($first = \App\Lib\Harvester\Paginate\ParamPaginator::firstPage($url)) !== null) {
                $taken[$url] = true;
                [$url, $pagePath] = [$first['url'], $first['path']];
            }
            if ($vendor !== '' && ($url === '' || !\App\Lib\Harvester\Discovery\BuyerSources::onHost($url, $vendor)
                || isset($taken[$url]) || $this->hosts->isExhausted($url) || $this->hosts->isDead($url))) {
                continue;
            }
            if ($vendor === '' && ($url === '' || isset($taken[$url]) || $this->hosts->notASource($url))) {
                if ($url !== '' && !isset($taken[$url]) && $this->hosts->isBlocked($url)) { $this->searchTally['not_sources']++; }
                continue;   // handled / drained / blocklisted / dead this pass — skip without spending a slot
            }
            // A result whose title and snippet name nothing of the request's subject is not read (Discovery\ResultScreen); a seller's
            // own customer page is read on purpose, whatever its title.
            if ($vendor === '' && $this->screen !== null && \App\Lib\Harvester\Strictness::on('topic_relevance') && $this->screen->off((array) $link) && !$this->trustedResult((string) $url)) {
                $taken[$url] = true;
                $this->searchTally['off_subject']++;
                continue;
            }
            $taken[$url] = true;
            $listing = new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['query' => $query] + ($pagePath ? ['page_path' => true] : [])
                + ($vendor !== '' ? ['vendor' => $vendor] : []), $c->origin, $c->id());
            $this->resultType[$url] = $this->stepSearchType;   // kept apart: the cursor's identity stays as it was
            if ($this->hosts->offLimits($url)) {
                $listing->close(Cursor::BLOCKED, 'blocked for scraping');   // known, never read, no slot
                $this->searchTally['off_limits']++;
                $found[] = $listing;
                continue;
            }
            $this->searchTally['listings']++;
            $used++;
            $found[] = $listing;
        }
        return $found;
    }

    /**
     * A vendor search's results (buyer_sources): the subject's sellers. Each result host that may be read (not a social or
     * aggregator host, not one the search excludes, drained, dead or blocked, not a web search engine, not a platform the
     * site guides describe nor one buyer_sources.json lists), at most
     * BuyerSources::vendorsPerQuery() of this search and vendorsMax() of the pass, is searched for its own customer,
     * case-study and testimonial pages (BuyerSources::customerQuery), whose entries are the rows; the seller's own pages
     * here are never read, and the seller is never a row.
     *
     * @return list<Cursor>
     */
    private function vendorSearches(Cursor $c, array $links): array
    {
        $found = [];
        $hosts = [];
        foreach ($links as $link) {
            if (count($hosts) >= \App\Lib\Harvester\Discovery\BuyerSources::vendorsPerQuery() || count($this->vendorHosts) >= \App\Lib\Harvester\Discovery\BuyerSources::vendorsMax()) { break; }
            $url = is_array($link) ? (string) ($link['link'] ?? '') : (is_string($link) ? $link : '');
            // A platform the site guides describe (a social network, a news site, a directory, a marketplace, a job board), or one
            // that reviews, compares or discusses products (buyer_sources.json platforms), presents others: it is never a seller.
            if (preg_match('#^https?://#i', $url) !== 1 || $this->hosts->notASource($url) || $this->hosts->isOffLimits($url)
                || \App\Lib\Harvester\SearchEngineHosts::contains($url) || $this->knowledge?->site($url) !== null
                || \App\Lib\Harvester\Discovery\BuyerSources::isPlatform($url)) {
                continue;
            }
            $host = \App\Lib\Harvester\Discovery\BuyerSources::bareHost($url);
            if ($host === '' || isset($this->vendorHosts[$host])) { continue; }
            $this->vendorHosts[$host] = true;
            $hosts[] = $host;
            $found[] = new Cursor(Cursor::SERP_QUERY, \App\Lib\Harvester\Discovery\BuyerSources::customerQuery($host, $this->languages), '',
                ['vendor' => $host, 'search_type' => 'search'], $c->origin, $c->id());
        }
        if ($hosts !== []) {
            $this->notice(['stage' => 'vendors', 'url' => '', 'message' => count($hosts) . ' sellers found by "' . $c->value . '" (' . implode(', ', $hosts)
                . '): their customer, case-study and testimonial pages are searched for the rows; the sellers themselves are never rows']);
        }
        return $found;
    }

    /**
     * A search for a lead's own page: its first result whose title names the lead (every word of
     * the name) is followed, read as the record of the entity; nothing else is read.
     *
     * @param array<string,true> $taken
     * @return list<Cursor>
     */
    private function leadPage(Cursor $c, string $query, array $links, array &$taken): array
    {
        $name = \App\Lib\Harvester\Entity\IdentityTokens::sequence((string) $c->params['lead']);
        foreach ($links as $link) {
            $url = is_array($link) ? (string) ($link['link'] ?? '') : '';
            $title = \App\Lib\Harvester\Entity\IdentityTokens::sequence(is_array($link) ? (string) ($link['title'] ?? '') : '');
            if ($url === '' || $name === [] || isset($taken[$url]) || $this->hosts->notASource($url) || $this->hosts->offLimits($url)) { continue; }
            if (array_diff($name, $title) !== []) { continue; }
            $taken[$url] = true;
            return [new Cursor(Cursor::SEED_URL, $url, Cursor::hostOf($url), ['follow' => true, 'lead' => (string) $c->params['lead'], 'query' => $query,
                'follow_origin' => \App\Lib\Harvester\Campaign\PagePipeline::FOLLOW_SEARCH]
                + (!empty($c->params['own_hosts']) ? ['own_hosts' => (array) $c->params['own_hosts']] : [])
                + (is_array($c->params['evidence'] ?? null) ? ['evidence' => $c->params['evidence']] : []), $c->origin, $c->id())];
        }
        return [];
    }

    /** True while web searches of this pass wait for their redirect links to resolve. */
    public function hasUnresolved(): bool
    {
        return $this->unresolved !== [];
    }

    /** @return array<string, true> the ids of the searches whose links still wait to resolve */
    public function unresolvedIds(): array
    {
        $out = [];
        foreach ($this->unresolved as $u) { $out[$u['cursor']->id()] = true; }
        return $out;
    }

    /**
     * Resolve the redirect links of the web searches answered without them (see
     * DeferredSerpProvider): their links join as listing cursors, in the slots each query has
     * left. Free; done after other work, when the answers are old enough to resolve quickly.
     * An answer whose resolve failed or left links unresolved is tried once more, after the
     * wait the provider asks for; links still unresolved then are left out, with a notice.
     * Answers not due yet wait for a later call, or, with $waitForDue, are waited for. $stop
     * (halt, time) is checked before each answer; what is left stays for a later call.
     *
     * @param ?callable():bool $stop
     * @return list<array{0: Cursor, 1: list<Cursor>}> each query cursor with the listings it found
     */
    public function resolveUnresolved(?callable $stop = null, bool $waitForDue = false): array
    {
        $out = [];
        $todo = $this->unresolved;
        $this->unresolved = [];
        while (($u = array_shift($todo)) !== null) {
            $wait = $u['due'] - ($this->now)();
            if ($wait > 0 && !$waitForDue) {
                $this->unresolved[] = $u;
                continue;
            }
            if ($wait > 0) {
                ($this->sleep)($wait);
            }
            if (!$this->serp instanceof DeferredSerpProvider || ($stop !== null && $stop())) {
                array_push($this->unresolved, $u, ...$todo);
                break;
            }
            $r = $this->serp->resolveDeferred($u['pending']);
            $used = $u['used'];
            $taken = $u['taken'];
            $maps = [];
            $out[] = [$u['cursor'], $this->listingsFrom($u['cursor'], $u['query'], $r['links'], $used, $taken, $maps)];
            if ($r['pending'] === null || $used >= $this->maxListingsPerQuery) {
                continue;
            }
            if (!$u['retried']) {
                $this->unresolved[] = ['used' => $used, 'taken' => $taken, 'pending' => $r['pending'],
                    'due' => ($this->now)() + max(1, (int) $r['retry_after']), 'retried' => true] + $u;
                continue;
            }
            $this->droppedLinks($u['query'], (int) $r['unresolved']);
        }
        return $out;
    }

    /** Give up on the links still waiting to resolve (the pass is over), with a notice each. */
    public function dropUnresolved(): void
    {
        foreach ($this->unresolved as $u) {
            $this->droppedLinks($u['query'], 0);
        }
        $this->unresolved = [];
    }

    private function droppedLinks(string $query, int $count): void
    {
        $what = $count > 0 ? "{$count} result " . ($count === 1 ? 'link' : 'links') : 'Some result links';
        $verb = $count === 1 ? 'was' : 'were';
        $this->notice(['stage' => 'search', 'url' => '', 'message' => "{$what} of the search \"{$query}\" did not resolve and {$verb} left out"]);
    }

    /**
     * True when a failed read's error says the site answered "not found" for the address (Ujeebu's
     * answer for the page: error_code 404 or 410, "Invalid status code from URL: 404", "the site
     * answered 404") and nothing in it says anything else: no other status of the site, no server
     * error, no time-out, no refusal. A raw HTTP 404 of the API itself (a wrong endpoint, a page a
     * replay never saved) is not the site's answer and is no such error.
     */
    public static function notFound(string $error): bool
    {
        $gone = '(?:404|410)\b';
        $said = preg_match('/"error_code"\s*:\s*' . $gone . '|status code from URL:\s*' . $gone . '|the site answered ' . $gone . '/i', $error) === 1;
        if (!$said) { return false; }
        $other = '/"error_code"\s*:\s*(?!404\b|410\b)\d{3}|status code from URL:\s*(?!404\b|410\b)\d{3}|the site answered (?!404\b|410\b)\d{3}'
            . '|\bHTTP (?:5\d\d|401|403|407|429|451)\b|timed? ?out|captcha|forbidden|blocked|denied/i';
        return preg_match($other, $error) !== 1;
    }

    /**
     * A site search asked for an entity the request does not name (company=php on a board site:
     * Discovery\SiteSearchEntities) is never called: the cursor closes with why, said in a notice,
     * and the web search on that site with its words (Planner::asWebQuery) joins the frontier in its
     * place. Null when the search may run (or the request was never given: siteSearchesFor).
     *
     * @return ?list<Cursor>
     */
    private function entityNotNamed(Cursor $c): ?array
    {
        if ($this->siteSearchRequest === null || $this->knowledge === null) { return null; }
        $site = strtolower(trim((string) ($c->params['site'] ?? '')));
        $search = (array) ($c->params['search'] ?? []);
        $recipe = $site === '' ? null : $this->knowledge->searchRecipeFor($site);
        $unnamed = $recipe === null ? [] : \App\Lib\Harvester\Discovery\SiteSearchEntities::unnamed($recipe, $search, $this->siteSearchRequest, $this->siteSearchTopic);
        if ($unnamed === []) { return null; }
        $why = \App\Lib\Harvester\Discovery\SiteSearchEntities::why($site, $unnamed);
        $c->close(Cursor::EXHAUSTED, $why);
        $this->notice(['stage' => 'site-search', 'url' => 'https://' . $site . '/', 'message' => $why]);
        $query = Planner::asWebQuery(['site' => $site, 'search' => $search]);
        return $query === null ? [] : [new Cursor(Cursor::SERP_QUERY, $query, '', [], $c->origin, $c->id())];
    }

    /**
     * A site search cursor's start: the listing URL its site's search recipe builds, the read
     * hints and the pager. Null (and the cursor closed as blocked) when it can't be built.
     *
     * @return ?array{0:string, 1:array<string,mixed>, 2:?callable}
     */
    private function siteSearchStart(Cursor $c): ?array
    {
        $site = strtolower(trim((string) ($c->params['site'] ?? '')));
        $search = (array) ($c->params['search'] ?? []);
        $label = SiteSearchStrategy::label($site, $search);
        $fail = function (string $error) use ($c, $label, $site): null {
            $this->recordError(['stage' => 'site-search', 'query' => $label, 'url' => 'https://' . $site . '/', 'error' => $error]);
            $c->close(Cursor::BLOCKED, $error);
            return null;
        };
        if ($this->knowledge === null) {
            return $fail('no site knowledge loaded');
        }
        if ($this->hosts->offLimits('https://' . $site . '/')) {
            $c->close(Cursor::BLOCKED, 'blocked for scraping');
            return null;
        }
        $recipe = $this->knowledge->searchRecipeFor($site);
        if ($recipe === null) {
            return $fail("no site search for {$site}");
        }
        $built = $recipe->buildUrl($search);
        ['url' => $url, 'warnings' => $warnings] = $built;
        if ($c->page === 1) {
            foreach ([...$warnings, ...($built['ignored'] ?? [])] as $w) {
                $this->notice(['stage' => 'site-search', 'url' => $url, 'message' => "site search {$site}: {$w}"]);
            }
        }
        if ($url === '') {
            return $fail("site search {$site}: " . implode('; ', $warnings));
        }
        $hints = $recipe->resultRecipe !== '' ? ['recipe' => $recipe->resultRecipe] : [];
        return [$url, $hints, self::searchPager($recipe, $search)];
    }

    /**
     * Read up to $maxPages pages of a cursor from where it stands, following its pagination.
     * The cursor closes as
     * - exhausted when there is no next page, a page yields no entries the source hasn't
     *   already returned (end of list, or a site that ignores the page param), a page's
     *   identity set equals the previous page's or names no entry this walk's earlier pages did
     *   not (a repeated page: its entries are not handed over), the page cap
     *   (pagination.max_pages) is reached, or a rechecked page 1 is unchanged;
     * - dead after two pages in a row that added nothing to the dataset (when $deliver says);
     * A read where every path failed leaves the cursor open on that page and skipped for the
     * rest of the pass (Cursor::failed: blocked after repeated failures); one the AI provider could
     * not serve leaves it exactly as it was (aiProviderFailed: never counted against it).
     * Generic — not source-specific. Each page's candidates are handed to $deliver before the
     * next page is fetched; the cursor is left on the next page, ready for its next step.
     *
     * @param array<string,mixed> $hints read hints for every page (e.g. the recipe to read with)
     * @param ?callable(int $page):?string $pager the URL after page N when the reader gives no next link
     * @return int candidates produced by this step
     */
    private function walkCursor(Cursor $c, string $start, string $query, int $maxPages, callable $deliver, array $hints = [], ?callable $pager = null): int
    {
        $hints += $this->hosts->accessHints($start);
        if ($this->entityType !== '') { $hints['entity'] = $this->entityType; $hints['entity_terms'] = $this->entityTerms; }
        if ($this->languages !== []) { $hints['languages'] = $this->languages; }
        if ($this->relation !== null) { $hints['relation'] = $this->relation; }
        $hints['stop'] = fn(): bool => $this->budgetStop();   // the reader stops between chunks of a long page
        $produced = 0;
        $this->walkStoppedOnBudget = false;
        $this->walkNotFound = false;
        // A walk read again for a refresh session (the parked refresh_core): each of its reads goes on the session's tape, and
        // so does its end (RefreshTape: its rows seen again, or found gone only when the whole walk was read).
        $refreshing = $c->refreshing();
        $refreshFailed = false;
        $this->walkAiFailed = false;
        for ($read = 0; $read < $maxPages; $read++) {
            $current = $c->next ?? $start;
            $page = $c->page;
            // A page step: what was worked out for the previous page is let go, and a worker
            // that dies now can say which page it was on.
            PageInProgress::step($current);
            if ($page > $this->maxPagesPerListing) {
                $c->close(Cursor::EXHAUSTED);   // the walk's page cap (pagination.max_pages)
                break;
            }
            // Stop paginating the moment the credit cap is met (the step's first page was
            // already let through by the caller) — keeps discovery from blowing past the budget.
            if ($read > 0 && $this->budgetStop()) { break; }
            // Past the lead reserve the step ends after its first page; the cursor waits on this one (CS35).
            if ($read > 0 && $this->pageStopWhen !== null && ($this->pageStopWhen)($c)) { break; }
            $result = null;
            $failed = null;
            \App\Lib\Harvester\Campaign\StepStarted::page($current, $page);
            try {
                // A page read again for its rows' detail links is read so that entry links are kept.
                $result = $this->reader->read($current, $this->rows->schema(), 'listing', $c->relinkLeft > 0 ? $hints + ['links' => true] : $hints);
            } catch (\Throwable $e) {
                // Every read path failed. Do NOT abort the page — single-record capture can still
                // pull ONE lead from it on page 1 (data can live on any page).
                $failed = $e->getMessage();
                RefreshTape::read($current, $c->id(), $page, false, 0, $failed);
                if ($refreshing) { $refreshFailed = true; }
                // What the read tried on its way (a retry after a pause, a read with a wait: the parked read_retries) is
                // shown as a read's notices are, also when nothing came of it.
                foreach ($e instanceof \App\Lib\Harvester\Read\ReadFailed ? $e->notices : [] as $msg) {
                    $this->notice(['stage' => 'access', 'url' => $current, 'message' => (string) $msg]);
                }
                if (self::notFound($failed)) {
                    // The site answered that nothing is at this address (a search built with our own
                    // parameters that found nothing, a dead link): no refusal. The cursor closes as read,
                    // nothing counts toward blocking it, its host is neither paused nor taken as barren,
                    // and the pass says it found nothing there (stage not_found), not that it failed.
                    $this->walkNotFound = true;
                    $c->close(Cursor::EXHAUSTED, 'not found: ' . mb_substr($failed, 0, 200));
                    $this->recordError(['stage' => 'not_found', 'url' => $current, 'query' => $query, 'error' => $failed]);
                    break;
                }
                // The AI provider could not read the page (no single-page capture either: it is read again, whole, later).
                if ($this->aiProviderFailed($c, $e, ['url' => $current, 'query' => $query], 'read of ' . $current)) {
                    $this->walkAiFailed = true;
                    break;
                }
                $this->recordError(['stage' => 'extract', 'url' => $current, 'error' => $failed]);
            }
            // The page's own version in the search's language was read instead (Read\PageLanguage): the
            // rows, their sources and the walk's next page are that page's.
            // (The reader's notice says so; it is shown with the read's other notices below.)
            if ($failed === null && is_string($result['read_url'] ?? null) && $result['read_url'] !== '') {
                $current = $result['read_url'];
            }
            // A page paid for now: read, and not from the search's saved copies (the fill estimate's
            // credits per page count only these).
            $fresh = $failed === null && empty($result['stopped']) && ($result['fetched'] ?? true) !== false;
            if ($failed === null && empty($result['stopped'])) {
                RefreshTape::read($current, $c->id(), $page, true, count(array_filter($result['entries'] ?? [], 'is_array')));
            }
            foreach (($result['errors'] ?? []) as $err) {
                // A path that failed before another one answered (e.g. the recipe) stays visible.
                $this->recordError(['stage' => (string) ($err['stage'] ?? 'extract'), 'url' => $current, 'error' => (string) ($err['error'] ?? '')]);
            }
            if (($result['stopped'] ?? null) === 'llm_budget') {
                // The LLM budget is spent: this page (and single-page capture) would need it. End
                // the step; the cursor stays on this page. Recipe-backed pages elsewhere are still read.
                $this->walkStoppedOnBudget = true;
                $this->hosts->pause(Cursor::hostOf($current));
                if (!$this->llmBudgetSpent) {
                    $this->llmBudgetSpent = true;
                    $this->notice(['stage' => 'llm-budget', 'url' => $current, 'message' => 'LLM budget reached: pages without a recipe are no longer read']);
                }
                if ($this->progress !== null) { ($this->progress)(['url' => $current, 'page' => $page, 'candidates' => $produced, 'fresh' => $fresh]); }
                break;
            }
            if ($failed === null && is_array($result['follow'] ?? null) && $result['follow'] !== []) {
                foreach ($result['follow'] as $u) {
                    if (is_string($u) && $u !== '') {
                        $this->followed[] = new Cursor(Cursor::SEED_URL, $u, Cursor::hostOf($u), ['follow' => true, 'query' => $query], $c->origin, $c->id());
                    }
                }
                $this->notice(['stage' => 'follow', 'url' => $current, 'message' => count($result['follow']) . ' results on ' . Cursor::hostOf($current)
                    . ' are another kind than one row of this search: their own pages are read for it']);
            }
            if ($failed === null && $page === 1) { $this->noteResolved($c, $current, $result); }
            if ($failed === null && is_array($result['follow'] ?? null) && $result['follow'] !== [] && ($result['entries'] ?? []) === []) {
                $c->succeeded();
                $c->pagesRead++;
                $c->close(Cursor::EXHAUSTED);
                $produced += count($result['follow']);   // the host gave something to read: it is no dead host
                break;
            }
            if ($failed !== null && $this->requeuedAfterRateLimit($c, $failed, 'read of ' . $current)) {
                break;   // the cursor stays on this page, read again later this pass; the host is not paused
            }
            if ($failed !== null) {
                $this->hosts->pause(Cursor::hostOf($current));   // errors pause the host for the pass
            } else {
                $c->succeeded();
                $c->pagesRead++;
                $c->walked = max($c->walked, $page);
            }
            foreach (($result['notices'] ?? []) as $msg) {
                // e.g. a proxy step-up on an unknown host: it costs more, so it is shown.
                $this->notice(['stage' => 'access', 'url' => $current, 'message' => (string) $msg]);
            }
            $entries = array_values(array_filter($result['entries'] ?? [], 'is_array'));
            // An LLM read of page 1 that finds fewer than LISTING_MIN entries is a single page
            // (e.g. a practice homepage), not a directory: let single-record capture take it.
            // When the search says what one row is, a page of one such entry is that entity's own page.
            $own = [];
            if ($page === 1 && in_array($result['via'] ?? '', ['markdown-llm', 'html-llm'], true) && count($entries) < self::LISTING_MIN) {
                if ($this->entityType !== '' && count($entries) === 1) { $own = $entries; }
                $entries = [];
            }
            if (!$entries) {
                $pageRows = $page === 1 ? $this->rows->singlePageRows($current, $query, $result ?? [], $hints) : [];
                if ($pageRows === [] && $own !== []) {
                    [$ownDatas] = $this->rows->entries($own);
                    [$pageRows] = $this->rows->pageRows($ownDatas, $c, $current, $query, 1, is_string($result['via'] ?? null) ? $result['via'] : null, self::lang($result ?? []));
                }
                $produced += count($pageRows);
                if ($this->progress !== null) { ($this->progress)(['url' => $current, 'page' => $page, 'candidates' => $produced, 'fresh' => $fresh]); }
                if ($pageRows !== []) {
                    $deliver($pageRows, ['source' => 'single-page', 'url' => $current, 'page' => 1, 'query' => $query, 'page_text' => self::pageText($result ?? [])]);
                }
                if ($failed !== null && $pageRows === []) {
                    // A failed read keeps the cursor on this page, open for the next pass (blocked
                    // after repeated failures); the rest of this pass skips it.
                    if (!self::isRateLimit($failed)) { $this->sourceFailed($c, $failed); }   // a rate limit never moves a cursor toward blocked
                    $this->waiting[$c->id()] = true;
                } else {
                    if ($failed !== null) { $c->pagesRead++; }   // the page still gave its one record
                    $c->close(Cursor::EXHAUSTED);
                }
                break;
            }
            [$datas, $idsHash] = $this->rows->entries($entries);
            $names = $this->rows->names($datas);
            // The site served an earlier page again (it ignores the page param): the same names as
            // the previous page, or none but names this walk's earlier pages gave (the reader may
            // give an article read again with a name fewer and other words). Stopped before its
            // entries are handed over: read again in other words, they would be new rows of the
            // entities already found.
            if (($c->prevIds !== null && $idsHash !== null && $idsHash === $c->prevIds) || ($page > 1 && $c->knowsAll($names))) {
                // The site served the previous page again (it ignores the page param): stop paying for it.
                $host = (string) (parse_url($current, PHP_URL_HOST) ?: $current);
                $this->notice(['stage' => 'repeated-page', 'url' => $current, 'message' => "page repeated on {$host}, stopped"]);
                if ($this->progress !== null) { ($this->progress)(['url' => $current, 'page' => $page, 'candidates' => $produced, 'fresh' => $fresh]); }
                $c->close(Cursor::EXHAUSTED);
                break;
            }
            $c->prevIds = $idsHash;
            $c->rememberNames($names);
            if ($page === 1) {
                if ($c->recheck && $idsHash !== null && $idsHash === $c->page1Hash) {
                    // Find more: page 1 is what it was when this source was drained — nothing new.
                    $c->recheck = false;
                    if ($this->progress !== null) { ($this->progress)(['url' => $current, 'page' => $page, 'candidates' => $produced, 'fresh' => $fresh]); }
                    $c->close(Cursor::EXHAUSTED);
                    break;
                }
                $c->recheck = false;
                $c->page1Hash = $idsHash;
            }
            [$pageRows, $newOnPage] = $this->rows->pageRows($datas, $c, $current, $query, $page, isset($result['via']) ? (string) $result['via'] : null, self::lang($result));
            $produced += count($pageRows);
            if ($this->progress !== null) { ($this->progress)(['url' => $current, 'page' => $page, 'candidates' => $produced, 'fresh' => $fresh]); }
            $added = null;
            if ($pageRows !== []) {
                // Hand the page over NOW — the caller persists it before page+1 is fetched.
                $added = $deliver($pageRows, ['source' => 'extract', 'url' => $current, 'page' => $page, 'query' => $query, 'page_text' => self::pageText($result ?? [])]
                    + (is_string($c->params['vendor'] ?? null) && $c->params['vendor'] !== '' ? ['vendor' => (string) $c->params['vendor']] : []));
            }
            if ($c->refreshLeft > 0) {
                // A page read again for a refresh session: its rows are seen again, so it adds little and the closing rules
                // below don't apply; after the last such page the cursor goes back to its state (an open one walks on).
                $c->refreshLeft--;
                $c->roundRelinked = true;
                $c->emptyStreak = 0;
                if ($c->refreshLeft === 0) {
                    $back = $c->refreshState ?? Cursor::EXHAUSTED;
                    $c->refreshState = null;
                    if ($back !== Cursor::OPEN) {
                        $c->close($back);
                        break;
                    }
                }
            } elseif ($c->relinkLeft > 0) {
                // A page read again for its rows' detail links: it is expected to add little, so
                // the closing rules below don't apply; after the last such page the cursor goes
                // back to its state (an open one walks on).
                $c->relinkLeft--;
                $c->roundRelinked = true;
                $c->emptyStreak = 0;
                if ($c->relinkLeft === 0) {
                    $back = $c->relinkState ?? Cursor::EXHAUSTED;
                    $c->relinkState = null;
                    if ($back !== Cursor::OPEN) {
                        $c->close($back);
                        break;
                    }
                }
            } else {
                if (is_int($added) || $pageRows === []) {
                    $c->emptyStreak = (int) $added > 0 ? 0 : $c->emptyStreak + 1;
                }
                if ($page > 1 && $newOnPage === 0) {
                    $c->close(Cursor::EXHAUSTED);   // pagination produced nothing new -> stop this source
                    break;
                }
                if ($c->emptyStreak >= self::DEAD_AFTER_EMPTY_PAGES) {
                    $c->close(Cursor::DEAD, 'pages added nothing new');
                    break;
                }
            }
            $next = $result['next_url'] ?? null;
            if ((!is_string($next) || $next === '') && self::oneRecordPage($result ?? [])) {
                // A site recipe that reads one record per page (a repository's, a profile's) gave its record: the page has no
                // later pages to number. Battery run 1 paid "?page=2" of 12 GitHub repository pages (pdf-table-libraries).
                $c->close(Cursor::EXHAUSTED);
                break;
            }
            if (!is_string($next) || $next === '') {
                // A list started at its first page whose later pages are /page/N segments (listing_from_page_one): numbered so.
                $next = $pager !== null ? $pager($page)
                    : (!empty($c->params['page_path']) ? \App\Lib\Harvester\Paginate\ParamPaginator::pathPage($c->value, $page + 1)
                        : $this->paginator->next($current, $page, $result['html'] ?? null));
            }
            if ($next === null || $next === $current || $this->hosts->offLimits($next)) {
                $c->close(Cursor::EXHAUSTED);
                break;
            }
            $c->next = $next;
            $c->page = $page + 1;
        }
        if ($refreshing && !$c->refreshing()) {
            // The walk was read again to its end (or ended): whether a page of it could not be read is said with it.
            RefreshTape::familyDone($c->id(), $c->walked, $refreshFailed || $this->walkNotFound || $c->state === Cursor::BLOCKED);
        }
        PageInProgress::step(null);
        return $produced;
    }

    /** Whether a read was answered by a site recipe that reads one record per page (its page type a detail or a page, not a listing). */
    private static function oneRecordPage(array $result): bool
    {
        return ($result['via'] ?? '') === 'recipe' && in_array($result['page_type'] ?? '', ['detail', 'page'], true);
    }

    /** The language of the page a read read, when it is none of the search's (the reader's `lang`); null otherwise. */
    private static function lang(array $result): ?string
    {
        return is_string($result['lang'] ?? null) && $result['lang'] !== '' ? $result['lang'] : null;
    }

    /** The page as the read saw it (its HTML, else its markdown), for checking what was read from it; '' when unknown. */
    private static function pageText(array $result): string
    {
        foreach (['html', 'text'] as $k) {
            if (is_string($result[$k] ?? null) && trim($result[$k]) !== '') { return $result[$k]; }
        }
        return '';
    }
}
