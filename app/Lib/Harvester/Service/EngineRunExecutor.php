<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Read\PageCountry;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Lib\Harvester\Domain\{Dataset, TimeLimit};
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\FrontierStore;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\HarvesterFactory;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\EscalatingScrapeProvider;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Provider\ProviderResolver;
use App\Lib\Harvester\Provider\{FallbackPageSource, FallbackScrapeProvider, ScriptedScrape};
use App\Lib\Harvester\Reveal\{PremiumRelay, RevealDiscovery, RevealDrivers, RevealPageReader, RevealSetup, RevealVocabulary};
use App\Lib\Harvester\Repository\SteeringProfileRepository;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\Service\Engine\ActivityBridge;
use App\Lib\Harvester\Service\Engine\CallbackRowSink;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\SingleRecordExtractor;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\ArrayRunRecorder;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Store\RowSink;
use App\Lib\Harvester\Http\{RetryingTransport, TransportFactory};
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Validators\ValidatorRegistry;

/**
 * Bridges RunExecutor to CampaignOrchestrator.
 *
 * The default buildOrchestrator() wires the real engine (mirrors run_job.php).
 * Tests subclass and override buildOrchestrator() to return a lightweight fake
 * (CampaignOrchestrator is final so we use OrchestratorRunner as the seam type).
 */
class EngineRunExecutor implements RunExecutor, ReportsLlmSpend, MetersPassAi
{
    /** Set by buildOrchestrator() so execute() can price the run's LLM usage after. */
    private ?LlmMeter $lastLlm = null;

    /** @var ?array{0: CostMeter, 1: \App\Lib\Harvester\Provider\ProviderCatalog} the last pass's provider meter and catalog (providerUsage) */
    private ?array $passCosts = null;

    /**
     * The last pass's calls to each page and search provider billed in dollars (a provider of its own credits or of its calls:
     * Serper, SerpApi, ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Bright Data; the built-in fetcher at no cost), and their
     * dollars at the plan's rates, by connection; Ujeebu's are its credits, said apart, and a data API's are its own.
     *
     * @return array<string, array{requests: int, usd: float}>
     */
    private function providerUsage(): array
    {
        if ($this->passCosts === null) { return []; }
        [$meter, $catalog] = $this->passCosts;
        $requests = $meter->requests();
        $out = [];
        foreach ($meter->byInstance() as $instance => $spent) {
            $instance = (string) $instance;
            if ((int) ($requests[$instance] ?? 0) === 0 || !$catalog->has($instance) || $catalog->instance($instance)->type === 'ujeebu') { continue; }
            $out[$instance] = ['requests' => (int) $requests[$instance], 'usd' => round((float) $spent['usd'], 6)];
        }
        return $out;
    }
    /** The pass's learned recipes (null: off), for what they did (execute()'s `recipes`). */
    private ?\App\Lib\Harvester\Read\LayoutRecipes $passRecipes = null;

    /** The search the pass being built belongs to (its recorded start state names it). */
    private ?string $passSearchId = null;

    /** The plan the pass being built runs ({id, body}): its recorded start state keeps it as it was then. */
    private ?array $passPlan = null;

    /** The search's ask of its data as the pass starts (its use, its schedule): the data APIs' terms are read against it (data_api_terms). */
    private ?\App\Lib\Engine\DataApi\DataUse $passDataUse = null;

    /**
     * The pass's account rate, read once a pass and only when something needs it (hosted: the rate its credit limit holds its AI
     * at, else the account's read then; self-hosted none): a paid data API's credits, a step's AI weight and a sample's AI in
     * credits are at the customer's own plan price.
     */
    private ?\App\Lib\Harvester\Money\AccountRate $passRate = null;

    /** The workspace of the dataset this pass runs for (the training log is kept per workspace). */
    private ?string $passWorkspace = null;

    /** Where the next execute() keeps its search's frontier (null: in memory, for runs outside a search). */
    private ?FrontierStore $frontierStore = null;
    /** @var list<array<string,mixed>> the item's qualifier columns this pass added to the schema */
    private array $itemColumns = [];
    /** @var ?array{name: string, qualifiers: array<string,string>} the item the pass took from the plan, the dataset naming none */
    private ?array $planItem = null;

    /** The frontier store for the next execute() (RunService sets it per pass). */
    /** The engine running this pass (Engine\EngineChoice): v1's rounds, or v2's action loop. */
    private string $passEngine = \App\Lib\Engine\EngineChoice::V1;
    /** How a v2 pass gets its action loop and remembers what it did (null: a bare one, no memory, no reconsideration). */
    private ?\App\Lib\Engine\Run\V2Pass $v2 = null;

    public function useV2(?\App\Lib\Engine\Run\V2Pass $v2): void { $this->v2 = $v2; }

    /** Where a v2 pass's reconsideration keeps its suggestions as cards for the person (the parked reconsider_cards; null: none). */
    private ?\App\Lib\Engine\Run\Suggestions $suggestions = null;

    public function useSuggestions(?\App\Lib\Engine\Run\Suggestions $suggestions): void { $this->suggestions = $suggestions; }

    /** The run the next execute() is (RunService sets it per pass): its planning log lines name it (null: none). */
    private ?string $passRunId = null;

    public function usePassRun(?string $runId): void { $this->passRunId = $runId; }

    /** @var ?array<string, mixed> engine v2's source memory as this pass read it (null: none, or a v1 pass) */
    private ?array $passV2Memory = null;

    /** @var ?list<array<string, mixed>> the reconsideration's cards on the search as this pass starts (null: none) */
    private ?array $passSuggestions = null;

    public function useFrontierStore(?FrontierStore $store): void
    {
        $this->frontierStore = $store;
    }

    /** The stored rows the next execute()'s gap fill works on (null: no gap fill). */
    private ?FillStore $fillStore = null;
    /** @var list<string>|null the next execute() is a fill-only pass for these fields */
    private ?array $fillOnly = null;

    /** The gap fill's rows and, for a fill-only pass, its fields (RunService sets them per pass). */
    public function useFillStore(?FillStore $store, ?array $fillOnly = null): void
    {
        $this->fillStore = $store;
        $this->fillOnly = $fillOnly;
    }

    /** The search's saved pages the next execute() reads through (null: every page is fetched). */
    private ?PageCache $pageCache = null;

    public function usePageCache(?PageCache $cache): void
    {
        $this->pageCache = $cache;
    }

    /** Credits the month's cap leaves for the next execute() (null: no monthly cap). */
    private ?int $monthlyAllowance = null;

    /** What the dataset's monthly credit cap leaves this month (RunService sets it per pass; null: no cap). */
    public function useMonthlyAllowance(?int $credits): void
    {
        $this->monthlyAllowance = $credits === null ? null : max(0, $credits);
    }

    /** Hosted: the account's rate the next execute()'s credit cap holds its AI at, and what the run's credit limit leaves it (null: pages alone). */
    private ?\App\Lib\Harvester\Money\CreditRate $runAiRate = null;
    private ?float $runCreditsLeft = null;

    /**
     * Hosted, a search's credit limit counts its AI with its pages (Spend\LimitCredits, RunService sets it per pass): the next
     * execute()'s credit cap is at most what the run's limit leaves ($leftCredits: the limit less what the run spent, pages and
     * AI), and holds the pass's AI with its pages, in credits at $rate (shareCreditCap). Null: the cap holds pages alone.
     */
    public function useRunCreditLimit(?\App\Lib\Harvester\Money\CreditRate $rate, ?float $leftCredits): void
    {
        $this->runAiRate = $rate;
        $this->runCreditsLeft = $rate !== null && $leftCredits !== null ? $leftCredits : null;
    }

    /**
     * $budget with its credit cap at most what the run's credit limit leaves ($leftCredits, at least 1: a run whose limit is
     * spent starts no pass, SearchLoop); as it is with null.
     * @param array<string, mixed> $budget @return array<string, mixed>
     */
    public static function withinRunLimit(array $budget, ?float $leftCredits): array
    {
        if ($leftCredits === null) { return $budget; }
        $left = max(1, (int) floor($leftCredits));
        $own = (int) ($budget['max_credits'] ?? 0);
        $budget['max_credits'] = $own > 0 ? min($own, $left) : $left;
        return $budget;
    }

    /**
     * The pass's credit cap ($cap) holds its AI too, in credits at $rate: what its AI spent, what its calls out hold and the room it
     * keeps for its end (pass_end_room: at most PASS_END_ROOM_SHARE of the cap) are spent from it like page credits
     * (CostMeter::countAi), and every AI call's worst must fit what pages and AI leave before it is made (LlmMeter::hold). A call
     * no dearer than a page reading call that does not fit ends the pass on its cap; a dearer one (a reconsideration) is only not made.
     */
    public static function shareCreditCap(CostMeter $meter, LlmMeter $llm, \App\Lib\Harvester\Money\CreditRate $rate, int $cap, float $readingCallUsd): void
    {
        $endRoom = static fn(): int => min($rate->credits($llm->reserved()), (int) floor(self::PASS_END_ROOM_SHARE * max(0, $cap)));
        $meter->countAi(static fn(float $usd): int => $rate->credits($llm->usdSpent() + $llm->heldUsd() + max(0.0, $usd)) + $endRoom());
        $llm->shareCreditCap(static fn(float $worstUsd, bool $endsPass): bool => $meter->aiFits($worstUsd, $endsPass));
        $llm->endsBelow($readingCallUsd);
    }

    /**
     * Whether a pass's credit cap holds its AI with its pages (shareCreditCap): hosted ($rate, the account's), never for a first
     * look ($look). A look's CREDITS are page credits, its AI billed as any pass's under the pass's AI cap: held at its worst at
     * the account's rate, one page reading call is worth more credits than the whole look (a production search of
     * 2026-11-29: the look's one reading call did not fit what its 100 credits left after 10 of pages, was not made, and the look
     * stopped on its cap with "malformed structured output: []").
     */
    public static function sharesCreditCap(?\App\Lib\Harvester\Money\CreditRate $rate, bool $look): bool
    {
        return $rate !== null && !$look;
    }

    /** This pass is a search's first look (FirstLook::passNow, set by execute()). */
    private bool $passLook = false;

    /**
     * Whether a pass stops once its AI reaches its cap (LlmMeter::overBudget): hosted every pass (its account's cap of one pass),
     * and a first look in both editions (its own cap, FirstLook::aiCapUsd), never reading pages it can no longer extract. A
     * self-hosted pass of the run goes on with what needs no AI, as before.
     */
    public static function haltsOnAiCap(bool $hosted, bool $look): bool
    {
        return $hosted || $look;
    }

    /** What searches learned about hosts, for the next execute() (null: nothing kept). */
    private ?HostKnowledge $hostKnowledge = null;

    public function useHostKnowledge(?HostKnowledge $knowledge): void
    {
        $this->hostKnowledge = $knowledge;
    }

    /**
     * @var (callable(): ?\App\Lib\Harvester\Feedback\LabelExamples)|null the workspace's past marks, read when the next
     * execute() wires its pass (after a replay restored them), for the reading and judging prompts
     */
    private $labelSource = null;

    /** @param (callable(): ?\App\Lib\Harvester\Feedback\LabelExamples)|null $source */
    public function useLabelExamples(?callable $source): void
    {
        $this->labelSource = $source;
    }

    /** Credits the next execute() may spend before its search crosses the approval threshold (null: none). */
    private ?float $approvalAllowance = null;

    public function useApprovalAllowance(?float $credits): void
    {
        $this->approvalAllowance = $credits === null ? null : max(0.0, $credits);
    }

    /** What the search's spend guard leaves for the next execute(), and the rate it converts AI at (null: no allowance). */
    private ?int $allowanceLeft = null;
    private ?\App\Lib\Harvester\Money\CreditRate $allowanceRate = null;

    /**
     * A search with an allowance (RunCoordinator sets it per pass, from its spend guard): the next
     * execute()'s credit cap and AI cap become backstops from what the guard leaves (allowanceCaps),
     * never 0. Null: no allowance, the pass's caps as they always were.
     */
    public function useAllowance(?int $leftCredits, ?\App\Lib\Harvester\Money\CreditRate $rate): void
    {
        $this->allowanceLeft = $leftCredits !== null && $rate !== null ? max(1, $leftCredits) : null;
        $this->allowanceRate = $this->allowanceLeft !== null ? $rate : null;
    }

    /**
     * The pass's AI cap that stopped it was its allowance's backstop (not the account's cap of one
     * pass): the search waits for more allowance instead of stopping at the AI cap.
     */
    private function stoppedAtAllowanceAiCap(): bool
    {
        if ($this->allowanceLeft === null || $this->allowanceRate === null || $this->lastLlm === null) { return false; }
        return $this->lastLlm->capUsd() >= self::allowanceCaps($this->allowanceLeft, $this->allowanceRate)['max_llm_usd'] - 1e-12;
    }

    /**
     * The backstop caps of a pass with $leftCredits of allowance left: its credit cap is what is
     * left, its AI cap that in dollars at $rate. Both positive for every allowance of 1 credit or
     * more (0 means "no cap" to engineBudget and to HostedAiCap).
     *
     * @return array{max_credits: int, max_llm_usd: float}
     */
    public static function allowanceCaps(int $leftCredits, \App\Lib\Harvester\Money\CreditRate $rate): array
    {
        $left = max(1, $leftCredits);
        return ['max_credits' => $left, 'max_llm_usd' => max($rate->usd($left), PHP_FLOAT_EPSILON)];
    }

    /** The pass's transport (hosted: it knows when the gateway said the key reached its monthly cap). */
    private ?RetryingTransport $passHttp = null;

    /** @var callable|null fn(): bool — the owner halted the run (RunService sets it per pass) */
    private $haltProbe = null;

    /** @var callable():int|null the pass's clock (null: time()) */
    private $clock = null;

    /** The clock the pass's deadline and limits are read on (tests and golden cases: a made-up clock; null: time()). */
    public function useClock(?callable $clock): void { $this->clock = $clock; }

    public function useHaltProbe(?callable $probe): void
    {
        $this->haltProbe = $probe;
    }

    /** @var \Closure(float): void|null told the pass's AI dollars after each of its calls (RunService sets it per pass) */
    private ?\Closure $aiTally = null;

    /** The pass's AI dollars so far, after each call, go to $tally (a stop bills from it); null: nowhere. @param \Closure(float): void|null $tally */
    public function useAiTally(?\Closure $tally): void { $this->aiTally = $tally; }

    public function __construct(
        private readonly ?HarvesterConfig $global = null,
        private readonly ?SteeringProfileRepository $steering = null,
    ) {
    }

    public function passMeter(): ?LlmMeter
    {
        return $this->lastLlm;
    }

    /** LLM spend of the run being executed (or the last one), so a failed run still records it. */
    public function llmCreditsSoFar(): float
    {
        return ($this->lastLlm?->usdSpent() ?? 0.0) * 1000.0;   // the ledger's unit: thousandths of a dollar, no plan's credits
    }

    /** The parked change that keeps room in a pass's AI cap for its end (app/Config/parked.json). */
    public const PASS_END_ROOM = 'pass_end_room';

    /** The room kept for a pass's end: at most this many dollars, and at most this share of its cap. */
    public const PASS_END_ROOM_USD = 0.08;
    public const PASS_END_ROOM_SHARE = 0.2;

    /** The room a pass under an AI cap of $cap keeps for its end (0 with no cap). */
    public static function passEndRoom(float $cap): float
    {
        return $cap > 0 ? min(self::PASS_END_ROOM_USD, $cap * self::PASS_END_ROOM_SHARE) : 0.0;
    }

    /**
     * The dataset budget as the engine's per-pass budget. A spend or time cap of 0 (or absent,
     * or non-numeric) means "not set" — legacy datasets were created with max_credits 0 — so it is
     * dropped and the engine default applies, instead of a 0-credit cap halting every pass before
     * discovery.
     */
    public static function engineBudget(array $budget): array
    {
        foreach (['max_credits', 'max_seconds'] as $k) {
            if (array_key_exists($k, $budget) && (!is_numeric($budget[$k]) || $budget[$k] <= 0)) {
                unset($budget[$k]);
            }
        }
        return $budget;
    }

    /**
     * The engine budget for one pass. The search's row cap becomes the pass's row target (what
     * is left of it: the cap minus the rows earlier passes already collected), so a pass stops
     * as soon as the search is full instead of overshooting until the between-pass check.
     * $monthLeft (what the monthly credit cap leaves) caps the pass's credits, so every paid read
     * (discovery, merges' pages, gap fill, a fill-only pass) stops at the monthly cap.
     * max_seconds is the pass's deadline: the time its run has left (TimeLimit::passSeconds), so
     * no pass outlives the run's time limit; every pass is bounded. A search's first look
     * (FirstLook) is a small pass: its rows, credits and time are at most the look's.
     */
    public static function passBudget(Dataset $d, bool $fillOnly = false, ?int $monthLeft = null): array
    {
        $budget = self::engineBudget($d->budget);
        unset($budget[TimeLimit::SET_KEY]);
        $budget['max_seconds'] = TimeLimit::passSeconds($d, $fillOnly);
        if (isset($d->search['id'], $d->search['status'], $d->search['limits'])) {
            // A pass of a search may spend what is left of the search's credit budget (SearchLoop::budgeted), never a cap of
            // its own: the saved budget's figure was the whole search's, read as each pass's (3,000 a pass, ten passes).
            // With less than one whole credit left that is nothing (0 stops it before any read).
            // A search with no credit limit (SearchState::NO_CREDIT_LIMIT) reads in passes of the engine's default credits: it goes
            // on pass after pass until its time limit, the account's balance or its sources end it (SearchLoop), never asking.
            $state = \App\Lib\Harvester\Domain\SearchState::fromArray($d->search);
            $budget['max_credits'] = \App\Lib\Harvester\Domain\SearchState::creditsLimited($state->limits)
                ? max(0, (int) floor((float) SearchLoop::budgeted($state->limits)['max_credits'] - $state->credits))
                : JobConfig::DEFAULT_MAX_CREDITS;
        }
        if ($monthLeft !== null) {
            $budget['max_credits'] = max(0, min($monthLeft, (int) ($budget['max_credits'] ?? JobConfig::DEFAULT_MAX_CREDITS)));
        }
        $cap = (int) (\App\Lib\Harvester\Domain\SearchState::rowLimitOf($d->search, $d->budget) ?? 0);   // 0: none, or lifted
        if ($cap > 0) {
            // What is left of the row limit: the confirmed rows kept so far count, cut and unconfirmed ones do not (KeptRows).
            $left   = max(1, $cap - (int) ($d->search['kept'] ?? $d->search['rows'] ?? 0));
            $target = (int) ($budget['target_rows'] ?? 0);
            $budget['target_rows'] = $target > 0 ? min($target, $left) : $left;
        }
        // The search's first look (FirstLook): its pass stops at the look's rows, credits and time, whichever comes first.
        return FirstLook::passNow($d, $fillOnly) ? FirstLook::passBudget($budget) : $budget;
    }

    public function execute(Dataset $d, PlanVersion $plan, callable $onEvent, callable $onRow): array
    {
        $this->lastLlm = null;   // a failure before the engine is built has spent nothing
        $this->passRecipes = null;
        $budget = self::passBudget($d, $this->fillOnly !== null, $this->monthlyAllowance);
        if ($this->allowanceLeft !== null && $this->allowanceRate !== null) {
            // Under an allowance: the credit cap is a backstop from what the spend guard leaves, below the budget's own (never 0).
            $caps = self::allowanceCaps($this->allowanceLeft, $this->allowanceRate);
            $own = (int) ($budget['max_credits'] ?? 0);
            $budget['max_credits'] = $own > 0 ? min($own, $caps['max_credits']) : $caps['max_credits'];
        }
        // Hosted: no pass spends past what the run's credit limit leaves it, its AI counted (useRunCreditLimit).
        $budget = self::withinRunLimit($budget, $this->runCreditsLeft);
        if (!isset($budget['max_iterations'])) {
            // Rounds per pass: harvester.yml engine.max_iterations unless the dataset sets its own.
            $budget['max_iterations'] = ($this->global ?? HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml'))->engineMaxIterations();
        }
        if (!isset($budget['candidates_per_target'])) {
            // Candidates a pass collects before it only fills them: harvester.yml engine.candidates_per_target.
            $budget['candidates_per_target'] = ($this->global ?? HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml'))->engineCandidatesPerTarget();
        }
        if (!isset($budget['stored_candidates_per_target'])) {
            // Rows that do not count yet a pass stores on any page step: harvester.yml engine.stored_candidates_per_target.
            $budget['stored_candidates_per_target'] = ($this->global ?? HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml'))->engineStoredCandidatesPerTarget();
        }
        $sources = self::passSources($d, $plan);
        $this->passLook = FirstLook::passNow($d, $this->fillOnly !== null);
        // The item's qualifiers are wanted columns: the pass reads them, the dataset gains them (PassFinalizer).
        $this->itemColumns = \App\Lib\Harvester\Entity\ItemQualifiers::columns(\App\Lib\Harvester\Entity\ItemQualifiers::of($sources['item'] ?? null), $d->schema);
        // The item the pass reads by, when only the plan names it: the dataset keeps it, so the pass end's cuts read it too.
        $this->planItem = !is_array($d->sources['item'] ?? null) && is_array($sources['item'] ?? null) ? $sources['item'] : null;
        $config = JobConfig::fromArray([
            'objective'  => $d->objective,
            'schema'     => [...$d->schema, ...$this->itemColumns],
            'sources'    => $sources,
            'providers'  => $d->providers,
            'budget'     => $budget,
            'output'     => $d->output,
            'dedup_key'  => $d->dedupKey,
            'dedup_key_user_set' => $d->dedupKeyUserSet,
        ]);

        $enginePlan = Plan::fromArray($this->planBody($plan, $sources['serp_location'] ?? null));

        $inner = new InMemoryRowSink();
        $sink  = new CallbackRowSink($inner, $onRow);

        // Wall-clock deadline: ALWAYS bound a pass, so a hung or slow source (proxy retries, deep
        // pagination) can't run for hours: the time its run has left (passBudget, TimeLimit).
        $deadline = ($this->clock !== null ? (int) ($this->clock)() : Clock::now()) + max(1, (int) $budget['max_seconds']);
        $this->passDeadline = $this->clock === null ? $deadline : null;   // a made-up clock's deadline is no wall time

        $this->passSearchId = isset($d->search['id']) ? (string) $d->search['id'] : null;
        $this->passPlan = ['id' => $plan->id, 'body' => $plan->body];
        $this->passDataUse = \App\Lib\Engine\DataApi\DataUse::of($d);
        $this->passRate = $this->runAiRate !== null ? \App\Lib\Harvester\Money\AccountRate::known($this->runAiRate) : \App\Lib\Harvester\Money\AccountRate::of($d);
        $this->passWorkspace = $d->workspaceId;
        $this->passEngine = \App\Lib\Engine\EngineChoice::of($d->sources);
        // Engine v2: the source memory as this pass reads it, kept with the run's recording (a replay starts from it).
        $this->passV2Memory = $this->passEngine === \App\Lib\Engine\EngineChoice::V2 ? ($this->v2 ??= new \App\Lib\Engine\Run\V2Pass())->snapshot($d) : null;
        // The reconsideration's cards as the pass starts (reconsider_cards): an accepted one its first round takes is in its recording.
        $this->passSuggestions = is_array($d->stats[\App\Lib\Engine\Run\Suggestions::KEY] ?? null) && $d->stats[\App\Lib\Engine\Run\Suggestions::KEY] !== []
            ? array_values($d->stats[\App\Lib\Engine\Run\Suggestions::KEY]) : null;
        $orch = $this->buildOrchestrator($config, $d->id, $sink, $onEvent);
        // Engine v2's planning log (Engine\Log, null: off): the pass's start, its choices and outcomes, its end, in its own storage.
        $record = null;
        if ($this->passEngine === \App\Lib\Engine\EngineChoice::V2 && $orch instanceof CampaignOrchestrator) {
            $record = $this->v2?->recorder($d, $this->passRunId);
            try {
                $record?->search(\App\Lib\Engine\Log\PlanningFacts::search($d, $plan, $budget, $this->passV2Memory, $this->lastLlm?->capUsd() ?? 0.0,
                    (string) (($this->global ?? HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml'))->readingLlm()['model'] ?? ''), $this->fillOnly !== null));
            } catch (\Throwable $e) {
                $record?->log()->failed($e);   // the log never fails the pass
            }
        }
        if ($orch instanceof CampaignOrchestrator) {
            $orch->useFrontierStore($this->frontierStore);
            // Entries only named are leads, kept on the dataset between passes (Campaign\LeadBook).
            $orch->useLeads(array_values((array) ($d->stats['leads']['items'] ?? [])));
            // Hosted, and a first look in both editions: a pass that reached its AI cap stops (TaphraLlm already makes no further
            // call), so a look stops on whichever of its page credits and its AI comes first (haltsOnAiCap).
            $probe = $this->haltProbe;
            $hosted = \App\Lib\Account\Edition::isHosted();
            $orch->haltWhen(self::haltsOnAiCap($hosted, $this->passLook)
                ? fn(): bool => ($this->lastLlm?->overBudget() ?? false)
                    || ($hosted && (($this->passHttp?->keyCapReached() ?? false) || \App\Lib\Account\AiRefusal::tripped() !== null))
                    || ($probe !== null && (bool) $probe())
                : $probe);
            $orch->useFillStore($this->fillStore);
            $orch->fillOnly($this->fillOnly);
            $orch->useHostKnowledge($this->hostKnowledge);
            $orch->approvalAllowance($this->approvalAllowance);
            $cache = $this->pageCache;
            $orch->useCachedCopies($cache === null ? null
                : static fn(string $url): array => array_column($cache->copiesOf($url), 'body'));
            if ($this->passEngine === \App\Lib\Engine\EngineChoice::V2) {
                // Engine v2: its action loop runs the pass's discovery (Engine\Run\V2Pass); each step stays v1's.
                $orch->useActionLoop(($this->v2 ??= new \App\Lib\Engine\Run\V2Pass())->loop($plan->body, $d,
                    fn(): \App\Lib\Harvester\Steering\SteeringProfile => \App\Lib\Harvester\Steering\SteeringProfile::forPass($this->steering, $d->id),
                    fn(): array => \App\Lib\Engine\Run\RowSample::of($this->fillStore),
                    $this->lastLlm?->capUsd() ?? 0.0, (int) ($budget['max_credits'] ?? 0), $this->lastLlm, $record,
                    $this->suggestions !== null && \App\Lib\Engine\Run\Suggestions::on() ? $this->suggestions->box($d->id, $this->passRunId) : null,
                    $this->passRate),
                    fn(): float => $this->lastLlm?->usdSpent() ?? 0.0);
            }
        }

        $bridge = new ActivityBridge($onEvent);
        // Each event also records the reading AI's spend so far (the live spend on the workbook); recorded, not acted on.
        $orch->onActivity(fn(array $a) => $bridge->handle($a + ['llm_usd' => $this->lastLlm?->usdSpent() ?? 0.0]));
        // onIteration is intentionally not registered here; activity events already carry iteration/rows/credits.

        try {
            $summary = $orch->run($enginePlan, $d->id, $deadline, $this->clock);
        } catch (\Throwable $e) {
            $record?->passEnd(['stop_reason' => 'failed', 'error_type' => \App\Lib\Engine\Log\PlanningEvents::errorType($e),
                'ai_usd' => round($this->lastLlm?->usdSpent() ?? 0.0, 6)]);
            throw $e;
        }
        try {
            $record?->passEnd(\App\Lib\Engine\Log\PlanningFacts::passEnd($summary, $this->lastLlm?->usdSpent() ?? 0.0));
        } catch (\Throwable $e) {
            $record?->log()->failed($e);
        }
        if ($this->passEngine === \App\Lib\Engine\EngineChoice::V2 && is_array($summary->retrospective['v2'] ?? null)) {
            // Past runs feed in: what each family of actions cost and kept is remembered for this kind of row.
            try { $this->v2?->remember($d, $summary->retrospective['v2']); }
            catch (\Throwable $e) { error_log('SJ v2 memory for ' . $d->id . ' failed: ' . $e::class . ': ' . $e->getMessage()); }
        }

        $this->passRecipes?->flush();
        $recipes = self::recipeSummary($this->passRecipes?->stats());

        // Price the run's LLM token usage (separate from data-provider credits),
        // per-role/model accurate via the meter.
        $llmUsd = 0.0; $llmTokens = 0;
        if ($this->lastLlm !== null) {
            $llmUsd    = $this->lastLlm->usdSpent();
            $llmTokens = $this->lastLlm->inputTokens() + $this->lastLlm->outputTokens();
        }

        return [
            'credits'    => (float) $summary->totalCredits,
            'stopReason' => $summary->stopReason,
            'llmUsd'     => $llmUsd,
            'llmCredits' => $llmUsd * 1000.0,   // the ledger's unit: thousandths of a dollar, no plan's credits
            'llmTokens'  => $llmTokens,
            // Bot-wall / extraction-gap diagnostics, persisted so the reviewer routes around them.
            'sourceDiagnostics' => (array) ($summary->retrospective['source_diagnostics'] ?? []),
            // Seed productivity behind a plateau-tolerance halt, so the UI can explain it.
            'seedProductivity'  => (array) ($summary->retrospective['seed_productivity'] ?? []),
            // Pages fetched (listings, detail pages and fills), for the estimates' credits per page.
            'pages'             => (int) ($summary->retrospective['pages'] ?? 0),
            // Detail pages read in discovery (saved copies included).
            'detailPages'       => (int) ($summary->retrospective['detail']['pages'] ?? 0),
            // Documents the pass saw but could not read, by type (PDFs, Word files...).
            'unreadDocuments'   => (array) ($summary->retrospective['unread_documents'] ?? []),
            // Why the pass read no page, in plain words (null when it read some).
            'zeroPages'         => isset($summary->retrospective['zero_pages']) ? (string) $summary->retrospective['zero_pages'] : null,
            // Field rules switched off for rejecting almost every value read (Validators\RuleBreaker).
            'rulesOff'          => (array) ($summary->retrospective['rules_off'] ?? []),
            // What each search type's results resolved to this pass (entity, list, other).
            'searchTypes'       => (array) ($summary->retrospective['search_types'] ?? []),
            // The item's qualifier columns the dataset lacked (Entity\ItemQualifiers).
            'addColumns'        => $this->itemColumns,
            // The item only the plan named (passSources): the dataset's from now on (null: the dataset names its own, or none).
            'planItem'          => $this->planItem,
            // The leads not yet confirmed, and the pass's new and confirmed ones (null: none kept).
            'leads'             => $summary->retrospective['leads'] ?? null,
            // The pass ran out of time with leads open and credits left (null: it did not): said plainly (CS35).
            'outOfTime'         => $summary->retrospective['out_of_time'] ?? null,
            // What became of the pass's rows past the gate, per cause (Campaign\RowFates; empty when none passed it).
            'rowFates'          => (array) ($summary->retrospective['row_fates'] ?? []),
            // Each page and search provider's calls and dollars at the plan's rates, by connection (empty: none called).
            'providers'         => $this->providerUsage(),
        ] + (is_array($summary->retrospective['v2'] ?? null) ? ['v2' => $summary->retrospective['v2']] : []) + ($recipes !== null ? ['recipes' => $recipes] : [])
          // Engine v2's judged samples (parked source_samples): their AI, within llmCredits, kept on a line of its own (BudgetLedger).
          + (($sampleUsd = (float) ($summary->retrospective['v2']['samples']['usd'] ?? 0.0)) > 0.0
              ? ['llmParts' => [\App\Lib\Engine\Run\SourceSamples::OP => min($sampleUsd, $llmUsd) * 1000.0]] : [])
          // The pass's accounting by tool and the tool policy's decisions (RunCoordinator notes them: Knowledge\ToolOutcomes, ToolTrace).
          + (is_array($summary->retrospective['tools'] ?? null) ? ['tools' => $summary->retrospective['tools']] : [])
          // The credits of its data API calls, within credits (the edition's price; hosted, debited apart: HostedPassBilling).
          + ((int) ($summary->retrospective['data_api_credits'] ?? 0) > 0 ? ['dataApiCredits' => (int) $summary->retrospective['data_api_credits']] : [])
          // Hosted: the pass stopped at the AI cap of one pass (SearchLoop stops the search, said plainly); a first look stopped at
          // its own cap is a look that ended, never the account's cap.
          + (\App\Lib\Account\Edition::isHosted() && !$this->passLook && $this->lastLlm?->overBudget() && !$this->stoppedAtAllowanceAiCap() ? ['aiCapReached' => true] : [])
          // Hosted: the gateway said the account's ScourJet key reached its monthly cap (SearchLoop stops the search, said plainly).
          + (\App\Lib\Account\Edition::isHosted() && $this->passHttp?->keyCapReached() ? ['keyCapReached' => true] : [])
          // Hosted: the AI provider refused ScourJet's key (AiRefusal): SearchLoop stops the search, said plainly.
          + (\App\Lib\Account\Edition::isHosted() && \App\Lib\Account\AiRefusal::tripped() !== null ? ['aiRefused' => true] : [])
          // Either edition: reads the AI provider could not serve this pass (Llm\AiProviderFailure), beside those that failed on their
          // sources: a pass with nothing to show for them ends ai_unavailable (Pass\PassFinalizer), never a pass without progress.
          + (is_array($summary->retrospective['ai_provider'] ?? null) ? ['aiUnavailable' => $summary->retrospective['ai_provider']] : []);
    }

    /**
     * What the pass's learned recipes did, for the run summary (null when they did nothing):
     * layouts read by a recipe, detail pages read with no AI call (in all and per host), spot
     * checks and how many agreed, recipes learned, and values flagged after a failed check.
     *
     * @return ?array{layouts: int, pages: int, spot_checks: int, agreed: int, induced: int, flagged_pages: int, by_host: array<string,int>}
     */
    public static function recipeSummary(?array $stats): ?array
    {
        if ($stats === null || (int) $stats['recipe_reads'] + (int) $stats['spot_checks'] + (int) $stats['induced'] === 0) {
            return null;
        }
        $byHost = [];
        $layouts = 0;
        foreach ((array) ($stats['layouts'] ?? []) as $key => $l) {
            if ((int) ($l['recipe'] ?? 0) > 0) {
                $layouts++;
                $host = strstr((string) $key, '/', true) ?: (string) $key;
                $byHost[$host] = ($byHost[$host] ?? 0) + (int) $l['recipe'];
            }
        }
        return ['layouts' => $layouts, 'pages' => (int) $stats['recipe_reads'], 'spot_checks' => (int) $stats['spot_checks'], 'agreed' => (int) $stats['agreed'],
            'induced' => (int) $stats['induced'], 'flagged_pages' => (int) $stats['flagged_pages'], 'by_host' => $byHost];
    }

    /**
     * The dataset's sources as the pass reads them, with what one row is (`entity_type`): the
     * dataset's own say, else the approved plan's (the planner's words from the request).
     *
     * @return array<string,mixed>
     */
    public static function passSources(Dataset $d, PlanVersion $plan): array
    {
        $sources = $d->sources;
        // The constraints the request states in words (RequestRanges::constraints): the dataset's, else the plan's.
        if (empty($sources['constraints']) && is_array($plan->body['constraints'] ?? null) && $plan->body['constraints'] !== []) {
            $sources['constraints'] = array_values($plan->body['constraints']);
        }
        $type = is_string($plan->body['entity_type'] ?? null) ? trim($plan->body['entity_type']) : '';
        if (trim((string) ($sources['entity_type'] ?? '')) === '' && $type !== '') {
            $sources['entity_type'] = $type;
            // The words sources use for it (the plan's list noun and synonyms) come with the plan's type only.
            $terms = array_values(array_filter(array_map('strval', (array) ($plan->body['entity_terms'] ?? [])), static fn(string $t): bool => trim($t) !== ''));
            // And, for a search not wholly in English, the entity words of each of its languages (sources.terms),
            // as a drafted type gets them (ConfigDatasetSynthesizer::terms): "dentiste" meets a French list.
            $terms = array_values(array_unique([...$terms, ...ConfigDatasetSynthesizer::languageEntityWords($sources)]));
            if ($terms !== []) { $sources['entity_terms'] = $terms; }
        }
        // A search type whose results were the entity's own pages in this dataset is never dropped:
        // its searches run alongside the search's own type (Discovery\SerpQueriesStrategy).
        $own = strtolower((string) (is_scalar($sources['serp_search_type'] ?? null) ? $sources['serp_search_type'] : 'search'));
        $keep = [];
        foreach ((array) ($d->stats['search_types'] ?? []) as $type => $c) {
            if ((int) ($c['entity'] ?? 0) > 0 && strtolower((string) $type) !== $own) { $keep[] = strtolower((string) $type); }
        }
        if ($keep !== []) { $sources['keep_search_types'] = $keep; } else { unset($sources['keep_search_types']); }
        // The one item the request names: the dataset's own, else the plan's (Entity\ItemQualifiers).
        $item = \App\Lib\Harvester\Entity\ItemQualifiers::of($sources['item'] ?? null) ?? \App\Lib\Harvester\Entity\ItemQualifiers::of($plan->body['item'] ?? null);
        if ($item !== null) { $sources['item'] = $item; } else { unset($sources['item']); }
        return $sources;
    }

    /**
     * Maps a PlanVersion body to the keys expected by Plan::fromArray().
     *
     * @return array<string,mixed>
     */
    private function planBody(PlanVersion $plan, mixed $location = null): array
    {
        $body = $plan->body;
        $out  = [];

        // Plain queries (editable in Setup) plus structured inputs: SERP queries with params, site searches.
        // Over several places, each place's queries take turns (QueryOrder): a pass cut short still covers them all.
        $queries = array_values(array_filter((array) ($body['queries'] ?? $body['seeds'] ?? []), 'is_string'));
        $plain = $queries !== [] && count($queries) === count((array) ($body['queries'] ?? $body['seeds'] ?? []));
        // The searches that find the subject's sellers (buyer_sources: their params `vendors`, or `vendor` for a named subject's own
        // customer pages) come first: the rows are read from what they find, so they never wait behind the plan's other searches.
        $inputs = (array) ($body['inputs'] ?? []);
        $sellers = static fn($in): bool => is_array($in) && array_intersect_key((array) ($in['params'] ?? []), \App\Lib\Harvester\Discovery\BuyerSources::OWN_PARAMS) !== [];
        $out['seed_queries'] = array_merge(array_values(array_filter($inputs, $sellers)),
            $plain ? QueryOrder::interleave($queries, $location) : (array) ($body['queries'] ?? $body['seeds'] ?? []),
            array_values(array_filter($inputs, static fn($in): bool => !$sellers($in))));

        // Accept both engine naming (escalation_ladder, steps) and drafter naming (field_rules, sources).
        $out['escalation_ladder'] = $body['escalation_ladder'] ?? $body['field_rules'] ?? [];
        $out['steps']             = $body['steps'] ?? $body['sources'] ?? [];

        foreach (['discovery_mode', 'stop_conditions'] as $key) {
            if (array_key_exists($key, $body)) {
                $out[$key] = $body[$key];
            }
        }

        return $out;
    }

    /**
     * Seam: the pass's HTTP transport (curl with 429 handling; with the parked go_transport, its Ujeebu calls through the
     * Go transport, which knows the pass by its run and starts none of its calls after its deadline); tests return one over
     * a fake.
     */
    protected function passTransport(HarvesterConfig $global): RetryingTransport
    {
        return TransportFactory::forPass($global, $this->passWorkspace !== null ? (string) $this->passWorkspace : null, $this->passRunId, $this->passDeadline);
    }

    /** The pass's deadline (unix seconds) while it runs, for its transport. */
    private ?int $passDeadline = null;

    /**
     * What the pass reveals pages with (harvester.yml reveal.*), or null when reveals are off or
     * no scrape provider of the run takes a script (a provider counts when it, or a member of the
     * fallback chain ProviderResolver wraps it in, does). Reveals on but no such provider: one
     * notice through $onNotice saying why. Reveals cut by the client timeout are metered
     * on $meter at the measured reveal price (else the saved JS pages' price, else
     * RevealSetup::DEFAULT_JS_CREDITS); revealed pages are saved in $cache.
     */
    public static function revealSetup(HarvesterConfig $global, \App\Lib\Harvester\Provider\Providers $providers, \App\Lib\Harvester\Read\PageReader $reader,
        ?UjeebuKnowledge $knowledge, ?LlmMeter $llm, ?CostMeter $meter = null, ?PageCache $cache = null, ?HostKnowledge $hosts = null,
        ?callable $onNotice = null, ?string $workspaceId = null, ?PageCountry $country = null): ?RevealSetup
    {
        if (!$global->revealEnabled()) {
            return null;
        }
        $scripted = self::scriptedScrape($providers->scrape) ?? self::scriptedScrape($providers->pages);
        if ($scripted === null) {
            if ($onNotice !== null) {
                $onNotice('Page reveals are on but will not run: no scrape provider of this search takes a script (a rendered scrape with custom_js).');
            }
            return null;
        }
        $vocabulary = RevealVocabulary::installed();
        $model = $global->readingLlm();
        $discovery = $global->revealDiscovery()
            ? new RevealDiscovery(new TaphraLlm($model['model'], $llm, 'reveal', $model['provider'] === 'anthropic' ? null : $model['provider']), $vocabulary, $model['model'])
            : null;
        $price = static fn(string $url): float => $hosts?->revealCreditsPerPage() ?? $cache?->meanCredits(';js') ?? RevealSetup::DEFAULT_JS_CREDITS;
        $revealing = new RevealPageReader($reader, RevealDrivers::for($scripted, $vocabulary, $global->revealDriver(), $hosts), $meter, $price);
        $revealing->useCache($cache);
        $revealing->useCountry($country);
        // The controls each reveal considers, logged as training data (training.log_controls).
        return new RevealSetup($revealing, $vocabulary, $discovery, $knowledge, PremiumRelay::installed(), $global->revealProbePages(),
            \App\Lib\Harvester\Training\ControlLog::fromConfig($global, $workspaceId));
    }

    /**
     * Whether a pass may use the crawl tool: the parked switch crawl_tool on, and, in a replay, a
     * recording whose passes used it (its answers are in it). A replay of a recording made without it
     * never reaches for crawl answers it does not hold, so a frozen search replays exactly with the
     * switch on as with it off. A process with no network (an offline replay with no recording, run 3's
     * stand-in replay: PHP's network functions disabled) never uses it either: it has no answer to give.
     */
    public static function crawlOn(?\App\Lib\Harvester\Llm\LlmTape $tape, ?bool $network = null): bool
    {
        if (!\App\Lib\Harvester\Parked::on('crawl_tool')) { return false; }
        // Never under a spend guard: a crawl job's cost is its own max_credits, which the guard does not reserve.
        if (\App\Lib\Harvester\Money\ActiveSpendGuard::get() !== null) { return false; }
        // No network: curl disabled for the process (an offline replay installs stand-ins under the same names, so ask the ini).
        // Nor where the network is refused by the app's own guard (SJ_NO_NETWORK: the suite, the offline gate): a crawl there
        // could only be refused, and a search that ran without it must run alike (the golden cases with crawl_tool on).
        $network ??= !in_array('curl_exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)
            && !\App\Lib\Net\NoNetwork::active();
        if (!$tape instanceof \App\Lib\Harvester\Llm\ReplayTape) { return $network; }
        foreach ($tape->states() as $state) {
            if (!empty($state['crawl_tool'])) { return true; }
        }
        return false;
    }

    /**
     * Whether a pass reads each page from the country it needs (Read\PageCountry): live, wherever the network is; in a
     * replay, only when the recording's passes did (its start state's `page_country`), so a recording made before page
     * countries replays with none, its saved pages and recorded reads found under the keys the run used. A process with no
     * network (run 3's stand-in replay, the golden cases, the suite: PHP's network functions disabled or the app's guard on)
     * sends none either: its saved pages were read with none.
     */
    public static function pageCountryOn(?\App\Lib\Harvester\Llm\LlmTape $tape, ?bool $network = null): bool
    {
        if ($tape instanceof \App\Lib\Harvester\Llm\ReplayTape) {
            foreach ($tape->states() as $state) {
                if (!empty($state['page_country'])) { return true; }
            }
            return false;
        }
        return $network ?? (!in_array('curl_exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)
            && !\App\Lib\Net\NoNetwork::active());
    }

    /** Seam: whether this pass sends page countries (pageCountryOn); a test forces it. */
    protected function countryOn(?\App\Lib\Harvester\Llm\LlmTape $tape): bool
    {
        return self::pageCountryOn($tape);
    }

    /**
     * The search's page countries, with the default exit country of the instance that leads its scrape chain (its own
     * provider routing, hosted: Ujeebu's; ProviderCatalog::lead with the pass's keys).
     *
     * @param array<string, string> $env
     */
    public static function pageCountry(JobConfig $config, ProviderCatalog $catalog, array $env): PageCountry
    {
        $lead = $catalog->lead('scrape', \App\Lib\Edition\Extensions::keys()->providerSelection($config->providers()), $env);
        return PageCountry::forSearch($config->sources(), $config->objective(), $lead?->defaultExitCountry);
    }

    /**
     * The crawls a pass of the approved plan starts (Engine\Plan\CrawlSite::ofBody: its `crawls`), with the parked planner_crawl
     * on; off, none, whatever the plan holds (switching it off stops a plan's crawls too).
     *
     * @param array<string, mixed> $body the plan's body
     * @return list<array{url: string, include: list<string>, role: string, pages: int, why: string}>
     */
    public static function plannedCrawls(array $body): array
    {
        return \App\Lib\Engine\Plan\CrawlSite::planned($body);
    }

    /** Seam: the data APIs' transport (curl; each call goes through the run's recording: DataApiTool); tests give recorded tapes. */
    protected function dataApiTransport(): \App\Lib\Harvester\Http\HttpTransport
    {
        return new \App\Lib\Harvester\Http\CurlHttpTransport(60, 12);
    }

    /** Seam: the crawl API's transport (curl, through the run's recording); tests give a scripted one. */
    protected function crawlTransport(): \App\Lib\Harvester\Provider\Crawl\CrawlTransport
    {
        $curl = new \App\Lib\Harvester\Provider\Crawl\CurlCrawlTransport();
        // With the parked go_transport, the crawl API's calls go through the Go transport as the pass's others do.
        $go = $this->passHttp?->goRoute();
        return new \App\Lib\Harvester\Provider\Crawl\TapedCrawlTransport($go !== null ? new \App\Lib\Harvester\Http\Go\GoCrawlTransport($go, $curl) : $curl);
    }

    /**
     * The pass's crawl tool (Campaign\CrawlTool), on the first Ujeebu instance of the search's page
     * chain with a key (the hosted workspace's own key, as every call of the pass), or null when there
     * is none. Its jobs' records are kept under the storage's crawl/jobs (a stopped pass's job is read
     * on by the next); access is asked once a pass (GET /crawl, free), so a replay asks it as the run did.
     *
     * @param array<string,string> $providerEnv
     */
    private function crawlTool(JobConfig $config, string $jobId, \App\Lib\Harvester\Knowledge\ToolCatalog $tools, ?string $kind, string $ownType, CostMeter $meter,
        array $providerEnv, HarvesterConfig $global): ?\App\Lib\Harvester\Campaign\CrawlTool
    {
        $catalog = ProviderCatalog::installed();
        $selection = \App\Lib\Edition\Extensions::keys()->providerSelection($config->providers());
        $inst = null;
        $key = '';
        // The crawl role's connections (self-hosted routing), else the page chain's, as before.
        foreach ((array) ($selection['crawl'] ?? $selection['scrape'] ?? $catalog->availableFor('scrape')) as $name) {
            try { $i = $catalog->instance((string) $name); } catch (\InvalidArgumentException) { continue; }
            if ($i->type !== 'ujeebu' || $i->baseUri === null || ($i->optInEnv !== null && (string) ($providerEnv[$i->optInEnv] ?? '') !== '1')) { continue; }
            $key = (string) ($providerEnv[$i->keyEnv] ?? '');
            if ($key !== '') { $inst = $i; break; }
        }
        if ($inst === null) { return null; }
        $rules = $this->hostKnowledge?->rules();
        $dir = $rules?->storageDir() !== null ? $rules->storageDir() . '/crawl/jobs' : null;
        $account = $this->passWorkspace !== null ? (string) $this->passWorkspace : 'default';
        $client = \App\Lib\Harvester\Provider\Crawl\UjeebuCrawlClient::forInstance($inst, $key, $this->crawlTransport(), new \App\Lib\Harvester\Provider\Crawl\CrawlAccess(), $account);
        $src = $config->sources();
        $entity = trim((string) ($src['entity_type'] ?? ''));
        $terms = array_values(array_filter(array_map('strval', (array) ($src['entity_terms'] ?? []))));
        $productive = $rules !== null && $entity !== '' ? array_column($rules->productiveFor($entity, null, $terms), 'host') : [];
        $tape = \App\Lib\Harvester\Llm\ActiveLlmTape::get();
        $replay = $tape instanceof \App\Lib\Harvester\Llm\ReplayTape;
        return new \App\Lib\Harvester\Campaign\CrawlTool($client, new \App\Lib\Harvester\Provider\Crawl\CrawlJobStore($dir), $this->pageCache, $meter,
            $rules?->toolOutcomes() ?? [], array_map('strval', $productive), $this->hostKnowledge, $kind, $ownType, $jobId, bin2hex(random_bytes(6)),
            self::requestWords($config), $config->budget(), $tools->crawlSettings(),
            ['queries_per_round' => $global->engineQueriesPerRound()] + $tools->policySettings(), $global->paginationMaxPages(), $inst->name, $inst->costRate,
            $this->clock, $replay ? static function (int $s): void {} : null, $global->ujeebuRouterMode());
    }

    /**
     * The request's own words a sitemap's addresses are screened by: the subject words the drafter
     * states in each language, the place's words, and the request's own numbers of 4 digits (a year);
     * the request's words when it states no subject and no place. Folded as an address writes
     * them (lower case, no accents), three letters or more (CrawlTool::telling).
     *
     * @return list<string>
     */
    public static function requestWords(JobConfig $config): array
    {
        $src = $config->sources();
        $text = [];
        foreach ((array) ($src['terms'] ?? []) as $t) {
            foreach (is_array($t) ? (array) ($t['subject'] ?? []) : [] as $w) { if (is_string($w)) { $text[] = $w; } }
        }
        foreach (['location', 'serp_location'] as $k) {
            foreach ((array) ($src[$k] ?? []) as $p) { if (is_scalar($p)) { $text[] = (string) $p; } }
        }
        if ($text === []) { $text[] = $config->objective(); }
        preg_match_all('/(?<!\d)\d{4}(?!\d)/', $config->objective(), $numbers);
        $out = [];
        foreach ([...\App\Lib\Harvester\Campaign\CrawlTool::fold(implode(' ', $text)), ...$numbers[0]] as $w) {
            if (\App\Lib\Harvester\Campaign\CrawlTool::telling((string) $w)) { $out[(string) $w] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** The search chain's answer engine: the provider itself, else the first member of its fallback chain that is one (null: none). */
    public static function answerEngine(?object $provider): ?\App\Lib\Harvester\Provider\AnswerEngine
    {
        if ($provider instanceof \App\Lib\Harvester\Provider\AnswerEngine) { return $provider; }
        return $provider instanceof \App\Lib\Harvester\Provider\FallbackSerpProvider ? $provider->answerEngine() : null;
    }

    /** $provider when it takes a script, else the chain member a fallback wrapper fronts that does. */
    private static function scriptedScrape(?object $provider): ?ScriptedScrape
    {
        if ($provider instanceof ScriptedScrape) {
            return $provider;
        }
        if ($provider instanceof FallbackScrapeProvider || $provider instanceof FallbackPageSource) {
            return $provider->scripted();
        }
        return null;
    }

    /**
     * The recipe field mappings the pass's workspace cached so far (Read\RecipeFieldMapper's cache: the install's, hosted
     * the workspace's own, Knowledge\KnowledgeScope::mappingsFile), null when none is. @return ?array<string, mixed>
     */
    private function fieldMappings(): ?array
    {
        $raw = @file_get_contents(\App\Lib\Harvester\Knowledge\KnowledgeScope::mappingsFile($this->passWorkspace));
        $map = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($map) ? $map : null;
    }

    /**
     * Seam: the default implementation does the real run_job.php-style wiring.
     * Override in tests (via anonymous subclass) to return a fake OrchestratorRunner.
     */
    protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
    {
        $global = $this->global ?? HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml');

        // The workspace's past marks: few-shot lines for the reading and judging prompts (none: the prompts are unchanged).
        $examples = $this->labelSource !== null ? ($this->labelSource)() : null;
        $examples = $examples !== null && !$examples->isEmpty() ? $examples : null;

        // The state this pass starts from, kept with the run's recording (an exact replay starts there).
        $tape = \App\Lib\Harvester\Llm\ActiveLlmTape::get();
        // Whether the pass reads each page from the country it needs (Read\PageCountry), kept with the recording: a replay
        // of a run recorded before sends none, as the run did (pageCountryOn).
        $countryOn = $this->countryOn($tape);
        if ($tape instanceof \App\Lib\Harvester\Llm\RunTape) {
            try {
                $tape->state([
                    'search_id' => $this->passSearchId,
                    'host_knowledge' => $this->hostKnowledge?->all() ?? [],
                    // The layouts' learned recipes and facts (rules store): a replay reads with the recipes the pass had.
                    'layout_rules' => $this->hostKnowledge?->rules()->layoutRules() ?? [],
                    'steering' => $this->steering?->find($jobId)?->toArray(),
                    'frontier' => $this->frontierStore?->raw(),
                    // The marks the prompts' examples come from: a replay restores them, so its prompts are the run's.
                    'labels' => $examples?->labels() ?? [],
                    // State a pass changes as it goes, kept as it was when the pass started so a replay restores it
                    // exactly: the plan (a self-check adds searches to it), the recipe field mappings (a mapping call
                    // caches one) and the saved pages' host notes (the fetch options learned per host).
                    'plan' => $this->passPlan,
                    'field_mappings' => $this->fieldMappings(),
                    'page_hosts' => $this->pageCache?->hostNotes(),
                    // The date word constraints are resolved against ("last 30 days", "open"): a replay runs on it.
                    'run_date' => \App\Lib\Harvester\Validators\RunDate::today(),
                    // The time the pass started (unix seconds): a replay runs its clock from it (App\Lib\Clock), so
                    // what the pass resolved against now (a page's "5 days ago", the saved pages' freshness) resolves the same.
                    'clock' => Clock::now(),
                ] + (self::crawlOn($tape) ? ['crawl_tool' => true] : []) + ($countryOn ? ['page_country' => true] : [])
                  + ($this->passV2Memory !== null ? ['source_memory' => $this->passV2Memory] : [])   // parked crawl_tool: its answers are in this recording
                  // The reconsideration's cards (reconsider_cards): a replay restores them, so it applies an accepted one as the run did.
                  + ($this->passSuggestions !== null ? ['suggestions' => $this->passSuggestions] : []));
            } catch (\Throwable $e) {
                // Never fails the pass: its replay starts from fresh state instead, and says so.
                error_log('SJ recording the start state of ' . $jobId . ' failed: ' . $e::class . ': ' . $e->getMessage());
            }
        }

        HarvesterFactory::configureAi($global);

        // Pages that ran a worker out of memory in this search: read light, then skipped.
        \App\Lib\Harvester\Read\PageInProgress::useCrashed(\App\Lib\Harvester\Frontier\Frontier::crashedPages($this->frontierStore?->raw() ?? []));

        $meter   = new CostMeter();
        $llm     = new LlmMeter();
        // Per-run LLM spend cap. Hosted: the account's AI cap of one pass (the balance's), with headroom.
        $searchCap = (float) ($config->budget()['max_llm_usd'] ?? 0);
        if ($this->allowanceLeft !== null && $this->allowanceRate !== null) {
            // Under an allowance: the AI cap is a backstop from what the spend guard leaves, below the search's own (never 0).
            $allowanceCap = self::allowanceCaps($this->allowanceLeft, $this->allowanceRate)['max_llm_usd'];
            $searchCap = $searchCap > 0 ? min($searchCap, $allowanceCap) : $allowanceCap;
        }
        $llm->setCapUsd(\App\Lib\Edition\Extensions::keys()->aiPassCap((string) $this->passWorkspace, $searchCap));
        // Calls at unknown rates (self-hosted, an AI endpoint with no rates set) are held by their tokens instead.
        $llm->setTokenCap($global->unpricedTokensPerPass());
        // Parked (pass_end_room): the pass keeps room for its own end, so the end-of-pass checks (the row-kind net) are never
        // refused by a cap the pass's own calls used up. Its own calls stop at the cap less it; its end gets it back.
        if (\App\Lib\Harvester\Parked::on(self::PASS_END_ROOM)) { $llm->reserveUsd(self::passEndRoom($llm->capUsd())); }
        // Every call holds its worst inside the cap before it is made (LlmMeter::hold); a page reading call that does not fit ends
        // the pass's AI, a dearer call that does not (a reconsideration) is only not made.
        $llm->endsBelow(\App\Lib\Harvester\Money\WorstCost::installed()->readingCall($global));
        // Under an allowance its spend guard holds every call's worst inside the allowance; the AI cap is its backstop.
        $llm->holdsInsideCap($this->allowanceLeft === null);
        $llm->onRecorded($this->aiTally);
        if (self::sharesCreditCap($this->runAiRate, $this->passLook)) {
            // Hosted: the run's credit limit holds the pass's AI with its pages, in credits at the account's rate.
            self::shareCreditCap($meter, $llm, $this->runAiRate, (int) ($config->budget()['max_credits'] ?? 0), \App\Lib\Harvester\Money\WorstCost::installed()->readingCall($global));
        }
        $this->lastLlm = $llm;   // so execute() can price the run's LLM usage
        $models  = $config->models();

        $catalog   = ProviderCatalog::installed();
        $this->passCosts = [$meter, $catalog];   // so execute() can say what each page and search provider was called and cost
        // One rate-limit wrapper per run: 429 back-off, per-host pacing, hosts paused for the rest of the pass.
        $http      = $this->passTransport($global);
        $this->passHttp = $http;   // so execute() can see a key that reached its monthly cap (hosted)
        $knowledge = UjeebuKnowledge::installed();
        // Hosted: the dataset's own account key, as a value from the vault, never the process environment's.
        $providerEnv = \App\Lib\Edition\Extensions::keys()->providerEnv((string) $this->passWorkspace);
        $providers = (new ProviderResolver($catalog, $http, $meter, $providerEnv, $knowledge, $global->ujeebuRouterMode()))->resolve($config->providers());
        // The country each page of the search is read from when it needs one (its host's domain, else the search's one
        // country; none when that is the page provider's default exit): sent with every page read, never a dearer proxy.
        $pageCountry = $countryOn ? self::pageCountry($config, $catalog, $providerEnv) : null;

        $scrape = new EscalatingScrapeProvider($providers->scrape, $global->scrapeEscalation(), $global->ujeebuRouterMode());

        // Pages: structured data, else the site's recipe, else markdown + LLM (never /extract).
        // One field mapper for page recipes and SERP rows (Maps places, job postings).
        // A site recipe's fields mapped onto the columns, cached by their names: the workspace's own when hosted.
        $mapper = HarvesterFactory::buildFieldMapper($global, $llm, \App\Lib\Harvester\Knowledge\KnowledgeScope::mappingsFile($this->passWorkspace));
        $reader = HarvesterFactory::buildPageReader($global, $providers, $scrape, $knowledge, $meter, $llm, $mapper,
            $examples !== null ? $examples->forRead(...) : null);
        if ($reader instanceof UjeebuPageReader) {
            $reader->useCache($this->pageCache);   // a page already read in this search is not paid for again
            $reader->useCountry($pageCountry);
            // Detail pages of a layout the reading LLM taught a recipe are read by it (rules store, a
            // leaf lock); when a check finds a recipe wrong, the values it read since its last
            // agreeing check are flagged unverified on their rows (each under its row lock).
            $this->passRecipes = $global->recipesEnabled() && $this->hostKnowledge !== null
                ? new \App\Lib\Harvester\Read\LayoutRecipes($this->hostKnowledge->rules(), $global->recipesLearnPages(), $global->recipesSpotEvery(),
                    $global->recipesMaxFailures(), null, $global->recipesExpiryDays(),
                    $this->fillStore !== null ? \App\Lib\Harvester\Service\Engine\RecipeFlags::flagger($this->fillStore) : null)
                : null;
            $reader->useRecipes($this->passRecipes);
        }
        // Per-listing page cap from harvester.yml pagination.max_pages.
        $paginator = HarvesterFactory::buildPaginator($global, $scrape);
        if ($paginator instanceof \App\Lib\Harvester\Paginate\CrawlerPaginator) { $paginator->useCountry($pageCountry); }
        $discoverer = HarvesterFactory::buildDiscoverer(
            $global,
            $providers->serp,
            $reader,
            $paginator,
            $knowledge,
            $mapper,
        );
        $discoverer->useSingleRecordExtractor($single = new SingleRecordExtractor(
            $scrape,
            new TaphraLlm($models['judge'], $llm, 'single_record'),
            $models['judge'],
            $config->schema(),
            12000,
            $config->objective(),
            implode(', ', array_map('strval', array_filter((array) ($config->sources()['location'] ?? $config->sources()['serp_location'] ?? []), 'is_scalar'))),
            $llm,
        ));
        $single->useReader($reader);
        $single->useCountry($pageCountry);
        // Enrichment phase mode (per dataset): 'off' → never fetch detail pages (listing-only);
        // anything else → 'auto' (fetch only rows missing a contact field). See RowEnricher.
        $enricher = new RowEnricher($scrape, (($config->sources()['enrich'] ?? 'auto') === 'off') ? 'off' : 'auto');
        $enricher->useCache($this->pageCache);   // its detail page reads are saved like the others
        $enricher->useCountry($pageCountry);
        $enricher->useKnowledge($knowledge);   // access policy: blocked hosts never fetched
        // Hosted: hosts Ujeebu's checks cannot reach are not read either (a private list, kept on this server; [] self-hosted).
        $unreachable = \App\Lib\Edition\Extensions::knowledge()->unreachableForPass();
        if ($unreachable !== []) {
            $discoverer->skipUnreachable($unreachable);
            $enricher->skipUnreachable($unreachable);
        }

        $orchestrator = new CampaignOrchestrator(
            $discoverer,
            new RowNormalizer($config, new ValidatorRegistry()),
            $judge = new RowJudge(new TaphraLlm($models['judge'], $llm, 'judge'), $models['judge']),
            $enricher,
            new CampaignEvaluator(new TaphraLlm($models['evaluator'], $llm, 'evaluator'), $models['evaluator']),
            $sink,
            new ArrayRunRecorder(),
            $meter,
            $config,
            // Per-dataset steering profile from applied feedback (keep/cut + guidance);
            // this is what makes each cycle actually steer. Empty on the first cycle.
            // The person's notes from the notes store beside it (the judge reads them as written), and only the rules a column of
            // the search can apply; one dropped for a column added since is back (SteeringProfile::forPass, ::onColumns).
            SteeringProfile::forPass($this->steering, $jobId, array_values(array_filter(array_map(
                static fn($f): string => is_array($f) ? (string) ($f['name'] ?? '') : (string) ($f->name ?? ''), $config->schema()), 'strlen'))),
            null,
        );
        $judge->useExamples($examples !== null ? $examples->forRows(...) : null);
        // Rate-limit waits reach the run's events, and so does what the wiring below had to say (once).
        $wiringNotices = [];
        $orchestrator->useNoticeSource(static function () use ($http, &$wiringNotices): array {
            $said = $wiringNotices;
            $wiringNotices = [];
            return array_merge($said, $http->drainNotices(), \App\Lib\Harvester\Provider\ProviderNotices::drain());
        });
        $orchestrator->pagesPerRound($global->enginePagesPerRound());
        $orchestrator->queriesPerRound($global->engineQueriesPerRound());
        $orchestrator->gapFillShare($global->gapFillMaxShare());
        // Detail pages as part of discovery on hosts whose listings leave wanted fields to them.
        $orchestrator->detailReads($global->detailLearnAfter(), $global->detailMissingShare(), $global->detailMaxPerStep(), $global->detailMaxPerHostPass());
        // Gap fill after each round: the rows' own pages, read with the same reader.
        $gapFiller = new GapFiller($reader, $knowledge);
        if ($unreachable !== []) { $gapFiller->skipUnreachable($unreachable); }   // as discovery and enrichment
        $orchestrator->useGapFiller($gapFiller);
        // The pass's accounting by tool, on every pass: what each tool cost and gave is learned for the next
        // searches of the same family of row (Knowledge\ToolOutcomes), and kept in the pass's tool trace.
        $catalog = \App\Lib\Harvester\Knowledge\ToolCatalog::installed($knowledge);
        $ownType = $config->sources()['serp_search_type'] ?? 'search';
        $ownType = strtolower((string) (is_array($ownType) ? (reset($ownType) ?: 'search') : ($ownType ?: 'search')));
        $kind = $catalog->kindOf($config->sources(), array_map(static fn($f): array => ['name' => $f->name, 'type' => $f->type], $config->schema()));
        $orchestrator->useToolLedger(new \App\Lib\Harvester\Campaign\ToolLedger(static fn(): float => $llm->usdSpent(), $kind, $ownType));
        // Parked (off until its live check passes: app/Config/parked.json): plain web search keeps its place beside any own
        // type, not only maps, on a share sized by what both gave this kind of row before (Discovery\WebBeside).
        if (\App\Lib\Harvester\Parked::on('web_beside_own_type')) {
            $orchestrator->useWebBeside(\App\Lib\Harvester\Discovery\WebBeside::forPass($catalog, $this->hostKnowledge?->rules()->toolOutcomes() ?? [],
                $config->sources(), $kind, $global->engineQueriesPerRound()));
        }
        // Parked (off until its live check passes: app/Config/parked.json): the tools are chosen and ordered for the
        // search from the tool knowledge base, and an answer engine may name candidates (Discovery\ToolPolicy).
        if (\App\Lib\Harvester\Parked::on('tool_policy')) {
            $policy = \App\Lib\Harvester\Discovery\ToolPolicy::forPass($catalog, $this->hostKnowledge?->rules()->toolOutcomes() ?? [], $config, $kind,
                \App\Lib\Account\Edition::isHosted())->roundSize($global->engineQueriesPerRound());
            $orchestrator->useToolPolicy($policy);
            $discoverer->useAnswerEngine(self::answerEngine($providers->serp), $config->objective());
            // An article-shaped row read on its own page (the catalog's /extract match): its text, author and date through /extract.
            $discoverer->useArticleReads($policy->articleReads());
        }
        // Parked (off until its live check passes: app/Config/parked.json): Ujeebu's crawl jobs as one more tool, for a
        // productive host's pages the plan's own tools do not reach, on a share of its own (Campaign\CrawlTool).
        if (self::crawlOn(\App\Lib\Harvester\Llm\ActiveLlmTape::get())) {
            $crawl = $this->crawlTool($config, $jobId, $catalog, $kind, $ownType, $meter, $providerEnv, $global);
            // Parked (planner_crawl): the crawls the approved plan asks for, started at the pass's start (CrawlTool::startPlanned).
            $crawl?->usePlanned(self::plannedCrawls((array) ($this->passPlan['body'] ?? [])));
            $orchestrator->useCrawl($crawl);
        }
        // Parked (data_apis): the data APIs the approved plan asks for (Engine\DataApi\DataApiTool), each an action of its own whose
        // records go through the pass's usual checks; off, or none planned: none.
        // A replay answers each call from the run's recording: it never waits between calls nor before a retry. Each call is priced
        // at the pass's account rate (a paid API at the customer's own plan price; none read: a paid one is not read).
        $orchestrator->useDataApis(\App\Lib\Engine\DataApi\DataApiTool::forPass((array) ($this->passPlan['body'] ?? []), $this->dataApiTransport(),
            $config->schema(), $config->sources(), $meter, null,
            \App\Lib\Harvester\Llm\ActiveLlmTape::get() instanceof \App\Lib\Harvester\Llm\LlmReplay ? static function (float $s): void {} : null,
            null, $this->passDataUse, new \App\Lib\Engine\DataApi\DataApiPrices($this->passRate ?? \App\Lib\Harvester\Money\AccountRate::known(null))));
        // Page reveals of what detail pages hide behind a click, through a scrape that takes a script.
        $orchestrator->useReveal(self::revealSetup($global, $providers, $reader, $knowledge, $llm, $meter, $this->pageCache, $this->hostKnowledge,
            static function (string $m) use (&$wiringNotices): void { $wiringNotices[] = $m; }, $this->passWorkspace, $pageCountry));
        return $orchestrator;
    }
}
