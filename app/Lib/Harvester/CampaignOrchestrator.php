<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Campaign\{CampaignScheduler, CampaignStepper, DetailReads, GapFillRounds, PagePipeline, PassEvents, PassTally, RevealReads, SourceDiagnostics, StepStarted};
use App\Lib\Harvester\Reveal\RevealSetup;
use App\Lib\Harvester\Attribution\{Attribution, SharedPhones, SharedValues, SiteContacts};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\SchemaFields;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Discovery\SerpQueriesStrategy;
use App\Lib\Harvester\Enrich\DetailPhase;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Frontier\FrontierStore;
use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\RowSink;
use App\Lib\Harvester\Store\RunRecorder;

final class CampaignOrchestrator implements OrchestratorRunner
{
    /** @var callable|null fn(array $iterationStats): void — optional progress reporter */
    private $reporter = null;

    /** @var callable|null fn(array $activity): void — optional fine-grained activity reporter (realtime status) */
    private $activity = null;

    public function __construct(
        private readonly Discoverer $discoverer,
        private readonly RowNormalizer $normalizer,
        private readonly RowJudge $judge,
        private readonly RowEnricher $enricher,
        private readonly CampaignEvaluator $evaluator,
        private readonly RowSink $sink,
        private readonly RunRecorder $recorder,
        private readonly CostMeter $meter,
        private readonly JobConfig $config,
        private readonly ?SteeringProfile $steering = null,
        private readonly ?ExplorationProfile $exploration = null,
    ) {}

    public function onIteration(callable $reporter): void { $this->reporter = $reporter; }

    public function onActivity(callable $cb): void { $this->activity = $cb; }

    /** @var callable|null fn(): list<string> — things said in passing since the last call (RetryingTransport::drainNotices) */
    private $noticeSource = null;

    /** Where to collect passing notices (e.g. a rate-limit wait); each becomes a `notice` run event. */
    public function useNoticeSource(callable $drain): void { $this->noticeSource = $drain; }

    /** Where the search's frontier is kept between steps and passes (in memory when not set). */
    private ?FrontierStore $frontierStore = null;

    /** Pages each host gets per round (harvester.yml engine.pages_per_round). */
    private int $pagesPerRound = self::PAGES_PER_ROUND;

    public const PAGES_PER_ROUND = 2;

    /** New SERP queries each round runs before its listings (harvester.yml engine.queries_per_round). */
    private int $queriesPerRound = self::QUERIES_PER_ROUND;

    public const QUERIES_PER_ROUND = 4;

    /** Share of the pass's credit cap the automatic gap fill may spend (harvester.yml gap_fill.max_share). */
    private float $gapFillShare = self::GAP_FILL_SHARE;

    public const GAP_FILL_SHARE = 0.33;

    /** Share of a pass's time kept for the closing gap fill: discovery stops before it. */
    public const FILL_RESERVE = CampaignScheduler::FILL_RESERVE;

    /** Fewest pages the automatic gap fill may read in a round, however few discovery read. */
    public const GAP_FILL_MIN_READS = CampaignScheduler::GAP_FILL_MIN_READS;

    public function useFrontierStore(?FrontierStore $store): void { $this->frontierStore = $store; }

    /** @var ?list<array<string,mixed>> the dataset's leads not yet confirmed (null: no leads kept, every entry a row) */
    private ?array $leadsSeed = null;
    private ?\App\Lib\Harvester\Campaign\LeadBook $leadBook = null;
    /** The leads entries past the candidate bound are held in: the lead book, or one of its own on a search that follows no leads. */
    private ?\App\Lib\Harvester\Campaign\LeadBook $heldBook = null;
    /** @var array<string, array<string,int>> search type => what its results resolved to this pass */
    private array $resolved = [];

    /** The dataset's leads not yet confirmed (stats.leads.items): entries only named are leads this pass, not rows. @param list<array<string,mixed>> $leads */
    public function useLeads(array $leads): void { $this->leadsSeed = $leads; }

    public function pagesPerRound(int $pages): void { $this->pagesPerRound = max(1, $pages); }

    public function queriesPerRound(int $queries): void { $this->queriesPerRound = max(1, $queries); }

    public function gapFillShare(float $share): void { $this->gapFillShare = max(0.0, min(1.0, $share)); }

    /** @var callable|null fn(): bool — true once the run's owner halted it (cancelled, monthly cap) */
    private $haltProbe = null;

    /** The owner's halt signal: once true, the pass stops at once and leaves the frontier as it was. */
    public function haltWhen(?callable $probe): void { $this->haltProbe = $probe; }

    /** @var array{0:int, 1:int} the AI provider's noted failures and answered calls when the pass began (Llm\AiProviderFailure) */
    private array $aiBefore = [0, 0];

    /**
     * The reads the AI provider could not serve this pass (Llm\AiProviderFailure: once per source, and each row's page read)
     * and the AI calls it answered, null when it failed none. Self-hosted, the provider's last words too (they are about the
     * person's own key); hosted they stay in the server's log, never in what a customer reads.
     *
     * `down`: the provider was down for the pass: it failed more than it answered, or the discovery breaker tripped (a pass
     * that read pages before an outage answered more calls than the breaker lets fail).
     *
     * @return ?array{failures:int, served:int, down:bool, error?:string}
     */
    private function aiProvider(): ?array
    {
        $failures = \App\Lib\Harvester\Llm\AiProviderFailure::noted() - $this->aiBefore[0];
        if ($failures <= 0) { return null; }
        $served = \App\Lib\Harvester\Llm\AiProviderFailure::served() - $this->aiBefore[1];
        return ['failures' => $failures, 'served' => $served, 'down' => $failures > $served || $this->discoverer->aiTripped()]
            + (\App\Lib\Account\Edition::isHosted() ? [] : ['error' => \App\Lib\Harvester\Llm\AiProviderFailure::lastNoted()]);
    }

    /** Reads the stored rows' own pages for their empty fields after each round (none when not set). */
    private ?GapFiller $gapFiller = null;
    /** The stored rows the gap fill works on (the run's owner keeps them). */
    private ?FillStore $fillStore = null;
    /** @var list<string>|null a fill-only pass: these fields are filled, nothing is discovered */
    private ?array $fillOnly = null;

    public function useGapFiller(?GapFiller $filler): void { $this->gapFiller = $filler; }

    public function useFillStore(?FillStore $store): void { $this->fillStore = $store; }

    /** @param list<string>|null $fields a fill-only pass for these fields (null: an ordinary pass) */
    public function fillOnly(?array $fields): void { $this->fillOnly = $fields; }

    /** @var array{learn_after:int, missing_share:float, max_per_step:int, max_per_host_pass:int}|null detail reads in discovery (null: off) */
    private ?array $detail = null;

    public const DETAIL_LEARN_AFTER = 5;
    public const DETAIL_MISSING_SHARE = 0.8;
    public const DETAIL_MAX_PER_STEP = 25;
    public const DETAIL_MAX_PER_HOST_PASS = 200;

    /**
     * Read detail pages as part of discovery (harvester.yml detail.*): once a host's listings
     * yielded $learnAfter rows of which $missingShare lack a wanted field and link their own
     * page, each of its listing steps is followed by reads of those rows' detail pages (at most
     * $maxPerStep a step, and $maxPerHostPass fetched on one host in a pass). Needs the gap
     * filler and the fill store.
     */
    public function detailReads(int $learnAfter = self::DETAIL_LEARN_AFTER, float $missingShare = self::DETAIL_MISSING_SHARE, int $maxPerStep = self::DETAIL_MAX_PER_STEP,
        int $maxPerHostPass = self::DETAIL_MAX_PER_HOST_PASS): void
    {
        $this->detail = ['learn_after' => max(1, $learnAfter), 'missing_share' => max(0.0, min(1.0, $missingShare)), 'max_per_step' => max(1, $maxPerStep),
            'max_per_host_pass' => max(1, $maxPerHostPass)];
    }

    /** Page reveals of what detail pages hide behind a click (harvester.yml reveal.*; null: off). */
    private ?RevealSetup $reveal = null;

    /** Reveal the fields the hosts' detail pages don't give plainly (needs the detail reads). */
    public function useReveal(?RevealSetup $setup): void { $this->reveal = $setup; }

    /** What earlier searches learned about hosts (detail-held fields, credits per page). */
    private ?HostKnowledge $hostKnowledge = null;

    /** How long a host found to hide its values behind placeholders is read last by later searches. */
    public const MASKED_HOST_DAYS = 90;

    public function useHostKnowledge(?HostKnowledge $knowledge): void { $this->hostKnowledge = $knowledge; }

    /** @var callable|null fn(string $url): list<string> — a page's saved copies (never fetched); null: none */
    private $cachedCopies = null;

    /** The search's saved pages, read to give earlier rows their detail links (never fetched). */
    public function useCachedCopies(?callable $copies): void { $this->cachedCopies = $copies; }

    /** Credits the pass may spend before the search crosses its approval threshold (null: none). */
    private ?float $approvalAllowance = null;

    /** The pass's accounting by tool (Campaign\ToolLedger): its summary is the pass's `tools` (Knowledge\ToolOutcomes learns from it). */
    private ?\App\Lib\Harvester\Campaign\ToolLedger $toolLedger = null;
    /** The parked tool policy (tool_policy): null when off. */
    private ?\App\Lib\Harvester\Discovery\ToolPolicy $toolPolicy = null;

    public function useToolLedger(?\App\Lib\Harvester\Campaign\ToolLedger $ledger): void { $this->toolLedger = $ledger; }

    public function useToolPolicy(?\App\Lib\Harvester\Discovery\ToolPolicy $policy): void { $this->toolPolicy = $policy; }

    /** The plan's data API actions' tool (the parked data_apis): null when off or none planned. */
    private ?\App\Lib\Engine\DataApi\DataApiTool $dataApis = null;

    public function useDataApis(?\App\Lib\Engine\DataApi\DataApiTool $tool): void { $this->dataApis = $tool; }

    /** The parked crawl tool (crawl_tool): null when off. */
    private ?\App\Lib\Harvester\Campaign\CrawlTool $crawl = null;

    public function useCrawl(?\App\Lib\Harvester\Campaign\CrawlTool $crawl): void { $this->crawl = $crawl; }

    /** The parked web searches beside the search's own type (web_beside_own_type): null when off. */
    private ?\App\Lib\Harvester\Discovery\WebBeside $webBeside = null;

    public function useWebBeside(?\App\Lib\Harvester\Discovery\WebBeside $beside): void { $this->webBeside = $beside; }

    /** Engine v2's action loop (Engine\EngineChoice): null runs v1's rounds. */
    private ?\App\Lib\Engine\Run\ActionLoop $actionLoop = null;
    /** @var ?\Closure(): float the pass's AI spend so far, for the action loop's costs */
    private ?\Closure $aiUsd = null;

    /**
     * Engine v2: its action loop chooses, runs and stops the pass's discovery in place of v1's rounds. What each step
     * does stays v1's (the discoverer, the page pipeline, detail reads, the gap fill and the pass end).
     *
     * @param \Closure(): float $aiUsd the pass's AI spend so far, in dollars
     */
    public function useActionLoop(?\App\Lib\Engine\Run\ActionLoop $loop, ?\Closure $aiUsd = null): void
    {
        $this->actionLoop = $loop;
        $this->aiUsd = $aiUsd;
    }

    /** Detail reads stop at the search's approval threshold: what the pass may spend before it. */
    public function approvalAllowance(?float $credits): void { $this->approvalAllowance = $credits; }

    /**
     * @param ?int $deadline Absolute unix time after which the cycle stops (campaign-wide
     *                       wall-clock guard). null = no time limit.
     * @param ?callable():int $now Clock injection point (tests); defaults to time().
     */
    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary
    {
        // The slow steps say they started while this pass runs (StepStarted), and nowhere once it is over.
        $before = StepStarted::use(null);
        try {
            return $this->runPass($plan, $job, $deadline, $now);
        } finally {
            StepStarted::use($before);
        }
    }

    private function runPass(Plan $plan, string $job, ?int $deadline, ?callable $now): RunSummary
    {
        $budget = $this->config->budget();

        // monitor (P3) not yet built — behaves as collect
        if ($this->config->rowMode() === 'monitor' && $this->activity !== null) {
            ($this->activity)([
                'phase'            => 'harvesting',
                'activity'         => 'monitor mode is not built yet, so this run collects new rows',
                'iteration'        => 0,
                'rows'             => 0,
                'target'           => (int) ($budget['target_rows'] ?? 0),
                'credits_total'    => 0,
                'credits_by_step'  => [],
                'coverage'         => [],
            ]);
        }

        $runId = $this->recorder->startRun($job, ['discovery_mode' => $plan->discoveryMode, 'steps' => $plan->steps]);
        // The AI provider's failures and the calls it answered so far: the pass counts its own (aiProvider()).
        $this->aiBefore = [\App\Lib\Harvester\Llm\AiProviderFailure::noted(), \App\Lib\Harvester\Llm\AiProviderFailure::served()];
        $this->discoverer->startPass();
        $drained = $this->drainedHosts();
        // Parked (web_beside_own_type, off until its canary passes): plain web search beside any own type, not only maps.
        $inputs = \App\Lib\Harvester\Discovery\DiscoveryComposer::fromConfig($this->config, $this->webBeside)
            ->compose($this->config, $plan, $this->exploration);
        // Drop url-inputs on already-drained hosts so they don't occupy (and plateau) no-op iterations.
        $inputs = array_values(array_filter($inputs, static fn($i) =>
            $i->kind !== 'url' || !in_array(parse_url($i->value, PHP_URL_HOST), $drained, true)));

        $tally = new PassTally($this->config->schema());
        $scheduler = CampaignScheduler::forBudget($budget, $this->meter, $tally, $deadline, $now, $this->haltProbe, $this->approvalAllowance);
        $events = new PassEvents($this->meter, $tally, $scheduler, (int) ($budget['target_rows'] ?? 0), $this->activity, $this->noticeSource);
        StepStarted::use(static function (string $words) use ($events): void { $events->started($words); });
        if ($this->webBeside?->active()) { $events->notice($this->webBeside->notice()); }
        $diagnostics = new SourceDiagnostics($events);
        $this->prepareDiscoverer($drained, $scheduler, $events, $diagnostics);
        // A row's own page a fill or detail read could not read: a document of a row with empty columns.
        $this->gapFiller?->onUnread(static fn(string $url) => $diagnostics->unread()->note($url, true));
        // A row's detail page a fill or detail read read is a detail page the pass read, for every tool that keys on those
        // (the parked crawl tool's sitemap trigger): the fill reads them after each round, outside any step.
        $crawl = $this->crawl;
        $this->gapFiller?->onDetailPage($crawl === null ? null : static fn(string $url) => $crawl->sawDetail(Cursor::hostOf($url), [$url]));
        // Whose the pages' values are: the sites' own contact details found this pass (and known
        // from earlier searches) are given to no entity, on listings and on detail pages alike.
        $siteContacts = new SiteContacts($this->hostKnowledge, static fn(string $m) => $events->notice($m));
        $this->gapFiller?->useSiteContacts($siteContacts);
        // A field rule the listings' breaker switches off is off for the pass's fills and detail reads too.
        $this->gapFiller?->useRuleBreaker($this->normalizer->breaker());
        $pipeline = new PagePipeline($this->config, $this->normalizer, $this->judge, $this->enricher, $this->sink,
            $this->steering ?? SteeringProfile::empty(), $this->escalationFields($plan), $scheduler, $tally, $events, $runId, $siteContacts);
        $this->leadBook = $this->leadsSeed !== null ? new \App\Lib\Harvester\Campaign\LeadBook($this->leadsSeed) : null;
        if (!Strictness::on('leads') || !$pipeline->useLeads($this->leadBook)) { $this->leadBook = null; }   // every entry a row: no own page to confirm a lead on
        // Entries past the candidate bound are held as the search's leads, also on a search that follows none.
        $this->heldBook = Strictness::on('leads') && $this->leadsSeed !== null ? ($this->leadBook ?? new \App\Lib\Harvester\Campaign\LeadBook($this->leadsSeed)) : null;
        $pipeline->holdOverBoundIn($this->heldBook);
        // The pass's fills and detail reads tell its tally of the rows they save: a thin row counts once its wanted columns were tried.
        $fills = $this->fillStore !== null ? new \App\Lib\Harvester\Campaign\TallyingFillStore($this->fillStore, $tally) : null;
        $fill = new GapFillRounds($this->gapFiller, $fills, $this->fillOnly === null,
            $this->gapFillShare * (int) $budget['max_credits'], $this->meter, $scheduler, $events, $tally);

        if ($this->fillOnly !== null) {
            return $this->fillOnlyPass($runId, $scheduler, $events, $diagnostics, $fill, $siteContacts);
        }

        // The search's frontier: the plan's inputs are its root cursors (a new plan version
        // adds and prunes them); the walk resumes where earlier passes left it. Sources the AI
        // provider's failures blocked open again (FrontierStore::loadForPass).
        $store = $this->frontierStore ?? FrontierStore::inMemory();
        $frontier = $store->loadForPass();
        $serpOpts = $this->serpOpts();
        // A place that is no place a web search can be made in (a group of countries, "worldwide"; parked: multi_country_reading):
        // where its searches run instead, said once a pass (Discovery\SerpPlace).
        if (($line = \App\Lib\Harvester\Discovery\SerpPlace::notice($serpOpts)) !== '') { $events->notice($line); }
        $policy = $this->toolPolicy;
        if ($policy !== null) {
            // Parked (tool_policy, off until its live check passes): the tools the knowledge base fits to this search join the plan's inputs.
            $inputs = $policy->plan($inputs);
            foreach ($policy->notices() as $n) { $events->notice($n); }
        }
        // Parked (web_beside_own_type): a web search beside a query that an earlier pass ran keeps its place, sized again or not.
        if ($this->webBeside !== null) { $inputs = $this->webBeside->keepRan($inputs, $frontier); }
        $roots = array_map(static fn(DiscoveryInput $in) => Cursor::forInput($in, $serpOpts, $policy?->added($in) ? Cursor::FROM_POLICY : Cursor::FROM_PLAN), $inputs);
        // Parked (data_apis): the plan's data API actions are its roots too (a new plan version that drops one prunes it; off, none).
        if ($this->dataApis !== null) { array_push($roots, ...$this->dataApis->roots()); }
        $frontier->syncRoots($roots);
        // A refresh session's first pass (the parked refresh_core): the walks that gave the search its rows are read again first,
        // to their end, so each row is seen again or found gone (Refresh\RefreshSessions); then the pass discovers as any does.
        if (\App\Lib\Harvester\Refresh\RefreshTape::active() !== null && $frontier->rolledOver) {
            $again = $frontier->reopenToRefresh($frontier->searchId);
            foreach ($again as $c) { \App\Lib\Harvester\Refresh\RefreshTape::family($c->id(), $c->value, $c->refreshLeft); }
            if ($again !== []) {
                $pages = array_sum(array_map(static fn(Cursor $c): int => $c->refreshLeft, $again));
                $events->notice('Refresh: reading again the ' . (count($again) === 1 ? 'source' : count($again) . ' sources') . ' its rows came from (' . $pages
                    . ($pages === 1 ? ' page' : ' pages') . ') before looking for more within the run\'s limits');
            }
        }
        // A host that showed placeholders in place of its values (Validators\MaskedValue: a lead site's teaser) is read last:
        // known from earlier searches (the host knowledge), or found to this pass, then noted for the next searches and said.
        if (\App\Lib\Harvester\Strictness::on('masked_value')) {
            foreach ($this->hostKnowledge?->maskingHosts(self::MASKED_HOST_DAYS * 86400) ?? [] as $h) { $frontier->lower($h, \App\Lib\Harvester\Validators\MaskedValue::LOWERED); }
            $knowledge = $this->hostKnowledge;
            $pipeline->onMaskedHost(static function (string $host, int $masked, int $rows) use ($frontier, $knowledge, $events): void {
                $frontier->lower($host, \App\Lib\Harvester\Validators\MaskedValue::LOWERED);
                $knowledge?->noteMaskedValues($host, $masked, $rows);
                $events->notice($host . ' hides its values behind placeholders (' . $masked . ' of ' . $rows . ' rows read there): it is read last for the rest of this run, and later searches read it last too.');
            });
        }
        $phase = $this->detailPhase($frontier);
        $reveal = $phase !== null && $this->reveal !== null
            ? new RevealReads($this->reveal, $phase, $this->fillStore, $this->hostKnowledge, $this->detail['learn_after'], $this->cachedCopies,
                static fn(string $m) => $events->notice($m))
            : null;
        $details = new DetailReads($phase, $this->detail, $this->gapFiller, $fills, $this->meter, $scheduler, $events, $reveal);
        $details->useEnrichmentYield(fn(string $host): array => $this->enricher->takeYield($host));
        $stepper = new CampaignStepper($this->discoverer, $frontier, $store, $pipeline, $details, $scheduler, $events, $this->meter,
            $serpOpts, $this->pagesPerRound, $this->queriesPerRound);
        $stepper->searchLeadsAs(trim((string) ($this->config->sources()['entity_type'] ?? '')));
        $stepper->useToolLedger($this->toolLedger);
        $stepper->useToolPolicy($policy);
        $stepper->useCrawl($this->crawl, $tally);
        $stepper->useDataApis($this->dataApis);
        $stepper->useSearchShare(\App\Lib\Harvester\Campaign\BudgetedSearchShare::parked($events->notice(...)));   // parked budgeted_frontier; off, queries_per_round
        // Parked (off until its live canary passes: app/Config/parked.json): the plan's typed searches take
        // turns with its web searches from each round's first search, instead of waiting behind all of them.
        if (\App\Lib\Harvester\Parked::on('typed_searches_first')) {
            $own = $this->config->sources()['serp_search_type'] ?? 'search';
            $stepper->typedFirst((string) (is_array($own) ? (reset($own) ?: 'search') : $own));
        }
        // What each search type's results resolved to (the entity's own page, a list, another kind):
        // learned in the rules store for the drafter and planner, and counted for the dataset.
        $this->resolved = [];
        $entity = trim((string) ($this->config->sources()['entity_type'] ?? ''));
        $this->discoverer->onResolved(function (string $type, string $host, string $outcome) use ($entity): void {
            $this->resolved[$type][$outcome] = ($this->resolved[$type][$outcome] ?? 0) + 1;
            $this->hostKnowledge?->rules()->noteSearchType($type, $host, $entity, $outcome);
        });
        $stepper->save();
        if ($details->start($frontier)) {
            $stepper->save();
        }
        // Parked (planner_crawl): the crawls the plan asks for start now, not once their host proved productive (none planned: no call).
        if ($this->crawl !== null && ($planned = $this->crawl->startPlanned($frontier, $scheduler, $events)) !== []) {
            foreach ($planned as $c) { $frontier->add($c); }
            $stepper->save();
        }

        $iterations = [];
        $columns = null;   // the column fill (parked column_fill), made with the action loop
        $exhausted = $this->exploration?->exhaustedSources ?? [];
        if ($this->actionLoop !== null) {
            // Engine v2: the action loop runs discovery; the pass end below is v1's. The row target counts only rows the pass
            // end keeps: a row of the pass a fill or a detail read saved is checked again on its values as saved (a date its
            // own page gives outside the requested range uncounts it), and a step's rows that fail the request's own checks
            // are worth nothing to their source.
            $this->normalizer->waitForUnknownRanges($this->actionLoop->unknownRangesWait());
            $tally->recheckSaved($this->normalizer->storedCounts(...));
            // Parked (column_fill): the rows' empty required columns filled on purpose from their own pages, ranked with the
            // other actions after each batch and once discovery is over (Engine\Fill\ColumnFill; off: null).
            $columns = \App\Lib\Engine\Fill\ColumnFill::forPass($this->gapFiller, $fills, $this->config->sources(), (float) ($budget['max_credits'] ?? 0),
                $this->meter, $scheduler, $events, $this->reveal, $details->drops() !== null ? \Closure::fromCallable($details->drops()) : null);
            $stop = $this->actionLoop->run(new \App\Lib\Engine\Run\LoopParts($frontier, $stepper, $scheduler, $tally, $events, $fill, $details,
                $this->meter, $this->aiUsd ?? static fn(): float => 0.0,
                fn(int $round): array => $this->recordRound($round, $tally, $runId, $budget),
                fn(): ?string => $this->noReadLeft($frontier, $stepper, $events), $fills, $this->normalizer->failsRequest(...), $columns));
            $iterations = $this->actionLoop->iterations();
        }
        while ($this->actionLoop === null && ($stop = $scheduler->stopBeforeRound()) === null) {
            $evaluated = false;
            if (($stop = $this->noReadLeft($frontier, $stepper, $events)) !== null) { break; }
            if (!$frontier->hasOpen($stepper->eligible(...))) {
                // Nothing left to read: the evaluator proposes new queries (once before a round).
                $evaluated = true;
                $stop = $this->proposeQueries($frontier, $tally, $scheduler, $events, $stepper->usedQueries(), $exhausted, $serpOpts);
                if ($stop !== null) { break; }
                $stepper->save();
            }

            $round = $scheduler->beginRound();
            $tally->beginRound();
            $frontier->beginRound();
            $pages = $this->runRound($scheduler, $stepper, $details);
            if ($policy !== null && $this->toolLedger !== null) {
                // A search type that gives more than web search gets more of the plan's searches (tool policy).
                foreach ($policy->afterRound($this->toolLedger, $serpOpts, $events) as $c) { $frontier->add($c); }
                $stepper->save();
            }
            if ($this->crawl !== null && !$scheduler->isHalted()) {
                // Parked (crawl_tool): a productive host's pages the plan's own tools do not reach, as a crawl job of their own.
                foreach ($this->crawl->afterRound($frontier, $tally, $scheduler, $events) as $c) { $frontier->add($c); }
                $stepper->save();
            }
            // After the round: one fill attempt for each stored row with empty fields (a column
            // added meanwhile included), within the same caps and the fill's own share.
            if (!$scheduler->isHalted()) { $fill->round(null, $scheduler->fillReads($pages), $details->drops()); }
            if ($this->crawl !== null && !$scheduler->isHalted()) {
                // Parked (crawl_tool): a host whose detail pages the fill read is weighed now, as a step on it is.
                foreach ($this->crawl->afterFill($frontier, $tally, $scheduler, $events) as $c) { $frontier->add($c); }
                $stepper->save();
            }

            $iterations[] = $this->recordRound($round, $tally, $runId, $budget);

            if (($stop = $this->noReadLeft($frontier, $stepper, $events)) !== null) { break; }
            // A source the AI provider failed this round is never dry (Discoverer::aiFailed): it says nothing of itself.
            $stop = $scheduler->stopAfterRound($pages, $evaluated, $frontier, $stepper->eligible(...), $this->discoverer->aiFailed(...));
            // Sources the spent AI budget left unread are no plateau (which ends the whole search): the pass goes on with what
            // it can still do without the AI, and ends for the budget alone (stop_when_no_read). So are sources the AI provider,
            // down for the pass (its breaker), left unread.
            if ($stop === 'unproductive_sources' && ($this->discoverer->cannotRead() || $this->discoverer->aiTripped())) { $stop = null; }
            if ($stop !== null) { break; }
        }
        // Discovery is over: one closing fill round for the rows the per-round limit didn't reach,
        // with no per-round read limit but within what is left of the fill's share and the pass's caps.
        if ($scheduler->closingFill($stop)) {
            $fill->round(null, null, $details->drops());
            // Parked (column_fill): the rows in hand completed with what is left of the column fill's closing share.
            $columns?->closing();
        }
        // The outages the pass's sources and rows' pages met count against them, unless the AI provider was down for the pass
        // (Discoverer, Enrich\TargetedReader).
        $ai = $this->aiProvider();
        if ($ai !== null) {
            $this->discoverer->settleAiFailures($ai['down']);
            $this->gapFiller?->settleAiFailures($ai['down']);
        }
        $stepper->closeUnresolved();
        if ($this->crawl !== null) {
            // A crawl job still running is cancelled (no billing runs on); its record stays for the next pass to read on.
            $this->crawl->finish($events);
            $stepper->save();
        }
        $this->sweepSharedValues($siteContacts);
        $this->sweepSharedPhones($siteContacts, $events);
        // What each host's fetched pages cost this pass, for estimates before a search measured its own.
        if ($this->hostKnowledge !== null && !$scheduler->isHalted()) {
            foreach ($details->hostSpend($diagnostics->freshPages()) as $h => [$credits, $pages]) {
                if ($h !== 'unknown') { $this->hostKnowledge->notePages((string) $h, (float) $credits, (int) $pages); }
            }
        }

        $empty = $this->reportEmptyHosts($diagnostics, $tally, $events);
        // The documents the pass could not read, in one plain line (a measure of what reading them would
        // add): reads that failed, and document links it found but never read (their host paused, say).
        foreach ($frontier->all() as $c) {
            if (!$c->isQuery() && $c->pagesRead === 0 && !\App\Lib\Harvester\Campaign\CrawlTool::isRoot($c) && !\App\Lib\Engine\DataApi\DataApiTool::isApi($c)) { $diagnostics->unread()->note($c->value); }
        }
        // A pass that read no page says why, in plain words (not "plateau").
        $zeroPages = array_sum($diagnostics->freshPages()) + $details->fetched() + $fill->pages() === 0 && $diagnostics->pagesWalked() === 0
            ? self::zeroPagesReason($this->discoverer->searchTally(), $stop, $tally->total()) : null;
        if ($zeroPages !== null) { $events->notice($zeroPages); }
        $unreadLine = $diagnostics->unread()->line();
        if ($unreadLine !== null) { $events->notice($unreadLine); }
        $events->flushNotices();   // whatever the HTTP layer said after the last call still reaches the run
        $this->recorder->finishRun($runId, $tally->total(), $this->meter->total(), $stop);

        $retrospective = [
            'stop_reason' => $stop,
            'total_rows' => $tally->total(),
            'coverage' => $tally->coverage(),
            'sources' => $tally->sourceList(),
            // last_errors: host => {stage, error} — the most recent provider error per host
            // (SERP failures under 'serp'), so a failing source is explained, not silent.
            // skipped: hosts the site guides mark blocked or login-walled — never read.
            // not_found (when any): hosts that answered that an address the pass searched does not exist: found nothing, not blocked.
            'source_diagnostics' => ['blocked' => $empty['blocked'], 'thin' => $empty['thin'], 'last_errors' => $diagnostics->lastErrors(),
                'skipped' => array_values(array_unique(array_merge($this->discoverer->skippedHosts(), $this->enricher->skippedHosts())))]
                + ($diagnostics->notFound() !== [] ? ['not_found' => $diagnostics->notFound()] : [])
                // attribution (when any): per host, the contact details it shows as its own and the
                // values and entries not kept as no entity's own (Attribution reasons).
                + ($siteContacts->summary() !== [] ? ['attribution' => $siteContacts->summary()] : []),
            // Seed productivity for the plateau-tolerance halt, so the UI can explain it.
            // planned: the cursors the last checked round read; dry: those that added nothing.
            'seed_productivity' => $scheduler->seedProductivity(),
            'tried_queries' => $stepper->usedQueries(),
            'languages' => $this->config->sources()['languages'] ?? [],
            // Pages fetched and read this pass (listings, detail pages and fills; no saved copies,
            // no failed reads): the estimates' credits per page.
            'pages' => array_sum($diagnostics->freshPages()) + $details->fetched() + $fill->pages(),
            'fill' => $fill->summary(),
            // Detail pages read in discovery (saved copies included) and fetched, and what they filled.
            'detail' => $details->summary(),
        ];
        // The reads the AI provider could not serve this pass beside the AI calls it answered: a pass it failed more than it
        // served, with nothing to show, is no pass without progress (Pass\PassFinalizer).
        if ($ai !== null) { $retrospective['ai_provider'] = $ai; }
        // type => documents seen but not read, and how many were pages of rows with empty wanted columns
        if ($diagnostics->unread()->summary() !== []) { $retrospective['unread_documents'] = $diagnostics->unread()->summary(); }
        if ($zeroPages !== null) { $retrospective['zero_pages'] = $zeroPages; }
        if ($this->resolved !== []) { $retrospective['search_types'] = $this->resolved; }
        // Engine v2: which rule stopped the pass and what each family of actions cost and kept.
        // Parked (data_apis): with it, what each data API gave this pass (calls, records, candidates, rows kept, failures).
        if ($this->actionLoop !== null) {
            $retrospective['v2'] = $this->actionLoop->trace() + ($this->dataApis !== null && $this->dataApis->trace() !== [] ? ['data_apis' => $this->dataApis->trace()] : [])
                + ($columns !== null ? ['column_fill' => $columns->trace()] : []);
        }
        // The pass's accounting by tool, and the tool policy's decisions when it is on: the pass's tool trace (Knowledge\ToolTrace).
        if ($this->toolLedger !== null) {
            $retrospective['tools'] = $this->toolLedger->summary((float) $this->meter->total()) + ($policy !== null ? ['policy' => $policy->trace()] : [])
                + ($this->crawl?->active() ? ['crawl' => $this->crawl->trace()] : [])
                + ($this->webBeside?->active() ? ['web_beside' => $this->webBeside->trace()] : []);
        }
        // The leads (entries only named) not yet confirmed, and what the pass did with them.
        if ($this->leadBook === null && $this->heldBook !== null && $this->heldBook->counts()['new'] > 0) {
            // A search that follows no leads: the entries the candidate bound held are its leads.
            $retrospective['leads'] = ['items' => $this->heldBook->items(), 'counts' => $this->heldBook->counts()];
        }
        if ($this->leadBook !== null) {
            $retrospective['leads'] = ['items' => $this->leadBook->items(), 'counts' => $this->leadBook->counts()];
            $c = $this->leadBook->counts();
            $left = (int) floor((int) $budget['max_credits'] - $this->meter->total());
            if ($stop === 'deadline' && $c['open'] > 0 && (int) $budget['max_credits'] > 0 && $left > 0) {
                // The time ran out before the credits did, with leads open: said plainly, never a finished look (CS35).
                $retrospective['out_of_time'] = ['leads' => $c['open'], 'credits_left' => $left];
                $events->notice(self::outOfTime($c['open'], $left) . ' (entries a page only names: ' . $c['new'] . ' new, ' . $c['promoted'] . ' confirmed this pass)');
            } elseif ($c['new'] + $c['promoted'] > 0) {
                $events->notice($c['open'] . ' leads not yet confirmed (entries a page only names): ' . $c['new'] . ' new, ' . $c['promoted'] . ' confirmed this pass');
            }
        }
        // The credits the pass's data API calls cost (the meter's data_api:<id> instances, at the edition's price: hosted,
        // credits with the premium, debited apart from the pages Ujeebu bills itself; self-hosted every shipped API is free).
        $dataApiCredits = 0;
        foreach ($this->meter->byInstance() as $instance => $spent) {
            if (str_starts_with((string) $instance, 'data_api:')) { $dataApiCredits += (int) $spent['credits']; }
        }
        if ($dataApiCredits > 0) { $retrospective['data_api_credits'] = $dataApiCredits; }
        // Field rules the pass switched off for rejecting almost every value (Validators\RuleBreaker).
        if ($this->normalizer->breaker()->off() !== []) { $retrospective['rules_off'] = $this->normalizer->breaker()->off(); }
        // What became of the pass's rows past the gate: stored, or why not (Campaign\RowFates), counted per cause.
        if (($fates = $pipeline->fates()->summary()) !== []) { $retrospective['row_fates'] = $fates; }
        return new RunSummary($runId, $tally->total(), $this->meter->total(), $stop, $iterations, $tally->coverage(), $retrospective);
    }

    /**
     * A round (v2: a batch) as the pass records it: its stats, the recorder's iteration and the progress reporter.
     *
     * @param array<string, mixed> $budget
     * @return array<string, mixed>
     */
    private function recordRound(int $round, PassTally $tally, int $runId, array $budget): array
    {
        $creditsIter = $this->meter->iterationDelta();
        $stats = [
            'iteration' => $round, 'new_rows' => $tally->roundNew(), 'total_rows' => $tally->total(),
            'credits_iter' => $creditsIter, 'credits_cumulative' => $this->meter->total(),
            'remaining' => $this->meter->remaining((int) $budget['max_credits']),
            'by_step' => $this->meter->byStep(),
            'coverage' => $tally->coverage(),
        ];
        $this->recorder->recordIteration($runId, $round, $tally->roundNew(), $tally->total(), $creditsIter, $this->meter->total());
        if ($this->reporter) { ($this->reporter)($stats); }
        return $stats;
    }

    /** A pass that ran out of time with leads open and credits left, in plain words. */
    public static function outOfTime(int $leads, int $creditsLeft): string
    {
        return 'Ran out of time with ' . $leads . ' ' . ($leads === 1 ? 'lead' : 'leads') . ' unconfirmed and ' . $creditsLeft . ' credits unspent; another pass continues '
            . ($leads === 1 ? 'it' : 'them');
    }

    /**
     * The pass's end: contact values one host gave to several stored entities are judged again on
     * the saved copies of their pages (Attribution\SharedValues): flagged shared where each
     * entity's own block shows them, else no longer the entity's. Needs the stored rows and the
     * saved pages.
     */
    private function sweepSharedValues(SiteContacts $siteContacts): void
    {
        if ($this->fillStore === null || $this->cachedCopies === null) { return; }
        $schema = $this->fillStore->schema();
        $by = [];
        foreach ((new SharedValues($schema, $this->cachedCopies))->changes($this->fillStore->allRows()) as $c) { $by[$c['row']][] = $c; }
        $types = SchemaFields::types($schema);
        foreach ($by as $rowId => $changes) {
            $saved = $this->fillStore->update((string) $rowId, static fn(DatasetRow $r): ?DatasetRow => SharedValues::apply($r, $changes, $types));
            if ($saved === null) { continue; }
            foreach ($changes as $c) {
                if ($c['action'] === 'drop') {
                    $siteContacts->noteDropped($c['host'], $c['reason']);
                    if ($c['reason'] === Attribution::SITE_CONTACT) { $siteContacts->noteSiteContact($c['host'], $types[$c['field']] ?? '', $c['value']); }
                } else {
                    $siteContacts->noteShared($c['host']);
                }
            }
        }
    }

    /**
     * The pass's end, after the shared values: the stored rows' phones are cleaned (Attribution\SharedPhones::sweep): a
     * phone that is no valid number, and one the search gave several distinct entities, leave every row but a kept one,
     * and each host that gave a shared one holds it as its own contact (this pass's source diagnostics, the host
     * knowledge for later searches). Said once per number. Needs only the stored rows.
     */
    private function sweepSharedPhones(SiteContacts $siteContacts, PassEvents $events): void
    {
        if ($this->fillStore === null) { return; }
        $src = $this->config->sources();
        // The search's own words for what a row is (its entity terms and type) tell no entity apart.
        $terms = array_values(array_filter(array_map(static fn($t): string => is_scalar($t) ? (string) $t : '', [...(array) ($src['entity_terms'] ?? []), $src['entity_type'] ?? ''])));
        $swept = SharedPhones::sweep($this->fillStore, $src['serp_location'] ?? null, $siteContacts,
            \App\Lib\Harvester\Service\RunQueries::loadConfig()->entityGenericTokens(), $terms);
        foreach ($swept['taken'] as $phone => $t) {
            $hosts = array_keys($t['hosts'] ?? []);
            sort($hosts);
            $rows = count($t['rows']);
            $events->notice('The number ' . $phone . ' was given to ' . $t['entities'] . ' different entries'
                . ($hosts !== [] ? ' (' . implode(', ', array_slice($hosts, 0, 3)) . (count($hosts) > 3 ? ' and ' . (count($hosts) - 3) . ' more' : '') . ')' : '')
                . ': it belongs to none of them, so it was taken out of ' . $rows . ($rows === 1 ? ' row' : ' rows'));
        }
        if ($swept['invalid'] > 0) {
            $events->notice($swept['invalid'] . ($swept['invalid'] === 1 ? ' stored phone is' : ' stored phones are') . ' no valid number and ' . ($swept['invalid'] === 1 ? 'was' : 'were') . ' taken out of ' . ($swept['invalid'] === 1 ? 'its row' : 'their rows'));
        }
    }

    /**
     * The discoverer for this pass: drained domains it never re-extracts (no paying to re-walk
     * directories already drained), single-page capture when the job opts in, the dataset's
     * fields, the job's excluded hosts, the pass's stop signal (so one deep pagination can't blow
     * past the cap or the deadline before the round re-checks), and where its errors, notices and
     * pages are reported.
     *
     * @param list<string> $drained
     */
    private function prepareDiscoverer(array $drained, CampaignScheduler $scheduler, PassEvents $events, SourceDiagnostics $diagnostics): void
    {
        $this->discoverer->skipHosts($drained);
        $this->discoverer->captureSinglePages((bool) ($this->config->sources()['single_record'] ?? false));
        $this->discoverer->useSchema($this->config->schema());
        $src = $this->config->sources();
        $this->discoverer->screenResultsBy($this->config->objective(), array_values(array_filter((array) ($src['terms'] ?? []), 'is_array')),
            array_values(array_map('strval', (array) ($src['languages'] ?? []))), (string) ($src['request_language'] ?? ''));
        // Hosts that gave this dataset rows before are never screened out by their results' titles.
        $this->discoverer->trustHosts(array_values(array_map(static fn(array $h): string => (string) $h['host'], array_filter(
            \App\Lib\Harvester\Frontier\Frontier::hostTotals($this->frontierStore?->raw() ?? []), static fn(array $h): bool => $h['host'] !== '' && $h['new'] + $h['merged'] > 0))));
        $this->discoverer->useEntityType((string) ($this->config->sources()['entity_type'] ?? ''), (array) ($this->config->sources()['entity_terms'] ?? []));
        // The rows are users or buyers of the request's subject (buyer_sources, parked): the sellers' customer pages are searched,
        // and each row's evidence, the page's words naming it one, is read with it. Null (off): every read as before.
        $this->discoverer->useRelationEvidence(\App\Lib\Harvester\Discovery\BuyerSources::relation($src));
        // A page in another language than the search's is read in the search's language when it has its own version in it.
        $this->discoverer->useLanguages(\App\Lib\Harvester\Read\PageLanguage::ofSearch($src));
        // A site search for one entity (a company's board) runs only with a name the request states.
        $this->discoverer->siteSearchesFor($this->config->objective(), \App\Lib\Harvester\Discovery\SiteSearchEntities::topicWords($src));
        $ranges = \App\Lib\Harvester\Validators\RequestRanges::of($this->config->objective(), $this->config->schema(), (array) ($src['constraints'] ?? []));
        $this->discoverer->useRanges(array_map('strval', array_keys($ranges)), \App\Lib\Harvester\Validators\RequestRanges::yearFields($ranges, $this->config->schema()));
        $this->discoverer->excludeHosts((array) ($this->config->sources()['exclude_hosts'] ?? []));
        $this->discoverer->allowHostsNamedIn($this->config->objective() . ' ' . (string) ($this->config->sources()['entity_type'] ?? ''));
        $this->discoverer->stopWhen($scheduler->discoveryStop(...));
        // Past the lead reserve (of the credits or of the time), a step reads one page: a lead's follow-up never waits for a long walk (CS35).
        $this->discoverer->pageStopWhen(static fn(\App\Lib\Harvester\Frontier\Cursor $c): bool => !$c->isLeadFollowUp() && $scheduler->inLeadReserve());
        $this->discoverer->onError($diagnostics->error(...));
        // Non-error discovery events (a repeated page, the HTML fallback, a proxy step-up) and
        // hosts enrichment skips as blocked: `notice` events, shown in plain words.
        $this->discoverer->onNotice($events->noticeEvent(...));
        $this->enricher->onNotice($events->noticeEvent(...));
        $this->discoverer->onProgress($diagnostics->page(...));
    }

    /** A fill-only pass: the rows' own pages for the new fields, no discovery, frontier untouched. */
    private function fillOnlyPass(int $runId, CampaignScheduler $scheduler, PassEvents $events, SourceDiagnostics $diagnostics, GapFillRounds $fill, SiteContacts $siteContacts): RunSummary
    {
        $scheduler->beginRound();
        $phase = $this->detailPhase(($this->frontierStore ?? FrontierStore::inMemory())->load());   // read only: its drops
        $events->emit('filling ' . implode(', ', $this->fillOnly) . ' for the existing rows');
        $fill->round($this->fillOnly, null, $phase?->drops());
        $this->sweepSharedValues($siteContacts);
        $this->sweepSharedPhones($siteContacts, $events);
        $stop = $scheduler->fillOnlyStop();
        $creditsIter = $this->meter->iterationDelta();
        $this->recorder->recordIteration($runId, 1, 0, 0, $creditsIter, $this->meter->total());
        $events->flushNotices();
        $this->recorder->finishRun($runId, 0, $this->meter->total(), $stop);
        return new RunSummary($runId, 0, $this->meter->total(), $stop, [], [], [
            'stop_reason' => $stop, 'total_rows' => 0, 'coverage' => [], 'sources' => [],
            'source_diagnostics' => ['blocked' => [], 'thin' => [], 'last_errors' => $diagnostics->lastErrors(), 'skipped' => []]
                + ($siteContacts->summary() !== [] ? ['attribution' => $siteContacts->summary()] : []),
            'seed_productivity' => ['planned' => 0, 'dry' => 0, 'tolerance_pct' => $scheduler->tolerancePct(), 'dry_seeds' => []],
            'tried_queries' => [], 'languages' => $this->config->sources()['languages'] ?? [],
            'pages' => $fill->pages(), 'fill' => $fill->summary(),
        ] + (($ai = $this->aiProvider()) !== null ? ['ai_provider' => $ai] : []));   // an outage: the run says so, never "Finished" (PassFinalizer)
    }

    /**
     * Nothing is left to read: the evaluator proposes new queries. On a maps job a follow-up
     * query runs on maps AND the web, like the planned ones.
     *
     * @return ?string the stop reason (no_moves) when it proposes nothing new or fails
     */
    private function proposeQueries(Frontier $frontier, PassTally $tally, CampaignScheduler $scheduler, PassEvents $events,
        array $usedQueries, array $exhausted, array $serpOpts): ?string
    {
        $events->emit('evaluating: proposing next queries');
        try {
            $ev = $this->evaluator->evaluate(
                $this->config->objective(),
                ['total_rows' => $tally->total(), 'iteration' => $scheduler->round(), 'coverage' => $tally->coverage()],
                ['used_queries' => $usedQueries, 'exhausted_sources' => $exhausted, 'sources_so_far' => array_keys($tally->sources())],
            );
        } catch (\Throwable $e) {
            return 'no_moves';   // a flaky evaluator response ends the run cleanly, not with a crash
        }
        if ($ev->diminishingReturns || $ev->nextQueries === []) { return 'no_moves'; }
        $added = 0;
        // A batch of follow-up queries is sized like the plan's (WebBeside, parked): its first query's web search first.
        foreach (array_values($ev->nextQueries) as $i => $q) {
            foreach (SerpQueriesStrategy::alongsideMaps($this->config, new DiscoveryInput('query', $q), $this->webBeside, $i) as $in) {
                if ($frontier->add(Cursor::forInput($in, $serpOpts, Cursor::FROM_EVALUATOR))) { $added++; }
            }
        }
        return $added === 0 ? 'no_moves' : null;
    }

    /**
     * One round: the detail hosts' backlogs first, then the frontier's steps until none is left
     * (search links answered late join it on the way) or the scheduler stops the round.
     *
     * @return int pages the round read (listing and detail pages)
     */
    /**
     * The parked change stop_when_no_read: the pass's AI budget is spent and nothing it can still do without it is left
     * (no row search, no page with a recipe): it ends here (no_moves), said in the Log, its web searches left for the next
     * pass, instead of buying searches whose results it cannot read. Null while it can still read, or the change is off.
     */
    private function noReadLeft(\App\Lib\Harvester\Frontier\Frontier $frontier, CampaignStepper $stepper, PassEvents $events): ?string
    {
        if (!$this->discoverer->cannotRead() || $frontier->hasOpen($stepper->eligible(...))) { return null; }
        $left = count(array_filter($frontier->all(), static fn(\App\Lib\Harvester\Frontier\Cursor $c): bool => $c->kind === \App\Lib\Harvester\Frontier\Cursor::SERP_QUERY && $c->isOpen()));
        $events->notice('This pass\'s AI budget is spent, so pages without a recipe can no longer be read: '
            . ($left > 0 ? $left . ' web ' . ($left === 1 ? 'search left waits' : 'searches left wait') . ' for the next pass, and ' : '')
            . 'this pass ends here');
        return 'no_moves';
    }

    private function runRound(CampaignScheduler $scheduler, CampaignStepper $stepper, DetailReads $details): int
    {
        $pages = 0;
        foreach ($details->backlogHosts() as $h) {
            if ($scheduler->stopNow()) { break; }
            $pages += $stepper->backlog($h)->pages;
        }
        while (!$scheduler->stopNow()) {
            $next = $stepper->next();
            if ($next === null) {
                if (!$stepper->hasUnresolved() || $stepper->resolveLinks($scheduler->stopNow(...))->joined === 0) { break; }
                $stepper->save();
                continue;
            }
            $pages += $stepper->step($next[0], $next[1])->pages;
        }
        return $pages;
    }

    /**
     * Source diagnostics: hosts fetched but giving nothing are surfaced in the run log (and fed
     * to the reviewer) instead of staying silent.
     *
     * @return array{blocked: list<string>, thin: list<string>}
     */
    private function reportEmptyHosts(SourceDiagnostics $diagnostics, PassTally $tally, PassEvents $events): array
    {
        $empty = $diagnostics->emptyHosts($tally->sources());
        if ($empty['blocked'] !== [] || $empty['thin'] !== []) {
            $parts = [];
            if ($empty['blocked'] !== []) { $parts[] = count($empty['blocked']) . ' blocked/empty (likely anti-bot): ' . implode(', ', array_slice($empty['blocked'], 0, 8)); }
            if ($empty['thin'] !== [])    { $parts[] = count($empty['thin']) . ' had candidates but 0 rows: ' . implode(', ', array_slice($empty['thin'], 0, 8)); }
            $events->emit('source diagnostics: ' . implode('; ', $parts));
        }
        return $empty;
    }

    /** The search's detail phase over $frontier (null: detail reads off, or nothing to read them with). */
    private function detailPhase(Frontier $frontier): ?DetailPhase
    {
        if ($this->detail === null || $this->gapFiller === null || $this->fillStore === null) {
            return null;
        }
        return new DetailPhase($this->config->schema(), $frontier, $this->hostKnowledge, $this->detail['learn_after'], $this->detail['missing_share'], $this->cachedCopies);
    }

    /**
     * Why a pass read no page, from what its searches gave (Discoverer::searchTally); null when it
     * ran no search either, and when reading none did not matter: it met its row target (from the
     * searches' own records, a Maps place's, a data API's). A pass that stored rows from those
     * records short of its target says what its read for more found, never that nothing was readable.
     *
     * @param array{searches: int, results: int, listings: int, not_sources: int, off_limits: int} $t
     * @param int $rows the rows the pass stored
     */
    public static function zeroPagesReason(array $t, string $stop, int $rows = 0): ?string
    {
        $n = $t['searches'];
        if ($n === 0 || $stop === 'target_rows') { return null; }
        $searches = $n === 1 ? 'the search' : "the {$n} searches";
        if ($t['results'] === 0) {
            return $n === 1 ? 'The search returned no result to read' : 'None of ' . $searches . ' returned a result to read';
        }
        if ($t['listings'] === 0) {
            $parts = [];
            if ($t['not_sources'] > 0) { $parts[] = $t['not_sources'] . ' are on sites never read as sources (social and video platforms)'; }
            if ($t['off_limits'] > 0) { $parts[] = $t['off_limits'] . ' are on sites blocked for scraping'; }
            $rest = $t['results'] - $t['not_sources'] - $t['off_limits'];
            if ($rest > 0) { $parts[] = $rest . ' were already read or left out as sources that gave nothing'; }
            $results = $t['results'] . ' ' . ($t['results'] === 1 ? 'result' : 'results');
            // Its rows came from the searches' own records: the pages it tried to read for more are what it skipped.
            if ($rows > 0) { return 'No page was read for more rows: of the ' . $results . ' ' . $searches . ' returned, ' . implode('; ', $parts); }
            return ucfirst($searches) . ' returned ' . $results . ', none of them readable: ' . implode('; ', $parts);
        }
        return ucfirst($searches) . ' found ' . $t['listings'] . ' ' . ($t['listings'] === 1 ? 'page' : 'pages') . " to read, but the pass stopped ({$stop}) before reading any";
    }

    /** SERP geo/language/type from the job sources (so results are local, not US/English). @return array<string,string|list<string>> */
    private function serpOpts(): array
    {
        $s = $this->config->sources();
        $opts = [];
        if (!empty($s['serp_lang'])) {
            $opts['lang'] = (string) (is_array($s['serp_lang']) ? reset($s['serp_lang']) : $s['serp_lang']);   // a list: its first language
        }
        // A search over several places (a list) is searched in each of them (Discoverer::searchStep).
        $places = array_values(array_unique(array_filter(array_map(static fn($p): string => is_scalar($p) ? trim((string) $p) : '', (array) ($s['serp_location'] ?? [])), 'strlen')));
        if (count($places) === 1) {
            $opts['location'] = $places[0];
        } elseif ($places !== []) {
            $opts['locations'] = $places;
        }
        if (!empty($s['serp_search_type'])) {
            $opts['search_type'] = (string) (is_array($s['serp_search_type']) ? reset($s['serp_search_type']) : $s['serp_search_type']);
        }
        return $opts;
    }

    /**
     * Drained domains never to re-extract: the job's static `sources.drained_hosts` (deterministic,
     * survives the LLM analyst dropping a domain) UNION hostname-shaped `exhausted_sources` entries.
     *
     * @return list<string>
     */
    private function drainedHosts(): array
    {
        $static = array_map('strval', (array) ($this->config->sources()['drained_hosts'] ?? []));
        $fromExploration = array_filter(
            $this->exploration?->exhaustedSources ?? [],
            static fn($s) => is_string($s) && preg_match('/^[a-z0-9.\-]+\.[a-z]{2,}$/i', $s),
        );
        return array_values(array_unique(array_merge($static, $fromExploration)));
    }

    /**
     * Fields whose absence triggers escalation — driven by the plan's escalation_ladder
     * ("missing:<field>" rules); falls back to required/high-priority fields.
     *
     * Contact fields are identified by role === 'contact' in the schema, not by English
     * names, so the harvester works for any locale's schema.
     *
     * @return list<string>
     */
    private function escalationFields(Plan $plan): array
    {
        $fields = [];
        foreach ($plan->escalationLadder as $rule) {
            if (preg_match('/missing:([A-Za-z0-9_]+)/', (string) ($rule['when'] ?? ''), $m)) {
                $fields[] = $m[1];
            }
        }
        // Always chase contact-role fields that are in the schema (coverage fix).
        foreach ($this->config->schema() as $f) {
            if ($f->role === 'contact') {
                $fields[] = $f->name;
            }
        }
        if ($fields === []) {
            foreach ($this->config->schema() as $f) {
                if ($f->required || $f->priority === 'high') {
                    $fields[] = $f->name;
                }
            }
        }
        return array_values(array_unique($fields));
    }
}
