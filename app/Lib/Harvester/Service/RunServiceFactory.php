<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Credits\CreditsService;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Knowledge\{HostKnowledge, KnowledgeScope};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Planner;
use App\Lib\Harvester\Port\Default\HeuristicFeasibilityEstimator;
use App\Lib\Harvester\Port\Default\PricingCostEstimator;
use App\Lib\Harvester\Port\Default\CoverageScorer;
use App\Lib\Harvester\Port\Default\RuleSourceClassifier;
use App\Lib\Harvester\Port\{CostEstimator, FeasibilityEstimator, Scorer, SourceClassifier};
use App\Lib\Harvester\Repository\{CancellationStore, CostRepository, DatasetRepository, PlanVersionRepository, RowRepository, RowStores, RunEventRepository, RunRepository, SteeringProfileRepository};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Repository\File\FileCostRepository;
use App\Lib\Harvester\Repository\File\FileDatasetRepository;
use App\Lib\Harvester\Repository\File\FileFrontierRepository;
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Repository\File\FileRunEventRepository;
use App\Lib\Harvester\Repository\File\FileRunRepository;
use App\Lib\Harvester\Repository\File\FileSteeringProfileRepository;
use App\Lib\Harvester\Steering\{ChangeInterpreter, CycleReviewer, FeedbackInterpreter, FeedbackProposer};
use App\Lib\Notify\NotificationService;
use App\Lib\Settings\SettingsStore;

/**
 * In-process composition root for RunService.
 *
 * Usage:
 *   $svc = RunServiceFactory::fileBacked('/path/to/storage');
 *   $svc = RunServiceFactory::fileBacked('/path/to/storage', $llm); // enables draftPlan
 *
 * For tests, pass optional overrides:
 *   $svc = RunServiceFactory::fileBacked($dir, $llm, $fakeExecutor);
 *   $svc = RunServiceFactory::fileBacked($dir, $llm, null, null);  // force inline (no dispatcher)
 *   $svc = RunServiceFactory::compose(templates: $t, datasets: $d, plans: $p, runs: $r, runEvents: $e, rows: $rows, ...);  // from parts
 */
final class RunServiceFactory
{
    /**
     * Build a fully-wired RunService backed by the filesystem.
     *
     * @param string            $storageDir  Root storage directory; subdirectories are created automatically.
     * @param Llm|null          $llm         When supplied, a PlannerPlanDrafter is wired in (enables draftPlan).
     *                                       When null, draftPlan will throw (all other methods work).
     * @param RunExecutor|null  $executor    Optional executor override (for tests). When null and $llm is set,
     *                                       the real EngineRunExecutor is wired. When null and $llm is null,
     *                                       executor is left null.
     * @param RunDispatcher|false|null $dispatcher  Override for the dispatcher:
     *                                       - A RunDispatcher instance: use it.
     *                                       - false: force inline mode (no dispatcher, Plan-A behaviour).
     *                                       - null (default): wire the real SpawnRunDispatcher when $llm is set.
     * @param CancellationStore|null $cancellation  Optional cancellation store override.
     * @param DatasetSynthesizer|null $synthesizer  Optional override; when null and $llm is set, a
     *                                       ConfigDatasetSynthesizer is wired (enables createFromPrompt planning).
     * @param SearchStarter|null $searchStarter  Optional override of how prompt-created searches are planned.
     */
    public static function fileBacked(
        string $storageDir,
        ?Llm $llm = null,
        ?RunExecutor $executor = null,
        $dispatcher = null,
        ?CancellationStore $cancellation = null,
        ?DatasetSynthesizer $synthesizer = null,
        ?SearchStarter $searchStarter = null,
        ?\App\Lib\Harvester\Money\SearchMoney $money = null,
        ?PassEndDispatcher $passEnds = null,
        /** The row-kind net's check (null: its own client on the fast model, where there is an AI); a test gives one on its own fake. */
        ?\App\Lib\Harvester\Judge\KindCheck $kindCheck = null,
    ): RunService {
        $kindCheckGiven = $kindCheck;
        // ── Template store ────────────────────────────────────────────────────
        $templates = new ConfigTemplateStore();

        // ── File-backed repositories ─────────────────────────────────────────
        $datasets    = new FileDatasetRepository($storageDir . '/datasets');
        $plans       = new FilePlanVersionRepository($storageDir . '/plans');
        $runs        = new FileRunRepository($storageDir . '/runs');
        $runEvents   = new FileRunEventRepository($storageDir . '/events');
        // Each search's rows where they are kept: its SQLite file, else its JSON files (parked: row_db moves them on a write).
        $rows        = new RowStores($storageDir . '/rows');
        $costRepo    = new FileCostRepository($storageDir . '/cost');
        $steering    = new FileSteeringProfileRepository($storageDir . '/steering');

        // What searches learned about hosts: the install's, hosted each workspace's own (KnowledgeScope).
        $scope       = KnowledgeScope::inStorage($storageDir);

        // ── Default ports ─────────────────────────────────────────────────────
        $feasibility = new HeuristicFeasibilityEstimator();
        $cost        = new PricingCostEstimator();
        $scorer      = new CoverageScorer();
        $classifier  = new RuleSourceClassifier();

        // ── Optional LLM-backed drafter, feedback proposer + executor ─────────
        $drafter             = null;
        $feedbackProposer    = null;
        $feedbackInterpreter = null;
        $changeInterpreter   = null;
        $answerPrompt        = null;
        $noteSearches = null;
        $cycleReviewer       = null;
        $selfCheck           = null;
        $understander        = null;
        $kindCheck           = $kindCheckGiven;
        if ($llm !== null) {
            // Site guides (synced copy, else the bundled snapshot) for the planner and synthesizer prompts.
            $knowledge           = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed();
            $planning            = self::planningParts($llm, $storageDir, $scope, $knowledge);
            // Engine v2's searches (Engine\EngineChoice) are planned by the deciding model's source plan, v1's planner its fallback.
            $drafter             = new \App\Lib\Engine\Plan\EngineDrafter($planning->v1, $planning->v2);
            $feedbackProposer    = new FeedbackProposer($llm, \App\Lib\Harvester\Llm\Models::fast());
            // Turns applied keep/cut + guidance into a per-dataset SteeringProfile
            // that the next cycle's run consumes (closes the feedback loop).
            $feedbackInterpreter = new FeedbackInterpreter($llm, \App\Lib\Harvester\Llm\Models::fast());
            // A change to the plan in the person's words, read into what it does to the request, columns and searches (change_cards).
            $changeInterpreter   = new ChangeInterpreter($llm, \App\Lib\Harvester\Llm\Models::fast());
            // A question about the search, answered from its plan, runs, log and rows (the plan-and-data assistant).
            $answerPrompt        = new \App\Lib\Harvester\Assist\AnswerPrompt($llm, \App\Lib\Harvester\Llm\Models::fast());
            // A steering note read for the next pass's searches (parked: relation_direction).
            $noteSearches        = new \App\Lib\Harvester\Steering\NoteSearches($llm, \App\Lib\Harvester\Llm\Models::fast());
            // On-demand post-cycle review → insights + next-cycle suggestions.
            $cycleReviewer       = new CycleReviewer($llm, \App\Lib\Harvester\Llm\Models::strong());
            // After a search's first pass: at most three bounded adjustments for the next passes.
            $selfCheck           = new \App\Lib\Harvester\Steering\PassSelfCheck($llm, \App\Lib\Harvester\Llm\Models::fast());
            // Prompt-first creation: prompt → name/columns/dedup/sources (same synthesizer as harvest:init).
            $synthesizer       ??= $planning->synthesizer;
            // Understand the assignment before drafting: only used while the understand_first feature is on (Strictness::feature).
            $understander        = \App\Lib\Harvester\Understanding\Wiring::understander($llm);
            // The row-kind net at a pass end, its calls recorded under their own purpose: only used while kind_net is on (Parked).
            $kindCheck         ??= new \App\Lib\Harvester\Judge\KindCheck(new \App\Lib\Harvester\Llm\TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), null, \App\Lib\Harvester\Judge\KindCheck::PURPOSE));
        }

        // ── Executor: use override or wire the real EngineRunExecutor ─────────
        if ($executor === null && $llm !== null) {
            $executor = new EngineRunExecutor(null, $steering);
        }
        if ($executor instanceof EngineRunExecutor && $llm !== null) {
            // Engine v2's passes: what past runs remember, and the deciding model's reconsideration between batches.
            $executor->useV2(\App\Lib\Engine\Run\V2Pass::wired($storageDir, $llm));
        }

        // ── Dispatcher resolution ─────────────────────────────────────────────
        // $dispatcher === false  → inline (Plan-A); keep null
        // $dispatcher === null   → wire real SpawnRunDispatcher when llm is set
        // $dispatcher = instance → use it
        $resolvedDispatcher = null;
        if ($dispatcher === false) {
            $resolvedDispatcher = null; // force inline
        } elseif ($dispatcher instanceof RunDispatcher) {
            $resolvedDispatcher = $dispatcher;
        } elseif ($dispatcher === null && $llm !== null) {
            $binPath = dirname(__DIR__, 4) . '/bin/scourjet-run.php';
            $resolvedDispatcher = new SpawnRunDispatcher($binPath, $storageDir);
        }

        // ── Cancellation store ────────────────────────────────────────────────
        if ($cancellation === null && $llm !== null) {
            $cancellation = new FileCancellationStore($storageDir . '/cancel');
        }

        $notifier = new NotificationService(
            new SettingsStore($storageDir),
            new \App\Lib\Notify\Mailer(),
            new \App\Lib\Notify\NotificationStore($storageDir),
        );

        // Planning for prompt-created searches: a detached bin/scourjet-plan.php worker when runs are
        // spawned too (web); otherwise in-process (tests, forced inline, and no LLM — where planning
        // fails fast to stopped/llm_unavailable instead of leaving a worker that can't start).
        $global = RunQueries::loadConfig();
        return self::compose(
            templates:           $templates,
            datasets:            $datasets,
            plans:               $plans,
            drafter:             $drafter,
            feasibility:         $feasibility,
            cost:                $cost,
            runs:                $runs,
            runEvents:           $runEvents,
            rows:                $rows,
            scorer:              $scorer,
            classifier:          $classifier,
            executor:            $executor,
            costRepo:            $costRepo,
            feedbackProposer:    $feedbackProposer,
            feedbackInterpreter: $feedbackInterpreter,
            changeInterpreter:   $changeInterpreter,
            answerPrompt:        $answerPrompt,
            noteSearches:        $noteSearches,
            steering:            $steering,
            dispatcher:          $resolvedDispatcher,
            cancellation:        $cancellation,
            notifier:            $notifier,
            cycleReviewer:       $cycleReviewer,
            selfCheck:           $selfCheck,
            synthesizer:         $synthesizer,
            // Search and record locks; the record lock is short and never waits on a search.
            lockDir:             $storageDir . '/locks',
            // CreditsService::peek is cache-only, so the out-of-credits rule never hits the network.
            credits:             new CreditsService(null, null, $storageDir),
            // Each search's frontier in its own file, apart from the dataset record.
            frontiers:           new FileFrontierRepository($storageDir . '/frontier'),
            // What searches learned about hosts (fields held on detail pages, credits per page), for the later searches
            // of the install; hosted, of the workspace, with only how hosts' pages are fetched shared by all (KnowledgeScope).
            knowledge:           $scope,
            // The pages each search reads, saved on this server so none is paid for twice.
            pageCache:           new PageCacheService($storageDir . '/cache', $global->cacheTtlDays(), $global->cacheMaxMb(), $global->cacheMaxTotalMb(), $global->cacheDeleteAfterDays()),
            config:              $global,
            settings:            new SettingsStore($storageDir),
            searchStarter:       $searchStarter ?? ($resolvedDispatcher instanceof SpawnRunDispatcher
                ? new SpawnSearchStarter(dirname(__DIR__, 4) . '/bin/scourjet-plan.php', $storageDir)
                : null),
            // Every pass's LLM calls, recorded for bin/replay-run.php (llm.record).
            llmLogDir:           $storageDir . '/llm-log',
            // Every keep/cut and cell mark as a labelled example, one file per workspace.
            labels:              new \App\Lib\Harvester\Feedback\LabelStore($storageDir . '/labels'),
            // The limits on passes running at once, when harvester.yml or the environment sets one.
            understander:        $understander,
            kindCheck:           $kindCheck,
            slots:               PassSlots::fromConfig($global, $storageDir,
                static function (string $id) use ($datasets): ?string { try { return $datasets->find($id)?->workspaceId; } catch (\Throwable) { return null; } }),
            // The spend guards of searches with an allowance (none today but API searches), and their rate: hosted, the account's.
            money:               $money ?? self::money($storageDir),
            // Each pass's AI dollars after each of its calls, for a stop from another process to bill from.
            aiTallyDir:          $storageDir . '/ai-tally',
            // A stopped pass's end-of-pass filters (and an orphan's) in a process of their own when passes run in workers.
            passEnds:            $passEnds ?? ($resolvedDispatcher instanceof SpawnRunDispatcher
                ? new SpawnPassEndDispatcher(dirname(__DIR__, 4) . '/bin/scourjet-pass-end.php', $storageDir) : null),
            // Refresh sessions' snapshots, tapes, change sets and value history (the parked refresh_core).
            refreshDir:          $storageDir . '/refresh',
            // Each search's storage, measured again once a pass of it ends (Usage, Storage).
            storageMeter:        \App\Lib\Harvester\Service\Usage\StorageMeter::inStorage($storageDir, $global),
            // Delete removes every file of the search (the privacy notice), keeping its usage as numbers for Usage.
            purge:               new Retention\SearchPurge($storageDir),
            deletedSearches:     new \App\Lib\Harvester\Service\Usage\DeletedSearches($storageDir),
            // Start over keeps a copy of what it deletes first, so a wrong click can be put back.
            startOverCopies:     new Retention\StartOverCopies($storageDir),
        );
    }

    /**
     * The parts a new search is planned with on $llm: the setup's synthesizer, v1's drafter and engine v2's source plan, each
     * reading the productive sources and search types of the search's workspace ($scope) and the site guides ($knowledge).
     * The source plan is drafted on the deciding model, with v1's drafter as its fallback, the memory of past runs (v2's own,
     * and what v1's searches of the workspace learned about sites, read from the same scope), and the plan review's reviewed
     * fixes of similar requests as examples. The plan review (bin/plan-review.php) plans with these.
     */
    public static function planningParts(Llm $llm, string $storageDir, ?KnowledgeScope $scope = null,
        ?\App\Lib\Harvester\Knowledge\UjeebuKnowledge $knowledge = null): PlanningParts
    {
        $scope ??= KnowledgeScope::inStorage($storageDir);
        $knowledge ??= \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed();
        // The drafter and the synthesizer read the productive sources and search types of the search's workspace.
        $v1 = new PlannerPlanDrafter(new Planner($llm, \App\Lib\Harvester\Llm\Models::fast(), $knowledge), $knowledge, $scope);
        $v2 = new \App\Lib\Engine\Plan\SourcePlanDrafter(
            \App\Lib\Engine\DecidingModel::client($llm, \App\Lib\Engine\Plan\SourcePlanDrafter::PURPOSE), \App\Lib\Engine\DecidingModel::name(),
            $v1, \App\Lib\Engine\Plan\Arsenal::installed($knowledge),
            new \App\Lib\Engine\Memory\CompositeSourceMemory(\App\Lib\Engine\Memory\SourceMap::inStorage($storageDir),
                new \App\Lib\Engine\Memory\LearnedSites(static fn(\App\Lib\Harvester\Domain\Dataset $d): \App\Lib\Harvester\Knowledge\HostKnowledge => $scope->forDataset($d))),
            \App\Lib\Engine\Review\ReviewExamples::in($storageDir), $storageDir,
            // What earlier searches measured of reading hosts' pages (parked read_failure_feedback).
            \App\Lib\Engine\Access\ReadFeedback::on() ? \App\Lib\Engine\Access\ReadFacts::inStorage($storageDir) : null,
            // The playbook's parts (parked playbook_parts).
            \App\Lib\Engine\Plan\Playbook\Playbooks::on() ? \App\Lib\Engine\Plan\Playbook\Playbooks::installed() : null,
            // A quick first answer to each request (parked scout_answer: the stored answers SJ_SCOUT_ANSWER names; none: null).
            \App\Lib\Engine\Scout\Scout::source());
        $synthesizer = new ConfigDatasetSynthesizer(
            new \App\Lib\Harvester\ConfigSynthesizer(\App\Lib\Harvester\Llm\RoleModels::forSynthesizer($llm), \App\Lib\Harvester\Llm\Models::strong()),
            dirname(__DIR__, 3) . '/Config',
            $knowledge,
            $scope,
        );
        return new PlanningParts($synthesizer, $v1, $v2);
    }

    /**
     * The spend guards of searches with an allowance, under $storageDir. Hosted: the account's rate (its balance)
     * and the key ledger in the engine (a search an API key made reserves its passes on that key's budget, read
     * from the key store). Self-hosted: no rate and no key budget, so no search starts a guarded pass.
     */
    public static function money(string $storageDir): \App\Lib\Harvester\Money\SearchMoney
    {
        if (!\App\Lib\Account\Edition::isHosted()) { return new \App\Lib\Harvester\Money\SearchMoney($storageDir); }
        return new \App\Lib\Harvester\Money\SearchMoney($storageDir, new \App\Lib\Edition\ByEdition\CreditRatesByEdition(),
            budgets: new \App\Lib\Edition\ByEdition\PassBudgetsByEdition());
    }

    /**
     * Build a complete RunService from its parts: every service it delegates to is constructed
     * here, once, with all it needs. Call it with named arguments: the repositories a run needs
     * are required; the LLM-backed ports, the executor, the dispatcher and the rest are optional
     * features, given by name.
     *
     * Without $lockDir there is no search loop and no cross-process record lock (tests); without
     * $searchStarter, prompt-created searches are planned in this process; without $settings
     * there are no LLM budget gates.
     */
    public static function compose(
        TemplateStore $templates,
        DatasetRepository $datasets,
        PlanVersionRepository $plans,
        RunRepository $runs,
        RunEventRepository $runEvents,
        RowRepository $rows,
        ?PlanDrafter $drafter = null,
        ?FeasibilityEstimator $feasibility = null,
        ?CostEstimator $cost = null,
        ?Scorer $scorer = null,
        ?SourceClassifier $classifier = null,
        ?RunExecutor $executor = null,
        ?CostRepository $costRepo = null,
        ?FeedbackProposer $feedbackProposer = null,
        ?FeedbackInterpreter $feedbackInterpreter = null,
        ?SteeringProfileRepository $steering = null,
        ?RunDispatcher $dispatcher = null,
        ?CancellationStore $cancellation = null,
        ?NotificationService $notifier = null,
        ?CycleReviewer $cycleReviewer = null,
        ?\App\Lib\Harvester\Steering\PassSelfCheck $selfCheck = null,
        ?DatasetSynthesizer $synthesizer = null,
        ?string $lockDir = null,
        ?CreditsService $credits = null,
        ?FileFrontierRepository $frontiers = null,
        ?HostKnowledge $hostKnowledge = null,
        ?PageCacheService $pageCache = null,
        ?HarvesterConfig $config = null,
        ?SettingsStore $settings = null,
        ?SearchStarter $searchStarter = null,
        ?string $llmLogDir = null,
        ?\App\Lib\Harvester\Feedback\LabelStore $labels = null,
        ?PassSlots $slots = null,
        ?\App\Lib\Harvester\Understanding\Understander $understander = null,
        ?\App\Lib\Harvester\Judge\KindCheck $kindCheck = null,
        ?\App\Lib\Harvester\Money\SearchMoney $money = null,
        ?string $aiTallyDir = null,
        ?PassEndDispatcher $passEnds = null,
        ?\App\Lib\Harvester\Steering\NoteSearches $noteSearches = null,
        ?KnowledgeScope $knowledge = null,
        ?ChangeInterpreter $changeInterpreter = null,
        ?\App\Lib\Harvester\Assist\AnswerPrompt $answerPrompt = null,
        ?string $refreshDir = null,
        ?\App\Lib\Harvester\Service\Usage\StorageMeter $storageMeter = null,
        ?Retention\SearchPurge $purge = null,
        ?\App\Lib\Harvester\Service\Usage\DeletedSearches $deletedSearches = null,
        ?Retention\StartOverCopies $startOverCopies = null,
    ): RunService {
        // SearchLoop and the in-process starter drive the service they are part of, so they reach
        // it through this resolver, bound once the service exists (below).
        $svc = null;
        $service = static function () use (&$svc): RunService { return $svc; };

        // Whose host knowledge each search reads and writes: given, else the one store of $hostKnowledge for every
        // workspace. Hosted, the marks' facts are written to the marking workspace's own (ReviewWorkflow): the objects
        // below are only their shape, over a store kept in memory, never the install's file.
        $knowledge     ??= KnowledgeScope::single($hostKnowledge ?? new HostKnowledge(null));
        $hostKnowledge   = $knowledge->perWorkspace() ? new HostKnowledge(null) : $knowledge->of('default');
        $pageCache     ??= new PageCacheService();
        $loop    = $lockDir !== null ? new SearchLoop($service, $lockDir, $credits, $slots, $settings, $money, $storageMeter) : null;
        // Every change of a search's state reaches the notifications: one that asked for a decision
        // the search no longer waits on resolves itself (NotificationService::searchChanged).
        $records = new DatasetRecords($templates, $datasets, $rows, $runs, $lockDir, $notifier !== null ? $notifier->searchChanged(...) : null);
        // A v2 pass's reconsideration keeps its suggestions on the search, as cards for the person (parked: reconsider_cards).
        if ($executor instanceof EngineRunExecutor) { $executor->useSuggestions(new \App\Lib\Engine\Run\Suggestions($records)); }
        $journal = new RunJournal($datasets, $runs, $runEvents, $notifier);
        $ledger  = new BudgetLedger($costRepo, $runs, $journal);
        $front   = new FrontierService($frontiers ?? new FileFrontierRepository(null), $records);
        $rowSvc  = new Rows($rows, $runs, $records, $front);
        $budget  = $settings !== null ? new LlmBudget($records, $ledger, $settings, null, LlmBudget::policySpend(),
            $deletedSearches !== null ? $deletedSearches->ids(...) : null) : null;
        // Each planning step's AI, charged to the search when the step is done (hosted its own debit; self-hosted its line).
        $planningCharge = new PlanningCharge($records, $ledger, new \App\Lib\Edition\ByEdition\ActionDebitsByEdition(planning: true), $money);
        $planner = new PlanWorkflow($templates, $records, $plans, $runs,
            $feasibility ?? new HeuristicFeasibilityEstimator(), $cost ?? new PricingCostEstimator(),
            $searchStarter ?? new InlineSearchStarter($service), $drafter, $synthesizer, $loop, $understander, $money, $runEvents,
            new ReplanSnapshot($records, $plans, $runEvents, $steering), $planningCharge);
        $config ??= RunQueries::loadConfig();
        // Each run's LLM calls, search answers and start state recorded under $llmLogDir
        // (harvester.yml llm.record), for an exact offline replay; removed with the rows or the dataset.
        $llmLog = $llmLogDir !== null ? \App\Lib\Harvester\Llm\LlmLog::fromConfig($config, $llmLogDir) : null;
        // Marks are labels (per workspace); the site facts they agree on go to the host knowledge.
        $labels ??= new \App\Lib\Harvester\Feedback\LabelStore(null);
        $markFacts = new \App\Lib\Harvester\Feedback\MarkFacts($labels, new \App\Lib\Harvester\Feedback\HostKnowledgeFacts($hostKnowledge));
        // The debits of a person's actions outside a pass (hosted; self-hosted they record none): the actions' and the content checks'.
        $debits  = new \App\Lib\Edition\ByEdition\ActionDebitsByEdition();
        // The AI a person's actions use outside a pass (steering, the review, feedback, the marks' reading): gated, metered, billed.
        $actions = new AiActions($records, $ledger, $debits, $budget, $money, $lockDir);
        // The engine's strategy changes as the person's proposals (parked: strategy_approval).
        $proposals = new StrategyProposals($records, $planner, $front, $steering, $runs);
        $review  = new ReviewWorkflow($records, $rowSvc, $runs, $planner, $front, $pageCache, $loop, $budget,
            $feedbackProposer, $feedbackInterpreter, $steering, $cycleReviewer, $llmLog, $labels, $markFacts,
            new \App\Lib\Harvester\Knowledge\RecipeMarks($hostKnowledge->rules(), $config->recipesDropAfterMarks(), $config->recipesExpiryDays()),
            $hostKnowledge->rules(), $actions, $noteSearches, $proposals, $knowledge);
        $relevance = new RelevanceCuts($records, $rowSvc, $front, $pageCache, $kindCheck);
        // A search planned again after its first look: the look's rows judged again under the new plan's checks.
        $planner->useLookJudge(new LookJudge($records, $rowSvc, $relevance));
        // Without an LLM the self-check still takes its findings as they are (no new searches).
        $check = new SelfCheck($records, $rowSvc, $planner, $front, $selfCheck ?? new \App\Lib\Harvester\Steering\PassSelfCheck(), $budget, $ledger, $steering, $proposals);
        // Refresh sessions (the parked refresh_core): what each one's passes read and saw, and the changes told when it ends; the
        // bell says them (in-app only).
        $refresh = $refreshDir !== null ? new \App\Lib\Harvester\Refresh\RefreshSessions(new \App\Lib\Harvester\Refresh\RefreshStore($refreshDir), $records, $rowSvc,
            $notifier !== null ? static function (\App\Lib\Harvester\Domain\Dataset $ds, string $title, string $line) use ($notifier): void { $notifier->notice($ds->toArray(), $title, $line); } : null) : null;
        // A deleted search's usage, kept as numbers before its files go (Usage, the month's AI budget).
        $beforeDelete = $deletedSearches !== null
            ? static function (\App\Lib\Harvester\Domain\Dataset $ds, array $dsRuns) use ($service, $deletedSearches): void { $deletedSearches->keep($service(), $ds, $dsRuns); }
            : null;
        $coordinator = new RunCoordinator($records, $rowSvc, $planner, $review, $journal, $ledger, $front, $pageCache, $knowledge,
            $runs, $runEvents, $executor, $dispatcher, $cancellation, $costRepo, $scorer, $classifier, $notifier, $loop, $relevance, $check, $llmLog, $labels, $money,
            $aiTallyDir !== null ? new \App\Lib\Harvester\Service\Pass\PassAiTally($aiTallyDir) : null, $passEnds, $refresh, $purge, $beforeDelete, $startOverCopies);
        // A change to the plan read in the person's words: with the planning before the first pass, an action after it.
        $changes = $changeInterpreter !== null ? new ChangeReader($records, $planner, $actions, $changeInterpreter) : null;
        // A question about the search, answered as an action of its own (kind answer).
        $answers = $answerPrompt !== null ? new QuestionAnswers($actions, $answerPrompt) : null;
        $queries = new RunQueries($templates);
        // The credit limits' count of a finish (hosted the AI too), as the search loop counts them.
        $estimates = new Estimates($config, $records, $rowSvc, $front, $knowledge, $pageCache, $journal, $ledger,
            static fn(\App\Lib\Harvester\Domain\Dataset $ds): Spend\LimitCredits => $loop?->limitCredits($ds) ?? Spend\LimitCredits::of($ds, $money));

        return $svc = new RunService($records, $rowSvc, $planner, $review, $coordinator, $journal, $ledger, $queries, $estimates,
            new ExportService($records, $rowSvc, $settings), $front, $pageCache, $knowledge, new PolicySpend($records, $ledger, $debits, $planningCharge),
            $loop, $budget, $relevance, $check, $proposals, $changes, new PlanChangeWriter($records, $planner, $runs, $coordinator), $answers, $planningCharge, $refresh);
    }
}
