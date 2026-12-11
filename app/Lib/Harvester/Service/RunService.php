<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{CostLedger, Dataset, DatasetRow, FeedbackDraft, PlanVersion, Run, SearchState, WorkspaceContext};
use App\Lib\Harvester\Frontier\FrontierStore;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Settings\SettingsStore;

/**
 * The controllers' one entry point to the engine. Each call goes to the service that owns the
 * work; RunServiceFactory builds them all, complete, and this facade over them.
 *
 * Locks, each with one owner: the search lock (SearchLoop, taken by RunCoordinator and the
 * workflows), the record lock (DatasetRecords), the row lock (RowLock, the row stores), the frontier
 * lock (FileFrontierRepository) and the host-knowledge lock (HostKnowledge, a leaf). The order is
 * search, then record; nothing is locked inside the record lock (LockOrder checks it).
 */
final class RunService
{
    /** A planning worker that has not begun the search after this long is presumed dead. */
    public const PLANNING_STALE_SEC = PlanWorkflow::PLANNING_STALE_SEC;
    /** Longest keep/cut reason kept, in characters. */
    public const REASON_MAX = ReviewWorkflow::REASON_MAX;
    /** Credits per page read when nothing measured any. */
    public const DEFAULT_CREDITS_PER_PAGE = Estimates::DEFAULT_CREDITS_PER_PAGE;
    /** The reading LLM's cost of one record read, in USD. */
    public const LLM_USD_PER_READ = BudgetLedger::LLM_USD_PER_READ;

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly PlanWorkflow $plans,
        private readonly ReviewWorkflow $review,
        private readonly RunCoordinator $coordinator,
        private readonly RunJournal $journal,
        private readonly BudgetLedger $ledger,
        private readonly RunQueries $queries,
        private readonly Estimates $estimates,
        private readonly ExportService $exports,
        private readonly FrontierService $frontiers,
        private readonly PageCacheService $pageCaches,
        HostKnowledge|\App\Lib\Harvester\Knowledge\KnowledgeScope $hostKnowledge,
        /** Who pays for an allowed content check (a planning step before the first pass, as Assistant after). */
        private readonly PolicySpend $policySpend,
        private readonly ?SearchLoop $searchLoop = null,
        private readonly ?LlmBudget $llmBudget = null,
        private readonly ?RelevanceCuts $relevance = null,
        private readonly ?SelfCheck $selfCheck = null,
        private readonly ?StrategyProposals $proposals = null,
        /** A change to the plan read in the person's words (null: no AI, nothing is read). */
        private readonly ?ChangeReader $changes = null,
        /** Writes an applied change, never while a run goes on (null: none can be applied). */
        private readonly ?PlanChangeWriter $changeWriter = null,
        /** A question about a search answered in one AI call (null: no AI, no answers). */
        private readonly ?QuestionAnswers $answers = null,
        /** Where each planning step is charged (null: over these records and ledger, no key budgets). */
        ?PlanningCharge $planningCharge = null,
        /** Refresh sessions (the parked refresh_core): their change sets and value history; null: none kept. */
        private readonly ?\App\Lib\Harvester\Refresh\RefreshSessions $refresh = null,
    ) {
        $this->planningCharge = $planningCharge ?? new PlanningCharge($records, $ledger);
        $this->knowledge = $hostKnowledge instanceof \App\Lib\Harvester\Knowledge\KnowledgeScope ? $hostKnowledge
            : \App\Lib\Harvester\Knowledge\KnowledgeScope::single($hostKnowledge);
    }

    /** Whose host knowledge each search reads and writes. */
    private readonly \App\Lib\Harvester\Knowledge\KnowledgeScope $knowledge;

    /**
     * Refresh sessions (the parked refresh_core: Refresh\RefreshSessions): their change sets, the value history and the
     * restores; null when the service keeps none (composed without a refresh folder).
     */
    public function refresh(): ?\App\Lib\Harvester\Refresh\RefreshSessions { return $this->refresh; }

    private readonly PlanningCharge $planningCharge;

    private ?\App\Lib\Engine\Run\Suggestions $suggestions = null;

    /** An engine v2 search's reconsideration suggestions, as cards (the parked reconsider_cards). */
    public function suggestions(): \App\Lib\Engine\Run\Suggestions
    {
        return $this->suggestions ??= new \App\Lib\Engine\Run\Suggestions($this->records);
    }

    /** The person's answer to one suggestion: accept, reject or undo (Suggestions::answer). False when it changed nothing. */
    public function answerSuggestion(string $datasetId, string $id, string $answer): bool
    {
        return $this->suggestions()->answer($datasetId, $id, $answer);
    }

    /** The strategy changes waiting for the person (strategy_approval): each with its id, label and reason. @return list<array<string,mixed>> */
    public function openProposals(string $datasetId): array { return $this->proposals?->open($datasetId) ?? []; }

    /**
     * Accept and skip the strategy changes waiting for the person: ids, or ['all']. An accepted one applies now, a skipped
     * one never does. @param list<string> $accept @param list<string> $skip @return array{accepted: list<string>, skipped: list<string>}
     */
    public function answerProposals(string $datasetId, array $accept, array $skip = []): array
    {
        $answered = $this->proposals?->answer($datasetId, $accept, $skip) ?? ['accepted' => [], 'skipped' => []];
        // A search waiting on its plan-ready card is priced again for the plan as it is now (an applied change's).
        if ($answered['accepted'] !== []) {
            try { $this->repriceReview($datasetId); } catch (\Throwable $e) { error_log('SJ proposals: the estimate of ' . $datasetId . ': ' . $e->getMessage()); }
        }
        return $answered;
    }

    // ─── Collaborators the controllers and workers reach through the service ─

    public function searchLoop(): ?SearchLoop { return $this->searchLoop; }

    /** Where a question about a search is answered (Assist\PlanDataAssistant), null without an AI. */
    public function answers(): ?QuestionAnswers { return $this->answers; }

    public function searchStarter(): ?SearchStarter { return $this->plans->searchStarter(); }

    public function llmBudget(): ?LlmBudget { return $this->llmBudget; }

    /** The monthly LLM budget gates, read against $settings. */
    public function llmBudgetFor(SettingsStore $settings): LlmBudget { return new LlmBudget($this->records, $this->ledger, $settings, null, LlmBudget::policySpend(), \App\Lib\Harvester\Service\Usage\DeletedSearches::installed()->ids(...)); }

    /** What searches learned about hosts, kept across the searches of the install (hosted: of $workspaceId, KnowledgeScope). */
    public function hostKnowledge(string $workspaceId = 'default'): HostKnowledge { return $this->knowledge->of($workspaceId); }

    /** Days a saved page stays fresh unless a search's Limits set their own. */
    public function pageCacheTtlDays(): int { return $this->pageCaches->ttlDays(); }

    /** The dataset's saved pages as its current search reads them (null when pages aren't saved). */
    public function pageCache(Dataset $ds): ?PageCache { return $this->pageCaches->pageCache($ds); }

    // ─── Dataset records (DatasetRecords) ────────────────────────────────────

    public function createDataset(WorkspaceContext $w, string $templateKey, string $objective, ?string $name = null, array $providers = []): Dataset
    {
        $v = $this->checkPersonText('create', ['prompt' => $objective, 'template_hint' => $templateKey], null, ['workspace' => $w->id]);
        $ds = $this->records->create($w, $templateKey, $objective, $name, $providers);
        $this->payForCheck($ds->id, $v);
        return $ds;
    }

    /** @param array<int,array{name:string,type:string,required:bool}> $schema */
    public function createCustomDataset(WorkspaceContext $w, string $objective, array $schema, array $sources = [], array $providers = [], ?string $name = null): Dataset
    {
        $v = $this->checkPersonText('create', ['prompt' => $objective] + PersonEdits::columnText($schema), null, ['workspace' => $w->id]);
        $ds = $this->records->createCustom($w, $objective, $schema, $sources, $providers, $name);
        $this->payForCheck($ds->id, $v);
        return $ds;
    }

    public function datasets(WorkspaceContext $w): array { return $this->records->all($w); }

    public function getDataset(string $id): Dataset { return $this->records->get($id); }

    /** True when the dataset's record exists (even if it cannot currently be read). */
    public function datasetExists(string $id): bool { return $this->records->exists($id); }

    /**
     * Re-read the record under its lock and change only $patch's keys. A change to text a person wrote (the request, the
     * columns' names and descriptions, the sites to skip: PersonEdits) is checked first (the content check), and nothing is
     * saved when it is refused.
     */
    public function updateDataset(string $id, array $patch): Dataset
    {
        if (PersonEdits::touches($patch)) {
            $ds = $this->records->get($id);
            $changed = PersonEdits::changed($ds, $patch);
            if (isset($changed['request'])) { self::assertRequestLength('edit', (string) $changed['request']); }   // Setup's request: as Home's
            if ($changed !== []) { $this->checkPersonText('edit', $changed, $ds); }
        }
        return $this->records->update($id, $patch);
    }

    /**
     * The longest request a search takes from Home or Setup: the content check's own max_chars (12,000), whether or not the
     * check runs. Longer is refused before anything is asked, saying that limit (ContentRefused::TOO_LONG). The API keeps its
     * own, shorter limit (ApiLimits prompt_chars), checked before it gets here. @throws \App\Lib\Harvester\Policy\ContentRefused
     */
    public static function assertRequestLength(string $surface, string $request): void
    {
        $max = (int) \App\Lib\Harvester\Policy\PolicyRules::load()->setting('max_chars', 12000);
        if (mb_strlen(trim($request)) > $max) {
            throw new \App\Lib\Harvester\Policy\ContentRefused($surface, \App\Lib\Harvester\Policy\ContentRefused::TOO_LONG, null, $max);
        }
    }

    /**
     * @param callable(Dataset):array $patch quick, and takes no lock. A patch that changes text a person wrote (PersonEdits)
     * is checked outside the record lock (the content check calls the AI), then made: the same text is not checked twice.
     */
    public function patchDataset(string $id, callable $patch): Dataset
    {
        $checked = null;
        for ($try = 0; ; $try++) {
            try {
                return $this->records->patch($id, static function (Dataset $d) use ($patch, &$checked): array {
                    $p = $patch($d);
                    if (PersonEdits::touches($p) && ($changed = PersonEdits::changed($d, $p)) !== [] && $changed !== $checked) {
                        throw new PendingCheck($changed);
                    }
                    return $p;
                });
            } catch (PendingCheck $pending) {
                if ($try >= 2) { throw new \RuntimeException('The change kept changing while it was checked: try again.'); }
                $this->checkPersonText('edit', $pending->text, $this->records->get($id));
                $checked = $pending->text;
            }
        }
    }

    /** Delete a dataset, stopping its search first (see RunCoordinator::deleteDataset). */
    public function deleteDataset(string $id): void { $this->coordinator->deleteDataset($id); }

    /** Delete what the search found and learned, keep the search, run its first pass again (RunCoordinator::startOver). */
    public function startOver(string $id, string $user = 'local'): SearchState { return $this->coordinator->startOver($id, $user); }

    /** Stop the pass running now, then start over (RunCoordinator::stopAndStartOver): a change saved while it ran, applied from scratch. */
    public function stopAndStartOver(string $id, string $user = 'local'): SearchState { return $this->coordinator->stopAndStartOver($id, $user); }

    /** RunCoordinator::keepCopy: what a wipe is about to delete, kept first. @throws StartOverRefused no_copy */
    public function keepCopy(string $id, string $by): ?string { return $this->coordinator->keepCopy($id, $by); }

    // ─── Rows (Rows) ──────────────────────────────────────────────────────────

    /** Row ids sort in arrival order. */
    public static function newRowId(): string { return Rows::newRowId(); }

    /** @see Rows::fieldSourcesFor */
    public static function fieldSourcesFor(array $fields, array $seen): array { return Rows::fieldSourcesFor($fields, $seen); }

    /** Change an existing row in place, under the row lock (see Rows::updateRow). */
    public function updateRow(string $datasetId, string $rowId, callable $change): ?DatasetRow { return $this->rows->updateRow($datasetId, $rowId, $change); }

    /** A person's mark on a row, in place under the row lock with no row rev, on the row it became when merged (Rows::markRow). */
    public function markRow(string $datasetId, string $rowId, callable $change): ?DatasetRow { return $this->rows->markRow($datasetId, $rowId, $change); }

    /**
     * Row $rowId of $datasetId, or the row it became when merged since, as rows() gives it (judged now: Rows::checked);
     * null when there is none.
     */
    public function row(string $datasetId, string $rowId): ?DatasetRow
    {
        $r = $this->rows->find($datasetId, $this->rows->resolveId($datasetId, $rowId));
        return $r !== null && $r->datasetId === $datasetId ? $this->rows->checked($datasetId, [$r])[0] : null;
    }

    /** The dataset's row rev, the workbook stream's update cursor. */
    public function rowRev(string $datasetId): int { return $this->rows->rowRev($datasetId); }

    public function visibleRowCount(string $datasetId): int { return $this->rows->visibleCount($datasetId); }

    /** How many of the rows in the table are confirmed (RowConfirmation): what the default export, a share link and the API give. */
    public function confirmedRowCount(string $datasetId): int { return $this->rows->confirmedCount($datasetId); }

    public function rows(string $datasetId, array $filters = []): array { return $this->rows->rows($datasetId, $filters); }

    /** A search's rows with the data their API's terms let expire taken out (Engine\DataApi\ValueExpiry::sweep): how many rows changed. */
    public function expireValues(string $datasetId, ?int $now = null): int
    {
        return \App\Lib\Engine\DataApi\ValueExpiry::sweep($this->rows, $datasetId, $now ?? \App\Lib\Clock::now());
    }

    /** When the first value of a search's rows expires under its data API's terms (ISO 8601; null: none), for a refresh to read it before. */
    public function nextValueExpiry(string $datasetId): ?string
    {
        return \App\Lib\Engine\DataApi\ValueExpiry::nextExpiry($this->rows, $datasetId);
    }

    /**
     * Fold stored row $mergedId into $keepId; user marks decide which survives or keep them
     * apart (Rows::mergeRows).
     *
     * @param string|null $outcome set to 'merged', 'noted' or 'missing'
     */
    public function mergeRows(string $datasetId, string $keepId, string $mergedId, ?string &$outcome = null): ?DatasetRow
    {
        return $this->rows->mergeRows($datasetId, $keepId, $mergedId, $outcome);
    }

    /** The row a merged row became (its id when it was never merged). */
    public function resolveRowId(string $datasetId, string $rowId): string { return $this->rows->resolveId($datasetId, $rowId); }

    /**
     * Find the stored rows that are one entity and, unless $dryRun, merge them (Rematch::run).
     * Local work: no credits. $models false: the rules' merges alone, never a wait on the models sidecar (a page's request).
     */
    public function rematch(string $datasetId, bool $dryRun = true, bool $models = true): array
    {
        return (new Rematch($this->rows, $this->records, RunQueries::loadConfig()->entityGenericTokens()))->run($datasetId, $dryRun, null, $models);
    }

    /**
     * Merge exactly these previewed [keep, merged] pairs, each re-validated against a fresh plan:
     * a pair no longer planned (rows changed, marked or merged meanwhile) is skipped (Rematch::run).
     *
     * @param list<array{0: string, 1: string}> $pairs
     * @param bool $models false: re-validated against the rules' plan alone (the preview a page showed), no sidecar call
     */
    public function mergeDuplicatePairs(string $datasetId, array $pairs, bool $models = true): array
    {
        return (new Rematch($this->rows, $this->records, RunQueries::loadConfig()->entityGenericTokens()))->run($datasetId, false, $pairs, $models);
    }

    /**
     * Merge these likely pairs (LikelyDuplicates: one website, one street address, which the rules keep apart) the person
     * chose to merge from Review, each checked against the rows as they stand now: a pair no longer likely (a row cut, merged
     * or changed meanwhile, the pair dismissed) is skipped. The marks decide which row survives, or keep the two apart
     * (Rows::mergeRows). The pairs answered leave the duplicates line.
     *
     * @param list<array{0: string, 1: string}> $pairs
     * @return array{merged: int, skipped: int}
     */
    public function mergeLikelyPairs(string $datasetId, array $pairs): array
    {
        $checks = $this->duplicateCheck();
        $now = [];
        foreach ($checks->likely($datasetId, []) as $p) { $now[DuplicateCheck::pairKey($p[0], $p[1])] = true; }
        $merged = 0;
        $skipped = 0;
        foreach ($pairs as $p) {
            [$a, $b] = [(string) ($p[0] ?? ''), (string) ($p[1] ?? '')];
            if (!isset($now[DuplicateCheck::pairKey($a, $b)])) { $skipped++; continue; }
            $this->rows->mergeRows($datasetId, $a, $b, $outcome);
            $outcome === 'merged' ? $merged++ : $skipped++;
        }
        $checks->likelyAnswered($datasetId, $pairs);
        return ['merged' => $merged, 'skipped' => $skipped];
    }

    /** The look for duplicates after each pass, and what Review does with its pairs (DuplicateCheck). */
    public function duplicateCheck(): DuplicateCheck
    {
        return new DuplicateCheck($this->rows, $this->records, RunQueries::loadConfig()->entityGenericTokens());
    }

    /** @return array<string, array{merged_into: string, rev: int, cycle: int}> rows a merge removed, by id */
    public function tombstones(string $datasetId): array { return $this->rows->tombstones($datasetId); }

    /** Rows that would count as duplicates under the dedup key $spec. */
    public function dedupCollisions(string $datasetId, array $spec): int { return $this->rows->dedupCollisions($datasetId, $spec); }

    /** The Sources view: each host, its rows and how it is doing. */
    public function sourcesFor(string $datasetId): array { return $this->rows->sourcesFor($datasetId); }

    // ─── Planning (PlanWorkflow) ──────────────────────────────────────────────

    /**
     * Create a dataset from a plain prompt and start planning its search. The person's text (the request, its columns,
     * the template hint and the location) goes through the content check first (Policy\ContentChecks: it allows
     * everything until the content policy is built); a refusal (Policy\ContentRefused) saves and plans nothing.
     *
     * @param bool $review the plan-ready card before the first pass (false: the operator's scripted runs)
     * @param ?string $location a place the caller gave (the API): kept over the synthesized sources, and a labelled line for the synthesizer
     * @param array<string, mixed> $origin who made it when it was not the UI (Dataset::$origin)
     */
    public function createFromPrompt(WorkspaceContext $w, string $prompt, ?string $templateHint = null, array $limits = [], array $columns = [], bool $review = true,
        ?string $location = null, array $origin = []): Dataset
    {
        self::assertRequestLength('create', $prompt);
        $text = self::createText($prompt, $columns, $templateHint, $location);
        $key = self::createKey($w, $text);
        if (array_key_exists($key, $this->prechecked)) {
            // Checked already in this request (checkNewSearch: the API checks before it takes its locks): that verdict, once.
            [$v, $dsId] = $this->prechecked[$key];
            unset($this->prechecked[$key]);
        } else {
            // The new search's id is made first, so the check's log line names the search it made (review N1).
            $dsId = bin2hex(random_bytes(8));
            $v = \App\Lib\Harvester\Policy\ContentChecks::installed()->check('create', $text, self::createContext($w, $origin) + ['dataset' => $dsId]);
        }
        // An allowed check's AI is charged with the search's first planning step (PlanningCharge: held); a refused one is never billed.
        // The text checked is kept with it, so a retry of the planning checks the same words, not the planner's rewrite; and its id.
        return $this->plans->createFromPrompt($w, $prompt, $templateHint, $limits, $columns, $review, $location, $origin,
            ['usd' => $v !== null ? $v->usd : 0.0, 'text' => $text, 'dataset' => $dsId] + ($v !== null ? ['check' => self::checkEntry($v, 'create')] : []));
    }

    /**
     * Checks a new search's text now, before the caller takes its locks (the API's draft lock, MCP's place and its idempotency
     * lock), as createFromPrompt would: its verdict stands for the createFromPrompt of the same text in this request, which asks
     * nothing again. @param list<mixed> $columns @param array<string, mixed> $origin
     * @throws \App\Lib\Harvester\Policy\ContentRefused
     * @throws \App\Lib\Harvester\Policy\PolicyUnavailable
     */
    public function checkNewSearch(WorkspaceContext $w, string $prompt, array $columns = [], ?string $templateHint = null, ?string $location = null, array $origin = []): void
    {
        $text = self::createText($prompt, $columns, $templateHint, $location);
        $dsId = bin2hex(random_bytes(8));
        $this->prechecked[self::createKey($w, $text)] = [\App\Lib\Harvester\Policy\ContentChecks::installed()->check('create', $text,
            self::createContext($w, $origin) + ['dataset' => $dsId]), $dsId];
    }

    /** A check's entry on its search (stats.policy_checks): its id, where it was made, what it decided, when. @return array<string, string> */
    private static function checkEntry(\App\Lib\Harvester\Policy\Verdict $v, string $where): array
    {
        return ['id' => $v->requestId, 'where' => $where, 'decision' => $v->decision, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
    }

    /** The most check ids a search keeps (stats.policy_checks), the newest. */
    private const POLICY_CHECKS_KEPT = 20;

    /** @var array<string, array{0: ?\App\Lib\Harvester\Policy\Verdict, 1: string}> new searches' texts checked in this request (checkNewSearch), by workspace and text, with the id the search will have */
    private array $prechecked = [];

    /** A new search's text as the content check reads it: the request, its columns, the template hint, the location. @param list<mixed> $columns @return array<string, mixed> */
    private static function createText(string $prompt, array $columns, ?string $templateHint, ?string $location): array
    {
        return [
            'prompt' => $prompt,
            'columns' => array_values(array_map(static fn($c): string => is_scalar($c) ? (string) $c : '', $columns)),
            'template_hint' => (string) $templateHint,
            'location' => (string) $location,
        ];
    }

    /** @param array<string, mixed> $text */
    private static function createKey(WorkspaceContext $w, array $text): string
    {
        return hash('sha256', $w->id . "\n" . json_encode($text, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $origin @return array<string, string> */
    private static function createContext(WorkspaceContext $w, array $origin): array
    {
        return ['workspace' => $w->id] + (is_string($origin['created_by'] ?? null) ? ['channel' => 'api', 'key' => $origin['created_by']] : ['channel' => 'ui']);
    }

    /** @return list<string> */
    public static function cleanColumns(array $columns): array { return PlanWorkflow::cleanColumns($columns); }

    /** The planning worker: claim, synthesize, draft, approve, begin. */
    public function planAndBegin(string $datasetId): void { $this->plans->planAndBegin($datasetId); }

    public function failPlanning(string $datasetId, string $stopReason = 'planning_failed', ?string $claimToken = null): void
    {
        $this->plans->failPlanning($datasetId, $stopReason, $claimToken);
    }

    /** Plan again after a failure: the request is checked again first (a cached verdict unless the policy changed). */
    public function retryPlanning(string $datasetId): void
    {
        $ds = $this->records->get($datasetId);
        // The words checked when the search was made (kept with it), never the planner's rewrite of them: a cached verdict.
        $kept = $ds->stats['checked_request'] ?? null;
        $this->checkPersonText('retry', is_array($kept) && $kept !== [] ? $kept : PersonEdits::requestText($ds), $ds, [], false);
        $this->plans->retryPlanning($datasetId);
    }

    /** The user's answer to the one question a search waits with (understand_first); true when it planned again. Checked first. */
    public function answerQuestion(string $datasetId, string $answer): bool
    {
        $ds = $this->records->get($datasetId);
        $this->checkPersonText('answer', ['answer' => $answer], $ds);
        return $this->plans->answerQuestion($datasetId, $answer);
    }

    /**
     * The user's answers to the questions a search waits with (understand_first: its reading's own and those about its
     * assumptions), by question id or in their order; true when it planned again. Checked first, together.
     * @param array<int|string, string> $answers
     */
    public function answerQuestions(string $datasetId, array $answers): bool
    {
        $ds = $this->records->get($datasetId);
        $this->checkPersonText('answer', ['answer' => array_values(array_map('strval', $answers))], $ds);
        return $this->plans->answerQuestions($datasetId, $answers);
    }

    /**
     * "Use your best guesses": the search's questions are skipped, each planned with its best guess; a name they asked about is
     * then looked up (Understanding\Understander). Nothing the person wrote, so nothing to check; true when it planned again.
     */
    public function skipQuestions(string $datasetId): bool
    {
        return $this->plans->answerQuestions($datasetId, [], true);
    }

    /**
     * A choice of the request's reading changed on the plan card before the first run (PlanWorkflow::changeAssumption): the search
     * plans again with it. Checked first, as an answer is; true when it planned again.
     */
    public function changeAssumption(string $datasetId, string $id, string $choice): bool
    {
        $words = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $choice)), 0, 200);
        if ($words === '' || !$this->plans->canReplan($datasetId)) { return false; }
        $this->checkPersonText('answer', ['answer' => $words], $this->records->get($datasetId));
        return $this->plans->changeAssumption($datasetId, $id, $words);
    }

    /**
     * The plan card's prompt line before the first run: the request with the change, planned again (PlanWorkflow::replanWith).
     * $change is the person's own words and becomes part of the request (with $asRequest, the whole request: a change read as
     * one, PlanChange, $own then the person's own words and $card its change card): it is checked as the request is.
     */
    public function replanWith(string $datasetId, string $change, bool $asRequest = false, ?string $own = null, ?string $card = null): bool
    {
        // Checked as an edit of the request, in the words PlanWorkflow adds to it, before anything changes; only when it would be
        // planned again (PlanWorkflow::canReplan, the one condition both ask). Otherwise false and nothing asked: the card makes
        // the change a steering note, checked as one.
        $words = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $change)), 0, 300);
        if ($words === '' || !$this->plans->canReplan($datasetId)) { return false; }
        $this->checkPersonText('edit', ['request' => $words], $this->records->get($datasetId));
        return $this->plans->replanWith($datasetId, $change, $asRequest, $own, $card);
    }

    /**
     * A change read in the person's words, applied (PlanChange::apply): $patch on the search (its request, columns and place)
     * and $body as a new version of its approved plan, its lines ($changes) kept for the plan card (AppliedChange). What it adds
     * in the person's terms (the request, new columns, the place, what makes a row count, new searches and seed URLs) is checked
     * first, in one check, and nothing is saved when it is refused. Never while a run of the search goes on (runGoingOn): RunGoesOn
     * then, nothing saved (and nothing checked, when the run went on before).
     *
     * @param array<string, mixed> $body the plan's whole body, changed
     * @param array<string, mixed> $patch the search's fields, changed (objective, schema, dedupKey, sources)
     * @param list<array<string, mixed>> $changes
     * @return PlanVersion the plan the next run reads (a new version, or the plan when nothing in it changes)
     * @throws \App\Lib\Harvester\Policy\ContentRefused|\App\Lib\Harvester\Policy\PolicyUnavailable|AiActionRefused|RunGoesOn nothing is saved
     */
    public function applyChange(string $datasetId, array $body, array $patch, array $changes): PlanVersion
    {
        $writer = $this->changeWriter ?? throw new \RuntimeException('No change can be applied here: no writer is configured.');
        if (($run = $writer->goingOn($datasetId)) !== null) { throw new RunGoesOn($run->cycle); }
        $ds = $this->records->get($datasetId);
        $pv = $this->plans->approvedPlan($datasetId) ?? throw new \RuntimeException("No approved plan to change for {$datasetId}");
        $changed = PersonEdits::changed($ds, $patch);
        if (isset($changed['request'])) { self::assertRequestLength('edit', (string) $changed['request']); }
        $a = \App\Lib\Harvester\Understanding\Assignment::fromArray($body['understanding'] ?? ($patch['sources']['understanding'] ?? null));
        $was = \App\Lib\Harvester\Understanding\Assignment::fromArray($pv->body['understanding'] ?? ($ds->sources['understanding'] ?? null));
        $criteria = $a !== null && $a->criteria !== '' && $a->criteria !== ($was?->criteria ?? '') ? ['criteria' => $a->criteria] : [];
        $text = $changed + $criteria + self::addedTerms($pv, (array) ($body['queries'] ?? []), (array) ($body['seeds'] ?? []));
        if ($text !== []) { $this->checkPersonText('edit', $text, $ds); }
        return $writer->make($datasetId, $body, $patch, $changes, $pv->id);
    }

    /** The run of the search that goes on (queued, running, or still in its pass end: PlanChangeWriter::goingOn), or null. */
    public function runGoingOn(string $datasetId): ?Run
    {
        return $this->changeWriter?->goingOn($datasetId);
    }

    /**
     * A person's change to the plan, in their words, read into what it does to the request, the columns, the conditions and the
     * searches (Steering\ChangeReading), nothing changed. The words are checked first, as an edit of the request (they may become
     * part of it), then read (ChangeReader): before the search's first run as a planning step, after it as an action of its own.
     *
     * @param array{request: string, row: string, criteria: string, where: string, columns: list<string>, searches: list<string>, site_searches: list<string>, rows_cap: int} $context the plan as the reading is told it
     * @throws \App\Lib\Harvester\Policy\ContentRefused|\App\Lib\Harvester\Policy\PolicyUnavailable the words are refused, or cannot be checked; nothing is read
     * @throws AiActionRefused after the first run, when the budgets or the account cannot fund the reading; nothing is read
     * $checked: the same words were checked just before, in this request, on their way here (the command center's content
     * check of every message, before the engine's assistant sees it), so they are not checked twice.
     *
     * @throws \RuntimeException when there is no AI, or it does not answer
     * @throws NoChangeWords when $words has nothing but spaces; nothing is checked or read
     */
    public function readChange(string $datasetId, array $context, string $words, bool $checked = false): \App\Lib\Harvester\Steering\ChangeReading
    {
        $changes = $this->changes ?? throw new \RuntimeException('Reading a change needs an LLM: no change interpreter is configured.');
        $words = trim((string) preg_replace('/\s+/u', ' ', $words));
        if ($words === '') { throw new NoChangeWords(); }
        if (!$checked) { $this->checkPersonText('edit', ['request' => $words], $this->records->get($datasetId)); }
        return $changes->read($datasetId, $context, $words);
    }

    /**
     * A message typed after a run, read before anything is saved or changed (Steering\SteerReader through ChangeReader::readSteer):
     * a question, a note, or a change and the questions it asks first. The words are checked first, as a change's are, unless
     * $checked (they were, in this request).
     *
     * @param array{request: string, row: string, criteria: string, where: string, columns: list<string>, searches: list<string>} $context
     * @return array{handling: string, touches: list<string>, questions: list<array{id: string, text: string, options: list<string>}>, language: string}
     * @throws \App\Lib\Harvester\Policy\ContentRefused|\App\Lib\Harvester\Policy\PolicyUnavailable|AiActionRefused nothing is read
     * @throws \RuntimeException when there is no AI, or it does not answer
     */
    public function readSteer(string $datasetId, array $context, string $words, bool $checked = false): array
    {
        $changes = $this->changes ?? throw new \RuntimeException('Reading a message needs an LLM: no change interpreter is configured.');
        $words = trim((string) preg_replace('/\s+/u', ' ', $words));
        if ($words === '') { throw new NoChangeWords(); }
        if (!$checked) { $this->checkPersonText('edit', ['request' => $words], $this->records->get($datasetId)); }
        return $changes->readSteer($datasetId, $context, $words);
    }

    /**
     * After a change to what counts or the place was applied: the rows found so far judged again under the new plan's checks (LookJudge
     * over every row the engine kept: the ones the person marked are theirs), its AI paid as the change's reading. A row the new plan
     * rejects is cut, its reason "Cut when the plan changed: ...". [] when nothing can judge them (no AI, no checks).
     * @return list<string> the rows it cut
     */
    public function judgeAgainAfterChange(string $datasetId): array
    {
        if ($this->relevance === null || $this->changes === null) { return []; }
        return $this->changes->judgeAgain($datasetId, new LookJudge($this->records, $this->rows, $this->relevance));
    }

    /**
     * Keeps a command center message that used AI (AssistLog): on the search's own log its words (checked already, by the
     * path that took them) with its typed reply (AssistReply), its AI's cost ($usd) and its answer time ($ms); on the
     * server's log only the account, the cost and the time. Never fails the message.
     */
    public function noteAssist(string $datasetId, string $words, array $reply, float $usd, int $ms, ?string $answers = null): void
    {
        try {
            $ws = $this->records->get($datasetId)->workspaceId;
            // $answers: the proposal this reply answers (its Apply or Skip), so the feed shows that card closed.
            $this->journal->appendLine(AssistLog::runId($datasetId), \App\Lib\Harvester\Domain\RunStage::Learn, 'you', AssistLog::line($words, AssistLog::saidOf($reply)),
                AssistLog::metrics($words, $reply, $usd, $ms, $answers));
            $this->journal->appendLine(AssistLog::ALL, \App\Lib\Harvester\Domain\RunStage::Learn, 'you', '', ['ws' => $ws, 'usd' => round($usd, 6), 'unit' => AssistLog::UNIT, 'ms' => $ms]);
        } catch (\Throwable $e) {
            error_log('SJ composer log of ' . $datasetId . ': ' . $e->getMessage());
        }
    }

    /**
     * A note deleted from the feed, kept on the search's own log with what the deletion said (AssistLog::deletedMetrics), so the
     * feed keeps its words marked deleted; never on the server's log: no message was sent. Never fails the deletion.
     * @param array<string, mixed> $note the note as it was @param array<string, mixed> $reply what it said (AssistReply)
     */
    public function noteDeleted(string $datasetId, array $note, array $reply): void
    {
        try {
            $this->journal->appendLine(AssistLog::runId($datasetId), \App\Lib\Harvester\Domain\RunStage::Learn, 'you',
                AssistLog::line((string) ($note['text'] ?? ''), AssistLog::saidOf($reply)), AssistLog::deletedMetrics($note, $reply));
        } catch (\Throwable $e) {
            error_log('SJ note deleted on ' . $datasetId . ': ' . $e->getMessage());
        }
    }

    /** The composer's messages of $datasetId, oldest first (AssistLog). @return list<array> RunEvent::toArray() */
    public function assistEvents(string $datasetId): array
    {
        return array_map(static fn($e) => $e->toArray(), $this->journal->runEvents(AssistLog::runId($datasetId), 0));
    }

    /** The server's composer log (AssistLog::ALL: the account, the cost and the time of each message). @return list<array> */
    public function assistAll(): array
    {
        return array_map(static fn($e) => $e->toArray(), $this->journal->runEvents(AssistLog::ALL, 0));
    }

    /** Whether $datasetId would be planned again with a change now (PlanWorkflow::canReplan): it waits on its plan and never ran. */
    public function canReplan(string $datasetId): bool { return $this->plans->canReplan($datasetId); }

    /** The plan-ready card's estimate made again after the plan changed on it (SearchLoop::repriceReview). */
    public function repriceReview(string $datasetId): ?\App\Lib\Harvester\Domain\SearchState { return $this->searchLoop()?->repriceReview($datasetId); }

    /** Correct the kind one row is and what makes it in scope, on the plan and the search (understand_first). Checked first. */
    public function editUnderstanding(string $planVersionId, string $kind, string $criteria): PlanVersion
    {
        $pv = $this->plans->planVersion($planVersionId);
        if ($pv !== null) { $this->checkPersonText('understanding', ['kind' => $kind, 'criteria' => $criteria], $this->records->get($pv->datasetId)); }
        return $this->plans->editUnderstanding($planVersionId, $kind, $criteria);
    }

    public function reapStalePlanning(string $datasetId): bool { return $this->plans->reapStalePlanning($datasetId); }

    /**
     * A plan drafted on its own (Setup): hints a person wrote are checked first; its AI charged when it is drafted, as a planning
     * step (PlanWorkflow::draftPlanCounted).
     * @throws AiActionRefused hosted, when the account cannot be charged a planning now; nothing is drafted
     */
    public function draftPlan(string $datasetId, string $hints = ''): PlanVersion
    {
        if (trim($hints) !== '') { $this->checkPersonText('draft', ['hints' => $hints], $this->records->get($datasetId)); }
        return $this->plans->draftPlanCounted($datasetId, $hints);
    }

    /** A plan's body as a person edited it: the keywords and seed URLs it adds are checked first. */
    public function editPlan(string $planVersionId, array $body): PlanVersion
    {
        $pv = $this->plans->planVersion($planVersionId);
        if ($pv !== null) {
            $this->checkPlanTerms($pv, (array) ($body['queries'] ?? []), (array) ($body['seeds'] ?? []));
        }
        return $this->plans->editPlan($planVersionId, $body);
    }

    public function planVersion(string $planVersionId): ?PlanVersion { return $this->plans->planVersion($planVersionId); }

    /** @param list<string> $queries @param list<string> $seeds */
    public function editPlanTerms(string $planVersionId, array $queries, array $seeds): PlanVersion
    {
        $pv = $this->plans->planVersion($planVersionId);
        if ($pv !== null) { $this->checkPlanTerms($pv, $queries, $seeds); }
        return $this->plans->editPlanTerms($planVersionId, $queries, $seeds);
    }

    /** $stamp false: the plan a search waits on its plan-ready card with, approved once its run starts (PlanWorkflow::approvePlan). */
    public function approvePlan(string $planVersionId, bool $stamp = true): PlanVersion { return $this->plans->approvePlan($planVersionId, $stamp); }

    public function approvedPlan(string $datasetId): ?PlanVersion { return $this->plans->approvedPlan($datasetId); }
    /** The search's plan approved now, when it is not yet: its run's first pass starts (PlanWorkflow::confirmPlan). */
    public function confirmPlan(string $datasetId): void { $this->plans->confirmPlan($datasetId); }

    public function getPlan(string $datasetId): ?PlanVersion { return $this->plans->getPlan($datasetId); }

    // ─── Runs (RunCoordinator, RunJournal, BudgetLedger) ─────────────────────

    /** @param list<string>|null $fill a fill-only pass for these fields */
    public function startRun(string $datasetId, ?string $searchId = null, ?array $fill = null): Run { return $this->coordinator->startRun($datasetId, $searchId, $fill); }

    public function executeRun(string $runId): Run { return $this->coordinator->executeRun($runId); }

    /** @param array<string,string> $summary what to add to the run's summary (WorkerFailure: failed_url, failed_host) */
    public function failRun(string $runId, string $reason, array $summary = []): void { $this->coordinator->failRun($runId, $reason, $summary); }

    /** @param string $reason haltReason to record ('cancelled', or 'paused' from SearchLoop::pause) */
    public function cancelRun(string $runId, string $reason = 'cancelled'): void { $this->coordinator->cancelRun($runId, $reason); }

    /** A pass stopped or paused: the AI it used so far recorded on it, once (RunCoordinator::billStoppedPass). */
    public function billStoppedPass(string $runId): Run { return $this->coordinator->billStoppedPass($runId); }

    /** A stopped or paused pass, billed: its pass end's filters on the rows it kept, their AI added to its bill, once (here, now). */
    public function stoppedPassEnd(string $runId): Run { return $this->coordinator->stoppedPassEnd($runId); }

    /** The pass's end-of-pass filters go to a process of their own (kind stop or orphan): the run, marked pending. */
    public function beginPassEndJob(Run $run, string $kind): Run { return $this->coordinator->beginPassEndJob($run, $kind); }

    /** The pass's pending end-of-pass filters, started in a process of their own (or here, with no dispatcher). */
    public function dispatchPassEnd(string $runId): void { $this->coordinator->dispatchPassEnd($runId); }

    /** Runs the pass's pending end-of-pass filters in this process (bin/scourjet-pass-end.php). */
    public function runPassEndJob(string $runId): void { $this->coordinator->runPassEndJob($runId); }

    /** This service runs end-of-pass filters in full (a process of their own, or every check they need here). */
    public function canRunPassEnds(): bool { return $this->coordinator->canRunPassEnds(); }

    /** Pending end-of-pass filters whose process is gone: run again. */
    public function retryPassEnd(Run $run): void { $this->coordinator->retryPassEnd($run); }

    /** A pass ended without its fold, its own process done with it or gone: folded, its unfinished filters first. */
    public function foldOrphan(Run $run): void { $this->coordinator->foldOrphan($run); }

    /** The fold of a pass a web request handed to this process (bin/scourjet-pass-end.php <run> <storage> fold), unless done. */
    public function foldHandedOff(string $runId): void { $this->coordinator->foldHandedOff($runId); }

    /** The fold handed to this process failed: its claim goes, so the next page hands it on again. */
    public function foldHandOffFailed(string $runId): void
    {
        $run = $this->journal->getRun($runId);
        $this->coordinator->foldHandOff($run, null);
    }

    /** The pass's AI tally file goes (it is folded). */
    public function forgetAiTally(string $runId): void { $this->coordinator->forgetAiTally($runId); }

    /** Reap orphaned runs (and a dead planning worker); returns the number of runs reaped. */
    /** @param ?list<Run> $runs the search's runs when already read (a list of searches reads them all at once) */
    public function reapStaleRuns(string $datasetId, int $maxIdleSec = 600, ?array $runs = null): int { return $this->coordinator->reapStaleRuns($datasetId, $maxIdleSec, $runs); }

    /** At start: runs and planning whose worker is not alive here, marked interrupted now (RunCoordinator::reapDeadWorkers). */
    public function reapDeadWorkers(string $datasetId): int { return $this->coordinator->reapDeadWorkers($datasetId); }

    /** Whether a process other than a pass's own may fold it now: its pass end is done, or its process is long gone (Pass\PassEnd). */
    public function passEndFoldable(Run $run): bool { return $this->coordinator->passEndFoldable($run); }

    public function getRun(string $id): Run { return $this->journal->getRun($id); }

    public function runEvents(string $runId, int $sinceSeq = 0): array { return $this->journal->runEvents($runId, $sinceSeq); }

    /** The planning steps the current search's Log shows, oldest first (PlanningLog). @return list<array> RunEvent::toArray() */
    public function planningEvents(string $datasetId, ?array $runs = null): array
    {
        $ds = $this->records->get($datasetId);
        $events = array_map(static fn($e) => $e->toArray(), $this->journal->runEvents(PlanningLog::runId($datasetId), 0));
        return PlanningLog::forSearch($events, $runs ?? $this->journal->runs($datasetId), (string) ($ds->search['id'] ?? ''));
    }

    public function runs(string $datasetId): array { return $this->journal->runs($datasetId); }

    /** Every search's runs in one read of the runs, each newest first: for a list of many searches (Home, Searches). @return array<string, list<Run>> */
    public function runsByDataset(): array { return $this->journal->runsByDataset(); }

    /** Announce a search event through the workspace's notification settings. */
    public function notifySearchEvent(string $event, string $datasetId, array $run): void { $this->journal->notifySearchEvent($event, $datasetId, $run); }

    public function cost(string $scopeType, string $scopeId): CostLedger { return $this->ledger->cost($scopeType, $scopeId); }

    /**
     * A token that moves each time a cost line of the dataset is written, leaving out run $exceptRun's lines; null without
     * a cost ledger (Spend\SpendLedger keeps the lines until it moves).
     */
    public function costMark(string $datasetId, string $exceptRun = ''): ?string { return $this->ledger->costMark($datasetId, $exceptRun); }

    /**
     * At the end of $runId, a pass of the search (SearchLoop: its fold, a Stop's billing): the planning steps charged and not
     * yet counted by a search session's credit limits are counted from now on with the session the search is in
     * (PlanningCharge::countWith), and the dataset notes that a pass ran (stats.first_pass, once: PolicySpend::beforeFirstPass).
     *
     * An old record (stats.planning with no pass: the drafting AI of a search planned before planning was charged step by step,
     * not charged yet) is charged once, with this pass, as it was promised when it was planned: its cost line written
     * (BudgetLedger::recordPlanningSpend) and the record marked as charged with this pass. Its dollars (the caller's debit
     * carries them: HostedPassBilling::settle), or 0 for every search planned since (its planning charged when it was done).
     */
    public function chargePlanning(string $datasetId, string $runId): float
    {
        $usd = 0.0;
        $this->records->patch($datasetId, static function (Dataset $d) use ($runId, &$usd): array {
            $first = isset($d->stats['first_pass']) ? [] : ['first_pass' => $runId];
            $p = $d->stats['planning'] ?? null;
            if (!is_array($p) || isset($p['pass']) || (float) ($p['usd'] ?? 0) <= 0.0) { return $first === [] ? [] : ['stats' => array_replace($d->stats, $first)]; }
            $usd = (float) $p['usd'];
            // What was charged with each pass stays on record by pass, whatever drafting AI comes after (its remainder: HostedPassBilling).
            return ['stats' => array_replace($d->stats, $first, ['planning' => ['pass' => $runId, 'charged_at' => gmdate('c', Clock::now())] + $p,
                'planning_charged' => array_replace((array) ($d->stats['planning_charged'] ?? []), [$runId => round($usd, 8)])])];
        });
        if ($usd > 0.0) { $this->ledger->recordPlanningSpend($datasetId, $runId, $usd); }
        $this->planningCharge->countWith($datasetId, (string) ($this->records->get($datasetId)->search['id'] ?? ''));
        return $usd;
    }

    // ─── Review and steering (ReviewWorkflow) ─────────────────────────────────

    public function proposeFeedback(string $datasetId): FeedbackDraft { return $this->review->proposeFeedback($datasetId); }

    public function storedReview(string $datasetId): ?array { return $this->review->storedReview($datasetId); }

    public function reviewCycle(string $datasetId): array { return $this->review->reviewCycle($datasetId); }

    /**
     * Marks rows. A reason the person wrote is saved as it is: it is checked with the others, in one call, when the marks are
     * read at the next run's start (ReviewWorkflow::interpretMarksIfChanged), where it is used (review N2).
     * @return list<DatasetRow> the rows that were marked
     */
    public function markRows(string $datasetId, array $rowIds, string $mark, array $reasons = [], array $codes = [], string $user = ''): array
    {
        return $this->review->markRows($datasetId, $rowIds, $mark, $reasons, $codes, $user);
    }

    /** Mark one cell wrong ($code a cell reason) or clear its mark ('clear'); its text is checked as a mark's reason is. Null when nothing was marked. */
    public function markCell(string $datasetId, string $rowId, string $column, string $code, string $text = '', string $user = '', ?string $moveTo = null): ?DatasetRow
    {
        return $this->review->markCell($datasetId, $rowId, $column, $code, $text, $user, $moveTo);
    }

    /** markRows, with what each row was before (Marks\MarkUndo). @return array{0: list<DatasetRow>, 1: list<array>} */
    public function markRowsWithBefore(string $datasetId, array $rowIds, string $mark, array $reasons = [], array $codes = [], string $user = ''): array
    {
        return $this->review->markRowsWithBefore($datasetId, $rowIds, $mark, $reasons, $codes, $user);
    }

    /** markCell, with the cell's mark before it (Marks\MarkUndo). @return array{0: ?DatasetRow, 1: ?array} */
    public function markCellWithBefore(string $datasetId, string $rowId, string $column, string $code, string $text = '', string $user = '', ?string $moveTo = null): array
    {
        return $this->review->markCellWithBefore($datasetId, $rowId, $column, $code, $text, $user, $moveTo);
    }

    /** Rows of a mark put back as they were, those still as the mark left them (Marks\MarkUndo). @return list<DatasetRow> */
    public function restoreMarks(string $datasetId, array $before, array $after, string $user = ''): array
    {
        return $this->review->restoreMarks($datasetId, $before, $after, $user);
    }

    /** The person's latest mark and its Undo (spec item 22). */
    public function markUndo(): Marks\MarkUndo
    {
        return new Marks\MarkUndo($this->records, $this);
    }

    /**
     * Checks a steering note against the usage policy without saving it (the Steer box, before its "Apply this change" card
     * and before any start over): throws as steer() would. steer() then finds the same verdict cached.
     */
    public function checkNote(string $datasetId, string $note): void
    {
        $this->checkPersonText('steer', ['note' => $note], $this->records->get($datasetId));
    }

    /** A steering note: checked first (the content check), then read into the steering. */
    public function steer(string $datasetId, string $guidance): void
    {
        $this->checkPersonText('steer', ['note' => $guidance], $this->records->get($datasetId));
        $this->review->steer($datasetId, $guidance);
    }

    /**
     * The steering profile the note $guidance makes, not saved ($fromEmpty: as after a Start over; $deferCharge: charged only by
     * chargeSteering(), else ScourJet's own cost). @throws AiActionRefused
     */
    public function steerProfile(string $datasetId, string $guidance, bool $fromEmpty = false, bool $deferCharge = false): \App\Lib\Harvester\Steering\SteeringProfile
    {
        // The note is checked first, as steer() checks it (checkNote before the card: the same verdict, cached).
        $this->checkPersonText('steer', ['note' => $guidance], $this->records->get($datasetId));
        return $this->review->steerProfile($datasetId, $guidance, $fromEmpty, $deferCharge);
    }

    /** The steering note read with its charge held back, charged now: the change it belongs to went through. */
    public function chargeSteering(string $datasetId): void { $this->review->chargeSteering($datasetId); }

    /**
     * Saves $profile; $note: the person's words it was made from, kept as a note waiting for the next run (SteeringNotes). The
     * note is checked as steer text before it is kept: the verdict steerProfile's check left (cached), so no AI is asked again.
     * @return ?array the note kept (SteeringNotes::clean), null when none was
     */
    public function saveSteering(string $datasetId, \App\Lib\Harvester\Steering\SteeringProfile $profile, ?string $note = null): ?array
    {
        if ($note !== null && trim($note) !== '') { $this->checkPersonText('steer', ['note' => $note], $this->records->get($datasetId)); }
        return $this->review->saveSteering($datasetId, $profile, $note);
    }

    /** The person's steering notes, oldest first, each with the run that used it (null: waiting). @return list<array> */
    public function steeringNotes(string $datasetId): array { return $this->review->steeringNotes($datasetId); }

    /** @return array{note: array, exact: bool}|null the note taken out (exact: the profile before it restored too), null when there is none */
    public function deleteNote(string $datasetId, string $noteId): ?array { return $this->review->deleteNote($datasetId, $noteId); }

    /** The search's steering profile as saved, null when it has none. */
    public function steeringProfile(string $datasetId): ?\App\Lib\Harvester\Steering\SteeringProfile { return $this->review->steeringProfile($datasetId); }

    /**
     * Whether the steering note $guidance (none: any action) could be read for $datasetId now, by the rule its call meets
     * when it is made (the monthly LLM budgets, hosted the account's funds and the call at its worst). @throws AiActionRefused
     */
    public function checkAiAction(string $datasetId, string $guidance = ''): void { $this->review->checkAiAction($datasetId, $guidance); }

    /**
     * The US dollars of AI the person's actions on $datasetId were charged in its search session $searchId (its running total,
     * kept on the dataset by AiActions: stats.action_ai); 0 for another session or none.
     */
    public function actionAiUsd(string $datasetId, string $searchId): float
    {
        return AiActions::sessionUsd($this->records->get($datasetId), $searchId);
    }

    /** The steering's exclude rules on the rows found so far: the rows they rule out are cut, with the reason. */
    public function applySteeringToRows(string $datasetId): int { return $this->review->applySteeringToRows($datasetId); }

    /** Marks and a note: the note (the guidance only: the rows are page text) is checked first. */
    public function applyFeedback(string $datasetId, array $rowFlags, string $guidance): void
    {
        if (trim($guidance) !== '') { $this->checkPersonText('feedback', ['note' => $guidance], $this->records->get($datasetId)); }
        $this->review->applyFeedback($datasetId, $rowFlags, $guidance);
    }

    /**
     * Location relevance now (RelevanceCuts): rows outside the search's location cut with a
     * reason, mostly-outside hosts lowered. Null when the search names no location.
     */
    public function applyRelevance(string $datasetId): ?array { return $this->relevance?->apply($datasetId); }

    /** Take back the planner's adjustments after pass 1 (SelfCheck). False when there is nothing to undo. */
    public function undoSelfCheck(string $datasetId): bool { return $this->selfCheck?->undo($datasetId) ?? false; }

    /** Delete every collected row; the frontier and saved pages start over. */
    public function clearRows(string $datasetId): int { return $this->review->clearRows($datasetId); }

    // ─── Frontier and estimates (FrontierService, RunQueries, Estimates) ─────

    /** The dataset's stored frontier (Frontier::toArray shape; [] when none). */
    public function frontier(string $datasetId): array { return $this->frontiers->frontier($datasetId); }

    public function frontierStore(string $datasetId, string $searchId): FrontierStore { return $this->frontiers->frontierStore($datasetId, $searchId); }

    /** Start the frontier over (Clear rows, a new search). */
    public function resetFrontier(string $datasetId): void { $this->frontiers->resetFrontier($datasetId); }

    public function templates(): array { return $this->queries->templates(); }

    /** @return array{credits: float, seconds: float, pages: int}|null */
    public function passEstimate(string $datasetId, bool $newSearch = false): ?array { return $this->estimates->passEstimate($datasetId, $newSearch); }

    /**
     * The search's next run, as every place that says it says it (Estimates::nextRun: the decision, Retry, the plan-ready card);
     * $as: the search as the caller holds it, ahead of the stored one (the run gate's, its latest run folded in).
     * @return array{credits: float, seconds: float, llm_usd: float, to_finish?: array}|null
     */
    public function nextRunEstimate(string $datasetId, bool $newSearch = false, ?SearchState $as = null): ?array
    {
        return $this->estimates->nextRun($datasetId, $newSearch, $as);
    }

    /**
     * What a new search's first pass is expected to take: measured (passEstimate of a new search,
     * from the dataset's earlier runs) when the dataset ran before, else from the approved plan's
     * credit estimate (Estimates::plannedFirstPass). Null when neither says anything. The approved
     * plan's data API calls are added at the edition's price (Engine\DataApi\DataApiEstimate: hosted,
     * credits; self-hosted every shipped API is free), as its page and search credits are.
     */
    public function firstPassEstimate(string $datasetId): ?array
    {
        $plan = $this->plans->approvedPlan($datasetId);
        $est = $this->estimates->passEstimate($datasetId, true)
            ?? ($plan === null ? null : $this->estimates->plannedFirstPass($datasetId, (float) ($plan->creditEstimate['perCycle'] ?? 0)));
        if ($est === null || $plan === null || !\App\Lib\Engine\DataApi\DataApis::on()) { return $est; }
        $ds = $this->getDataset($datasetId);
        // At the search's account's rate: a paid API's credits at the customer's own plan price (none read: not estimated).
        return \App\Lib\Engine\DataApi\DataApiEstimate::added($est, $plan->body, \App\Lib\Engine\DataApi\DataUse::of($ds), \App\Lib\Engine\DataApi\DataApiPrices::forSearch($ds));
    }

    /** @return array{rows:int, usable:int, cached:int, fresh:int, pages:int, credits:int, llm_usd:float, seconds:int} */
    public function fillEstimate(string $datasetId, array $fields): array { return $this->estimates->fillEstimate($datasetId, $fields); }

    /** @return array{0: float, 1: float} credits and seconds per page fetched */
    public function perPage(Dataset $ds): array { return $this->estimates->perPage($ds); }

    /** The estimates themselves, for their detail parts (the relink and backlog counts behind passEstimate). */
    public function estimates(): Estimates { return $this->estimates; }

    // ─── Export (ExportService) ───────────────────────────────────────────────

    /** @return array{ok:bool,location:?string,count:int} */
    public function export(string $datasetId, string $target, array $config): array { return $this->exports->export($datasetId, $target, $config); }

    /** @return list<DatasetRow> cut rows never; the confirmed ones unless $all (partly confirmed too); with $completeOnly only rows with every column */
    public function exportRows(string $datasetId, bool $completeOnly = false, bool $all = false): array { return $this->exports->exportRows($datasetId, $completeOnly, $all); }

    /** @return array{header:list<string>, rows:list<list<string>>} */
    public function exportTable(string $datasetId, bool $completeOnly = false, bool $all = false): array { return $this->exports->exportTable($datasetId, $completeOnly, $all); }

    // ─── The content check on text a person wrote (Policy\ContentChecks; spec 4.3) ─

    /**
     * Checks $text a person wrote, before anything is saved or any planning AI starts: a refusal throws
     * Policy\ContentRefused, a check that cannot decide Policy\PolicyUnavailable (it fails closed), and the caller
     * saves nothing. On a search ($ds), the search's request and columns go with it as context ($withContext), so a
     * harmless search given a harmful column or note is judged as a whole, and an allowed check's AI is paid for
     * (PolicySpend). The verdict, or null when no check ran. @param array<string, mixed> $text @param array<string, string> $context
     */
    private function checkPersonText(string $surface, array $text, ?Dataset $ds, array $context = [], bool $withContext = true): ?\App\Lib\Harvester\Policy\Verdict
    {
        if ($ds !== null) {
            if ($withContext) { $text += PersonEdits::contextOf($ds); }
            $context += ['dataset' => $ds->id, 'workspace' => $ds->workspaceId, 'channel' => $ds->createdByKey() !== null ? 'api' : 'ui'];
            // After the first pass the check's AI is charged as an action (PolicySpend): the account's funds and the budgets are
            // asked first, for the call at its worst, so an account that cannot pay is refused before any AI is asked and is
            // never charged (review item 13). Before it, the check is a planning step, charged as the search's planning is.
            if (!PolicySpend::beforeFirstPass($ds)) {
                $check = \App\Lib\Harvester\Policy\ContentChecks::installed();
                $call = $check instanceof \App\Lib\Harvester\Policy\PolicyCheck ? $check->callFor($text, $context) : null;
                if ($call !== null) {
                    try {
                        $this->review->checkAiCall($ds->id, $call['model'], $call['prompt'], $call['room']);
                    } catch (AiActionRefused $e) {
                        throw $e->forCheck();   // out of credits, it says that adding or changing needs credits (review N3)
                    }
                }
            }
        }
        $v = \App\Lib\Harvester\Policy\ContentChecks::installed()->check($surface, $text, $context);
        if ($ds !== null) {
            $this->payForCheck($ds->id, $v);
            // The search keeps the ids of its checks (the newest POLICY_CHECKS_KEPT), its log lines name it: traced both ways (N1).
            if ($v !== null) {
                $entry = self::checkEntry($v, $surface);
                try {
                    $this->records->patch($ds->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['policy_checks' =>
                        array_slice([...array_values((array) ($d->stats['policy_checks'] ?? [])), $entry], -self::POLICY_CHECKS_KEPT)])]);
                } catch (\Throwable $e) {
                    error_log('SJ policy: the check ' . $v->requestId . ' was not recorded on ' . $ds->id . ': ' . $e::class);
                }
            }
        }
        return $v;
    }

    /** An allowed check's AI, paid for on $datasetId (PolicySpend: a planning step before its first pass, as Assistant after). */
    private function payForCheck(string $datasetId, ?\App\Lib\Harvester\Policy\Verdict $v): void
    {
        if ($v !== null && $v->usd > 0.0) { $this->policySpend->charge($datasetId, $v); }
    }

    /** The keywords and seed URLs a person adds to plan $pv (those not in it already), checked. @param list<mixed> $queries @param list<mixed> $seeds */
    private function checkPlanTerms(PlanVersion $pv, array $queries, array $seeds): void
    {
        $added = self::addedTerms($pv, $queries, $seeds);
        if ($added === []) { return; }
        $this->checkPersonText('plan', ['keywords' => $added['keywords'] ?? [], 'seeds' => $added['seeds'] ?? []], $this->records->get($pv->datasetId));
    }

    /**
     * The keywords and seed URLs of $queries and $seeds that plan $pv does not have (ignoring case), as check fields; [] for none.
     * @param list<mixed> $queries @param list<mixed> $seeds @return array{keywords?: list<string>, seeds?: list<string>}
     */
    private static function addedTerms(PlanVersion $pv, array $queries, array $seeds): array
    {
        $have = static fn(array $xs): array => array_map(static fn($x): string => mb_strtolower(trim(is_scalar($x) ? (string) $x : '')), $xs);
        $new = static fn(array $xs, array $old): array => array_values(array_filter(array_map(static fn($x): string => is_scalar($x) ? trim((string) $x) : '', $xs),
            static fn(string $x): bool => $x !== '' && !in_array(mb_strtolower($x), $old, true)));
        return array_filter(['keywords' => $new($queries, $have((array) ($pv->body['queries'] ?? []))), 'seeds' => $new($seeds, $have((array) ($pv->body['seeds'] ?? [])))]);
    }
}
