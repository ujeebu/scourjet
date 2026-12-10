<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanStatus, PlanVersion, RunStatus, SearchState, Template, WorkspaceContext};
use App\Lib\Harvester\Port\{CostEstimator, FeasibilityEstimator};
use App\Lib\Harvester\Repository\{PlanVersionRepository, RunRepository};

/**
 * Planning a search: prompt-first creation and the planning worker (claim, synthesize, draft,
 * approve, begin), its failure, retry and reaping, and the plan versions (draft, edit, approve).
 * Planning transitions run under the search lock (SearchLoop's); dataset writes go through
 * DatasetRecords, inside it.
 */
final class PlanWorkflow
{
    /** The purpose of a seed's step the person added (Setup, the plan card): no planner's reason (PlanSources). */
    public const SEED_ADDED = 'Seed URL added in Setup';

    /**
     * A planning worker that has not begun the search after this long is presumed dead (fatal,
     * OOM, killed, or never started) and is reaped to stopped / worker_died. Synthesis plus plan
     * drafting is two LLM calls, normally well under a minute.
     */
    public const PLANNING_STALE_SEC = 600;

    /**
     * Synthesized budget keys that may tune the dataset's engine budget: plateau detection only.
     * Spend and size caps (max_credits, max_credits_monthly, max_cycles, max_seconds, …) never come
     * from the LLM — the user's limits come from the home form or the SearchState defaults.
     */
    public const SYNTHESIZED_BUDGET_KEYS = ['plateau_tolerance_pct', 'plateau_patience', 'plateau_min_new_pct'];

    public function __construct(
        private readonly TemplateStore $templates,
        private readonly DatasetRecords $records,
        private readonly PlanVersionRepository $plans,
        private readonly RunRepository $runs,
        private readonly FeasibilityEstimator $feasibility,
        private readonly CostEstimator $cost,
        private readonly SearchStarter $searchStarter,
        private readonly ?PlanDrafter $drafter = null,
        private readonly ?DatasetSynthesizer $synthesizer = null,
        private readonly ?SearchLoop $searchLoop = null,
        /** Reads the request before it is drafted (the understand_first feature; off: never called). */
        private readonly ?\App\Lib\Harvester\Understanding\Understander $understander = null,
        /** The spend guards of searches made over the API (their planning runs inside one); null: none. */
        private readonly ?\App\Lib\Harvester\Money\SearchMoney $money = null,
        /** Where planning's steps are kept for the Log (PlanningLog); null: nowhere. */
        private readonly ?\App\Lib\Harvester\Repository\RunEventRepository $events = null,
        /** What a search planned again with a change was, given back when that planning fails (ReplanSnapshot); null: on its records, plans and events. */
        ?ReplanSnapshot $snapshots = null,
        /** Where each planning step's AI is charged when the step is done (PlanningCharge); null: nowhere (nothing is charged). */
        private readonly ?PlanningCharge $charges = null,
    ) {
        $this->guards = new PlanningGuard($records, $money, $searchLoop);
        $this->snapshots = $snapshots ?? new ReplanSnapshot($records, $plans, $events);
    }

    /** The spend guard a search made over the API is planned inside (planAndBegin). */
    private readonly PlanningGuard $guards;
    private readonly ReplanSnapshot $snapshots;

    public function searchStarter(): SearchStarter { return $this->searchStarter; }

    /**
     * Create a dataset from a plain prompt and start its search: the dataset is saved with a
     * `planning` SearchState, then the SearchStarter synthesizes the config, drafts and approves
     * the plan, and begins pass 1 (see planAndBegin). There is no approve step for the user.
     *
     * @param string|null $templateHint an example template the prompt came from; its schema is the
     *                                  provisional schema and the synthesizer's hint
     * @param array       $limits       SearchState limits overriding the defaults
     * @param list<string> $columns     the user's own column names (optional): they become the provisional
     *                                  schema and the synthesizer's required columns, replacing the template's
     */
    /**
     * @param bool $review the first pass waits on the plan-ready card (SearchLoop::begin); false for the operator's scripted runs (canary, probe)
     * @param ?string $location a place the caller gave (the API), as one plain line: saved as sources.location (with
     *        sources.location_source "caller"), kept over the synthesized sources and given to the synthesizer as a labelled
     *        line; null or blank: none, and nothing of it is saved
     * @param array<string, mixed> $origin who made the search when it was not the UI (Dataset::$origin); [] for the UI
     */
    public function createFromPrompt(WorkspaceContext $w, string $prompt, ?string $templateHint = null, array $limits = [], array $columns = [], bool $review = true,
        ?string $location = null, array $origin = [], array $checked = []): Dataset
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new \InvalidArgumentException('A search needs a prompt.');
        }
        $schema = [];
        if ($templateHint !== null && $templateHint !== '') {
            $t = $this->templates->get($templateHint);
            if ($t === null) { throw new \InvalidArgumentException("Unknown template: {$templateHint}"); }
            $schema = $t->schema;
        }
        $columns = self::cleanColumns($columns);
        if ($columns !== []) {
            // The user's columns win over the example's; `user` marks them for planAndBegin.
            $schema = array_map(static fn(string $c): array => ['name' => $c, 'type' => 'string', 'user' => true], $columns);
        }
        $location = self::cleanLocation($location);
        $state = SearchState::fresh(SearchLoop::withGiven(SearchState::defaultLimits(), $limits))->with(['planner' => self::dispatchedPlanner($review)]);
        // The content check of the request ($checked, RunService: its usd and the text it read). Its AI waits for the first planning
        // step that completes and is charged with it, or with a planning that fails is not (PlanningCharge: held); its text is kept
        // so a retry of the planning checks the same words.
        $checkUsd = (float) ($checked['usd'] ?? 0.0);
        $stats = ['rows' => 0, 'avgQuality' => 0, 'credits' => 0]
            + ($checkUsd > 0.0 ? ['planning_ai' => ['usd' => 0.0, 'steps' => [], 'held' => round($checkUsd, 8)]] : [])
            + (is_array($checked['text'] ?? null) ? ['checked_request' => $checked['text']] : [])
            // The check's id, so a search flagged for review is found from its log line and its line from the search (review N1).
            + (is_array($checked['check'] ?? null) ? ['policy_checks' => [$checked['check']]] : []);
        // The id the check's log line names already (RunService made it before the check), else a new one.
        $id = is_string($checked['dataset'] ?? null) && preg_match('/^[0-9a-f]{16}$/', $checked['dataset']) === 1 ? $checked['dataset'] : bin2hex(random_bytes(8));
        $ds = new Dataset(
            $id, $w->id, SearchCopy::shorten($prompt), 'prompt', $prompt,
            // The engine it runs on for its whole life (EngineChoice::forNewSearch: harvester.yml engine.new_searches).
            $schema, self::withCallerLocation(DatasetRecords::DEFAULT_SOURCES + ['engine' => \App\Lib\Engine\EngineChoice::forNewSearch()], $location), DatasetRecords::defaultProviders(),
            // The budget is where the search's limits live (SearchLoop reads them from here), so
            // the limits chosen on the home form — over the SearchState defaults for the ones it
            // doesn't post — are saved on it. max_credits doubles as the engine's per-pass cap, so
            // it must never be saved as 0. The run's time limit only when given (TimeLimit: unset is the default).
            array_replace(['max_credits_monthly' => 0], SearchLoop::defaultBudget($limits)),
            [], [], DatasetStatus::Draft, $stats,
            search: $state->toArray(),
            origin: $origin,
            request: $prompt,
        );
        $this->records->add($ds);
        $this->searchStarter->dispatch($ds->id);
        return $this->records->get($ds->id);
    }

    /** A caller's location as one plain line (runs of spaces, tabs and line breaks become one space), or null when blank. */
    public static function cleanLocation(?string $location): ?string
    {
        if ($location === null) { return null; }
        $l = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $location));
        return $l === '' ? null : $l;
    }

    /**
     * $sources with the caller's location over whatever they say of it (sources.location, sources.location_source
     * "caller"); as they are when $location is null.
     * @param array<string, mixed> $sources @return array<string, mixed>
     */
    private static function withCallerLocation(array $sources, ?string $location): array
    {
        return $location === null ? $sources : array_replace($sources, ['location' => $location, 'location_source' => 'caller']);
    }

    /** The location the caller gave the dataset (createFromPrompt), or null. */
    private static function callerLocation(Dataset $ds): ?string
    {
        return ($ds->sources['location_source'] ?? null) === 'caller' && is_string($ds->sources['location'] ?? null) ? self::cleanLocation($ds->sources['location']) : null;
    }

    /** Column names typed by the user: trimmed, capped in length and number, blanks and repeats (ignoring case) dropped. @return list<string> */
    public static function cleanColumns(array $columns): array
    {
        $out = [];
        foreach ($columns as $c) {
            $c = mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($c) ? (string) $c : '')), 0, 80);
            if ($c !== '' && !in_array(mb_strtolower($c), array_map('mb_strtolower', $out), true)) { $out[] = $c; }
        }
        return array_slice($out, 0, 30);
    }

    /**
     * The planning worker: claim → synthesize → save the synthesized fields → draft → approve →
     * begin. Only one worker plans a search: the claim (a token on SearchState::$planner, taken
     * under the search lock) is refused while another live worker holds it, and every write
     * re-checks the claim, so a worker that lost it (reaped as stale, or retried) stops quietly.
     * On failure the search becomes `stopped` with error `planning_failed` (stopReason
     * `llm_unavailable` when the LLM layer failed or none is configured) and the exception is
     * rethrown for the caller to log.
     */
    public function planAndBegin(string $datasetId): void
    {
        $token = bin2hex(random_bytes(8));
        $planning = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $token): ?SearchState {
            $state = $this->records->searchState($datasetId);
            if ($state === null || $state->status !== 'planning'
                || (($state->planner['token'] ?? null) !== null && !self::plannerStale($state))) {
                return null;   // nothing to plan, or another live worker is planning it
            }
            $state = $state->with(['planner' => ['token' => $token, 'pid' => function_exists('getmypid') ? (int) getmypid() : 0, 'at' => Clock::now(),
                'stage' => 'reading_request', 'stage_at' => Clock::now(), 'review' => ($state->planner['review'] ?? true) !== false]]);
            $this->records->update($datasetId, ['search' => $state->toArray()]);
            return $state;
        });
        if ($planning === null) {
            return;
        }
        PlanningLog::note($this->events, $datasetId, $token, 'reading_request');
        // Hosted, an account that can start nothing (nothing left, credits owed, blocked, not verified) is refused before any AI
        // is asked, as an AI action is (PlanningCharge::refusal): the search stops with that reason, nothing spent.
        if (($why = PlanningCharge::refusal($this->records->get($datasetId))) !== null) {
            $this->failPlanning($datasetId, $why, $token);
            return;
        }

        // The AI that drafts the search (the request's reading, the setup, the source plan, the planner and its compact retry),
        // counted as the API reports it (SpendProbe), is this planning step's, charged to the search when the step is done (the
        // question asked, or the plan delivered), whether its first run is then approved, declined or never run
        // (PlanningCharge, its step id this worker's token). A planning that fails is charged for what it spent (the operator, 2026-11-23).
        $probe = \App\Lib\Harvester\Llm\SpendProbe::start();
        $charged = 0.0;   // what this planning charged or absorbed so far
        $charge = function (bool $failed = false) use ($probe, $datasetId, $token, &$charged): void {
            $usd = $probe->usd() - $charged;
            $charged = $probe->usd();
            if ($failed) { $this->charges?->absorb($datasetId, $token . '_failed', $usd); }
            else { $this->charges?->charge($datasetId, $token, $usd); }
        };
        $previousGuard = \App\Lib\Harvester\Money\ActiveSpendGuard::get();
        $previousPhase = \App\Lib\Harvester\Money\ActiveSpendGuard::phase();
        $guarded = null;
        try {
            // A search made over the API is planned inside its spend guard (its planning budget); one the UI made is not.
            $guarded = $this->guards->open($datasetId, fn(): bool => $this->ownsPlanning($datasetId, $token));
            if ($guarded !== null) {
                \App\Lib\Harvester\Money\ActiveSpendGuard::set($guarded['guard'], 'planning', $guarded['budget']->softCredits);
            }
            // The user's own columns (createFromPrompt): required for the synthesizer, and the schema if it fails.
            $userColumns = array_values(array_map(static fn($f) => (string) $f['name'],
                array_filter((array) $this->records->get($datasetId)->schema, static fn($f) => !empty($f['user']))));
            if ($this->synthesizer === null && $userColumns === []) {
                throw new \RuntimeException('No LLM is configured, so a new search cannot be planned.');
            }
            // Understand the assignment first (understand_first, on by default), while the search
            // says it is reading the request: when the reading is unsure the search waits with its
            // one question and spends nothing more.
            $assignment = $this->understood($this->records->get($datasetId), $token);
            PlanningGuard::holds($guarded);
            if ($assignment === false) {
                // Waiting on its one question (or another worker plans it): the reading is a step done, charged now.
                $charge();
                return;
            }
            // The synthesis call both reads the request and picks columns and sources.
            if (!$this->setPlannerStage($datasetId, $token, 'choosing_sources')) {
                return;
            }
            $ds = $this->records->get($datasetId);
            // The provisional schema is the example template's (see createFromPrompt).
            $hint = $ds->schema !== [] && $userColumns === [] ? new Template('prompt-hint', 'Suggested columns', $ds->schema) : null;
            $location = self::callerLocation($ds);
            try {
                if ($this->synthesizer === null) { throw new \RuntimeException('No LLM is configured.'); }
                // Told only what earlier searches of the install (hosted, of this workspace) learned.
                $synth = $this->synthesizer instanceof ScopedSynthesizer ? $this->synthesizer->forWorkspace($ds->workspaceId) : $this->synthesizer;
                $s = $assignment !== null && $synth instanceof UnderstoodSynthesizer
                    ? $synth->synthesizeUnderstood($ds->objective, $hint, $userColumns, $assignment, $location)
                    : $synth->synthesize($ds->objective, $hint, $userColumns, $location);
            } catch (\Throwable $e) {
                if ($userColumns === []) { throw $e; }
                // The user named their columns, so planning goes on with just those, as text.
                $s = self::columnsOnlySynthesis($ds, $userColumns);
            }
            PlanningGuard::holds($guarded);

            $owned = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $token, $s): bool {
                if (!$this->ownsPlanning($datasetId, $token)) {
                    return false;
                }
                // Re-read: the user may have edited the dataset (e.g. Setup limits) during the LLM
                // call. Only the whitelisted synthesized keys go over the fresh budget.
                $ds = $this->records->get($datasetId);
                $this->records->update($datasetId, [
                    'name'      => $s['name'] !== '' ? $s['name'] : $ds->name,
                    'objective' => $s['objective'] !== '' ? $s['objective'] : $ds->objective,
                    'schema'    => $s['schema'],
                    // A location the caller gave is kept over whatever the synthesized sources say of it.
                    // The engine the search recorded when it was made stays its own (EngineChoice).
                    'sources'   => self::withCallerLocation(($s['sources'] ?: DatasetRecords::DEFAULT_SOURCES)
                        + (\App\Lib\Engine\EngineChoice::valid($ds->sources['engine'] ?? null) !== null ? ['engine' => $ds->sources['engine']] : []), self::callerLocation($ds)),
                    'providers' => $s['providers'] ?: DatasetRecords::defaultProviders(),
                    'dedupKey'  => $s['dedupKey'],
                    'dedupKeyUserSet' => false,   // a synthesized key is a default, not a user rule
                    'budget'    => array_replace($ds->budget, array_intersect_key($s['budget'], array_flip(self::SYNTHESIZED_BUDGET_KEYS))),
                ]);
                $this->setPlannerStage($datasetId, $token, 'drafting_plan');
                return true;
            });
            if (!$owned) {
                return;
            }

            $draft = $this->draftPlan($datasetId);   // LLM call: outside the lock
            PlanningGuard::holds($guarded);
            // Planned again after its first look (FirstLook): the look's rows are judged again under the new plan's checks, the ones
            // it rejects cut, reversibly, saying the plan changed (LookJudge). Its AI is this planning step's, charged with it below.
            if ($this->looks !== null && FirstLook::looked($this->records->searchState($datasetId))) {
                try {
                    $this->looks->judgeAgain($datasetId);
                } catch (\Throwable $e) {
                    error_log('SJ the first look\'s rows of ' . $datasetId . ' were not judged again: ' . $e::class . ': ' . $e->getMessage());
                }
                PlanningGuard::holds($guarded);
            }
            // Planned: no step of the search spends under the planning's guard from here (its passes have their own).
            \App\Lib\Harvester\Money\ActiveSpendGuard::set($previousGuard, $previousPhase);
            // Drafted: the plan is delivered, its AI charged now (before begin(), whose first estimate counts it on the limits).
            $charge();

            SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $token, $draft, $planning, $guarded): void {
                if (!$this->ownsPlanning($datasetId, $token)) {
                    return;   // another worker took over; it drafts and approves its own plan
                }
                if ($guarded !== null && $guarded['budget']->softCredits === null) {
                    // The account path: the planning grant is closed, so a pass runs only on an approval's grant.
                    $guarded['guard']->grant(0, $guarded['rate']);
                }
                $this->setPlannerStage($datasetId, $token, 'starting');
                // The search's plan, not yet approved: its run's first pass approves it (SearchLoop::launch), so a plan waiting on
                // its card, or a first look taken from it, approves nothing.
                $this->approvePlan($draft->id, false);
                $loop = $this->searchLoop ?? throw new \RuntimeException('RunService: planAndBegin requires a SearchLoop.');
                // Replaces the planning state (new id, running or, for a search the person started,
                // waiting on its plan-ready card). Limits come from the saved budget, which holds
                // the home form's choices and any Setup edits made while planning.
                $review = ($this->records->searchState($datasetId)?->planner['review'] ?? true) !== false;
                $loop->begin($datasetId, [], false, $review);
                $this->snapshots->clear($datasetId);   // planned: nothing of a re-plan's failure is left
                // The lookups the reading made before drafting count on the search, as every read does.
                $spent = (float) ($this->records->get($datasetId)->sources['understanding']['cost']['credits'] ?? 0);
                if ($spent > 0 && ($state = $this->records->searchState($datasetId)) !== null) {
                    $this->records->update($datasetId, ['search' => $state->with(['credits' => $state->credits + $spent])->toArray()]);
                }
            });
        } catch (\Throwable $e) {
            // A planning that failed is charged for what it used since its last charge (the operator, 2026-11-23).
            // Planning its guard refused a step stops as planning_failed (it would have crossed its planning budget).
            $refused = $guarded !== null && \App\Lib\Harvester\Money\ActiveSpendGuard::windDown();
            $charge(true);
            $this->failPlanning($datasetId, $refused ? 'planning_failed' : self::failureReason($e, $this->synthesizer === null), $token);
            throw $e;
        } finally {
            $probe->stop();
            \App\Lib\Harvester\Money\ActiveSpendGuard::set($previousGuard, $previousPhase);
        }
    }

    /**
     * The request as read before drafting (Understanding\Understander), when the understand_first
     * feature is on and an understander is wired: null drafts from the request alone, as before; false
     * means the search now waits with its one question (status waiting, pending.question, the reading
     * kept on the search as sources.understanding) or this worker lost the planning. A reading that
     * fails is not fatal: the search is drafted from the request alone.
     *
     * @return \App\Lib\Harvester\Understanding\Assignment|null|false
     */
    private function understood(Dataset $ds, string $token): \App\Lib\Harvester\Understanding\Assignment|null|false
    {
        if ($this->understander === null || !\App\Lib\Harvester\Strictness::feature('understand_first')) {
            return null;
        }
        $prior = \App\Lib\Harvester\Understanding\Assignment::fromArray($ds->sources['understanding'] ?? null);
        $state = $this->records->searchState($ds->id);
        // No credit limit (SearchState::NO_CREDIT_LIMIT): no room is named, so its look-ups are not held to one.
        $room = $state !== null ? max(0.0, (float) ($state->limits['max_credits'] ?? 0) - $state->credits) : 0.0;
        $lifted = $state !== null && !SearchState::creditsLimited($state->limits);
        try {
            $a = $this->understander->understand($ds->objective, $prior, ['workspace' => $ds->workspaceId] + ($lifted ? [] : ['credit_room' => $room]));
        } catch (\Throwable $e) {
            error_log('SJ understanding the request of ' . $ds->id . ' failed: ' . $e::class . ': ' . $e->getMessage());
            return null;
        }
        if ($a === null) {
            return null;
        }
        if (!$a->waits()) {
            return $a->usable() ? $a : null;
        }
        SearchLoop::withLockOf($this->searchLoop, $ds->id, function () use ($ds, $token, $a): bool {
            if (!$this->ownsPlanning($ds->id, $token)) {
                return false;
            }
            $fresh = $this->records->get($ds->id);
            $this->records->update($ds->id, ['sources' => array_replace($fresh->sources, ['understanding' => $a->toArray()])]);
            $state = $this->records->searchState($ds->id);
            // The lookups so far count on the search; the pass's fresh state carries them on (planAndBegin).
            // Whether its plan waits on the plan-ready card is kept for when the answer plans it again.
            // Its questions (Assignment::pendingOf): the first as `question`, as a search waiting on one always kept it, and every one
            // with its id as `questions` when there are several or one is about an assumption.
            $asked = \App\Lib\Harvester\Understanding\Assignment::pendingOf($a->questions());
            $pending = [
                'step' => 'Understanding the request',
                'question' => $asked['question'],
                'review_plan' => ($state->planner['review'] ?? true) !== false,
            ] + array_diff_key($asked, ['question' => true])
                // The request's language: the card asks in it (QuestionCard).
                + ($a->language !== '' ? ['lang' => $a->language] : []);
            if (!empty($state->limits['hold_first_pass'])) {
                // A search made over the API: its question is a decision of its own (answered, never approved).
                $pending += ['kind' => 'question', 'decision_id' => \App\Lib\Harvester\Money\Decision::id($state->id, $state->passes, 'Understanding the request')];
            }
            $this->records->update($ds->id, ['search' => $state->with(['status' => 'waiting', 'planner' => null, 'pending' => $pending])->toArray()]);
            return true;
        });
        return false;   // waiting on the question (or another worker plans it): this worker stops here
    }

    /**
     * The user's answer to the search's question (the plan card): its first question's (answerQuestions). The answer is one
     * of the options or the user's own words, at most 200 characters.
     */
    public function answerQuestion(string $datasetId, string $answer): bool
    {
        return $this->answerQuestions($datasetId, [$answer]);
    }

    /**
     * The user's answers to the questions the search waits with (the plan card; the API's answer or answers), by question id
     * or in the questions' order: kept on its reading and the search plans again from them, asking nothing more. The reading's
     * one question is answered as it always was (sources.understanding.answer, read again with it); with several, or one about
     * an assumption, each answer becomes the person's choice (Assignment::answered) and a question left unanswered is planned
     * with its best guess. With $guesses ("Use your best guesses") every question is planned with its best guess, none
     * answered. A search that is not waiting on a question, or is given no answer and no $guesses, is left as it is (a stale
     * form, a double click). Each answer is one of the options or the user's own words, at most 200 characters.
     *
     * @param array<int|string, string> $answers
     */
    public function answerQuestions(string $datasetId, array $answers, bool $guesses = false): bool
    {
        $dispatch = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $answers, $guesses): bool {
            $state = $this->records->searchState($datasetId);
            if ($state === null || $state->status !== 'waiting' || !is_array($state->pending['question'] ?? null)) {
                return false;
            }
            $byId = $guesses ? [] : \App\Lib\Harvester\Understanding\Assignment::answersFor($state->pending, $answers);
            if ($byId === [] && !$guesses) {
                return false;
            }
            $ds = $this->records->get($datasetId);
            $u = (array) ($ds->sources['understanding'] ?? []);
            $kindChange = [];
            if (!is_array($state->pending['questions'] ?? null) && $byId !== []) {
                $u['answer'] = (string) reset($byId);
                $u['question'] = $state->pending['question'];
            } elseif (($was = \App\Lib\Harvester\Understanding\Assignment::fromArray($u)) !== null) {
                $now = $was->answered($byId, $state->pending['question']);
                $kindChange = self::schemaForKind($ds, $was, $now);
                $u = $now->toArray();
            }
            $this->records->update($datasetId, ['sources' => array_replace($ds->sources, ['understanding' => $u])] + $kindChange);
            // Planned again as the search was started: on the plan-ready card unless it was started without it.
            $this->records->update($datasetId, ['search' => $state->with(['status' => 'planning', 'pending' => null, 'error' => null,
                'stopReason' => null, 'planner' => self::dispatchedPlanner(($state->pending['review_plan'] ?? true) !== false)])->toArray()]);
            return true;
        });
        if ($dispatch) {
            $this->searchStarter->dispatch($datasetId);
        }
        return $dispatch;
    }

    /**
     * A choice of the request's reading changed on the plan card (its Assumed line), before the first run: assumption $id becomes
     * the person's $choice (one of its options or their own words, at most 200 characters) on the reading, which is settled
     * (Assignment::choosing: planned with as it is, no reading again), and the search plans again, back on its plan-ready card,
     * as a change in the person's words does (replanWith, its snapshot kept so a planning that fails gives the reviewed plan
     * back). False when it cannot plan again (canReplan) or its reading has no such assumption; nothing changes then.
     */
    public function changeAssumption(string $datasetId, string $id, string $choice): bool
    {
        $choice = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $choice)), 0, 200);
        if ($choice === '') {
            return false;
        }
        $dispatch = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $id, $choice): bool {
            if (!$this->canReplan($datasetId)) { return false; }
            $ds = $this->records->get($datasetId);
            $a = \App\Lib\Harvester\Understanding\Assignment::fromArray($ds->sources['understanding'] ?? null);
            if ($a === null || !$a->hasAssumption($id)) { return false; }
            $label = (string) (array_values(array_filter($a->assumptions, static fn(array $x): bool => $x['id'] === $id))[0]['label'] ?? '');
            $after = $a->choosing($id, $choice);
            $this->snapshots->take($datasetId, $label . ': ' . $choice, $this->getPlan($datasetId)?->id,
                ['sources' => array_replace($ds->sources, ['understanding' => $after->toArray()])] + self::schemaForKind($ds, $a, $after));
            $this->records->update($datasetId, ['search' => $this->records->searchState($datasetId)->with(['status' => 'planning', 'pending' => null,
                'error' => null, 'stopReason' => null, 'planner' => self::dispatchedPlanner(true)])->toArray()]);
            return true;
        });
        if ($dispatch) {
            $this->searchStarter->dispatch($datasetId);
        }
        return $dispatch;
    }

    /**
     * When a choice about what one row is changed the reading's kind ($before to $after: Assignment::ofKind), the search's
     * columns without the identity column the drafter wrote for the old kind (a column of the person's own is kept), so the
     * drafter, given the columns as suggestions when it plans again, names the identity for the new kind: ['schema' => ...].
     * [] when the kind is the same.
     *
     * @return array{schema?: list<array<string, mixed>>}
     */
    private static function schemaForKind(Dataset $ds, \App\Lib\Harvester\Understanding\Assignment $before, \App\Lib\Harvester\Understanding\Assignment $after): array
    {
        if (mb_strtolower($before->kind) === mb_strtolower($after->kind)) { return []; }
        $kept = array_values(array_filter((array) $ds->schema, static fn($f): bool => !is_array($f) || ($f['role'] ?? '') !== 'identity' || !empty($f['user'])));
        return count($kept) === count((array) $ds->schema) ? [] : ['schema' => $kept];
    }

    /**
     * The plan card's prompt line, before the first run (spec 6.1, the plan card): a change in the person's words
     * ("only Europe, add phone") planned the way the search was. The request is the one with the change (added to it,
     * so the reading, the columns, the place and the searches all take it), and the search plans again, back on its
     * plan-ready card. Only a search waiting on that card that has never run; false otherwise, and nothing changes.
     * $asRequest: $change is the whole new request (a change read as one, PlanChange), not words added to it; $own, the person's
     * own words (null: $change); $card, the change card it comes from. What the search was is kept as it goes (ReplanSnapshot), so a
     * planning that fails gives it back and closes that card.
     */
    public function replanWith(string $datasetId, string $change, bool $asRequest = false, ?string $own = null, ?string $card = null): bool
    {
        $change = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $change)), 0, 300);
        if ($change === '') {
            return false;
        }
        $dispatch = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $change, $asRequest, $own, $card): bool {
            if (!$this->canReplan($datasetId)) { return false; }
            $state = $this->records->searchState($datasetId);
            $ds = $this->records->get($datasetId);
            $said = mb_strtoupper(mb_substr($change, 0, 1)) . mb_substr($change, 1);
            $objective = $asRequest ? $said : rtrim(trim($ds->objective), '.') . '. ' . $said;
            $this->snapshots->take($datasetId, $own ?? $change, $this->getPlan($datasetId)?->id, ['objective' => $objective], $card);
            $this->records->update($datasetId, ['search' => $state->with(['status' => 'planning', 'pending' => null, 'error' => null,
                'stopReason' => null, 'planner' => self::dispatchedPlanner(true)])->toArray()]);
            return true;
        });
        if ($dispatch) {
            $this->searchStarter->dispatch($datasetId);
        }
        return $dispatch;
    }

    /**
     * True when $datasetId can be planned again with a change (replanWith): it waits on its plan-ready card and has not run beyond
     * its first looks (FirstLook: no pass of a run, no run but looks). The one condition replanWith and RunService::replanWith
     * (which checks the change first) both ask.
     */
    public function canReplan(string $datasetId): bool
    {
        $state = $this->records->searchState($datasetId);
        return $state !== null && $state->status === 'waiting' && !empty($state->pending['review']) && FirstLook::beforeTheRun($state)
            && FirstLook::onlyLooks($this->runs->forDataset($datasetId));
    }

    /** What judges a first look's rows again once the search is planned again after it (null: nothing does). */
    private ?LookJudge $looks = null;

    /** The search's first look's rows are judged again under each plan made after it (LookJudge; RunServiceFactory sets it). */
    public function useLookJudge(?LookJudge $judge): void
    {
        $this->looks = $judge;
    }

    /** What planning keeps when the synthesizer fails but the user defined the columns: those columns as strings. */
    private static function columnsOnlySynthesis(Dataset $ds, array $columns): array
    {
        $schema = [];
        foreach ($columns as $i => $name) {
            $schema[] = $i === 0
                ? ['name' => $name, 'type' => 'string', 'required' => true, 'role' => 'identity']
                : ['name' => $name, 'type' => 'string', 'required' => false];
        }
        return ['name' => $ds->name, 'objective' => $ds->objective, 'schema' => $schema, 'sources' => [], 'providers' => [],
            'dedupKey' => [$columns[0]], 'budget' => []];
    }

    /**
     * Record which planning step this worker is on (SearchState::$planner `stage` / `stage_at`),
     * under the search lock. False when the worker no longer owns the planning.
     */
    private function setPlannerStage(string $datasetId, string $token, string $stage): bool
    {
        return (bool) SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $token, $stage): bool {
            if (!$this->ownsPlanning($datasetId, $token)) {
                return false;
            }
            $state = $this->records->searchState($datasetId);
            $this->records->update($datasetId, ['search' => $state->with(['planner' => array_replace(
                (array) $state->planner, ['stage' => $stage, 'stage_at' => Clock::now()])])->toArray()]);
            PlanningLog::note($this->events, $datasetId, $token, $stage);
            return true;
        });
    }

    /**
     * Mark a `planning` search as failed (`stopped`, error `planning_failed`), under the search
     * lock. With $claimToken it only fails the planning that token owns; without one (a worker
     * that could not even start) only an unclaimed or stale planning. Any other state is left
     * alone — e.g. begin() already recorded `start_failed` on the new search. A re-plan's (change_cards on) gives the search
     * back as the person reviewed it, waiting on its card, and keeps why (ReplanSnapshot::restore), as the reaper does.
     */
    public function failPlanning(string $datasetId, string $stopReason = 'planning_failed', ?string $claimToken = null): void
    {
        SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $stopReason, $claimToken): void {
            $state = $this->records->searchState($datasetId);
            if ($state === null || $state->status !== 'planning') {
                return;
            }
            $holder = $state->planner['token'] ?? null;
            if ($claimToken !== null ? $holder !== $claimToken : ($holder !== null && !self::plannerStale($state))) {
                return;
            }
            if ($this->snapshots->restore($datasetId, $stopReason, 'planning_failed')) { return; }   // a re-plan's: the search as reviewed
            $state = $state->with(['status' => 'stopped', 'error' => 'planning_failed', 'stopReason' => $stopReason, 'pending' => null, 'planner' => null]);
            $this->records->update($datasetId, ['search' => $state->toArray()]);
        });
    }

    /**
     * Retry a search whose planning failed (or whose planner was reaped): back to `planning`
     * (same limits), then dispatch again. A planning search is re-dispatched only once its
     * planner is stale, so repeated clicks while planning start one worker.
     */
    public function retryPlanning(string $datasetId): void
    {
        $dispatch = SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId): bool {
            $state = $this->records->searchState($datasetId);
            if ($state === null) {
                return false;
            }
            $retryable = self::planningFailed($state) || ($state->status === 'planning' && self::plannerStale($state));
            if (!$retryable) {
                return false;   // planning live, or not a planning failure (running, done, monthly_cap, …)
            }
            $state = $state->with(['status' => 'planning', 'error' => null, 'stopReason' => null, 'pending' => null,
                'planner' => self::dispatchedPlanner(($state->planner['review'] ?? true) !== false)]);
            $this->records->update($datasetId, ['search' => $state->toArray()]);
            return true;
        });
        if ($dispatch) {
            $this->searchStarter->dispatch($datasetId);
        }
    }

    /**
     * Reap a planning search whose worker is presumed dead (no progress for PLANNING_STALE_SEC):
     * `stopped`, stopReason `planning_failed`, error `worker_died` — retryable. Called from
     * reapStaleRuns, so every dataset page that unsticks runs also unsticks planning.
     */
    public function reapStalePlanning(string $datasetId): bool
    {
        return $this->reapPlanning($datasetId, static fn(SearchState $s): bool => self::plannerStale($s));
    }

    /**
     * At start (RunCoordinator::reapDeadWorkers): a planning search whose planner process is not alive here (none claimed it,
     * or its pid is no planner of this search) stops as planning failed, retryable, without waiting for PLANNING_STALE_SEC.
     */
    public function reapDeadPlanning(string $datasetId): bool
    {
        return $this->reapPlanning($datasetId, static function (SearchState $s) use ($datasetId): bool {
            $pid = (int) ($s->planner['pid'] ?? 0);
            $c = $pid > 1 ? @file_get_contents("/proc/{$pid}/cmdline") : false;
            return !(is_string($c) && str_contains($c, 'scourjet-plan.php') && str_contains($c, $datasetId));
        });
    }

    /** @param callable(SearchState): bool $dead */
    private function reapPlanning(string $datasetId, callable $dead): bool
    {
        if (($this->records->get($datasetId)->search['status'] ?? null) !== 'planning') {
            return false;   // cheap unlocked pre-check: most page loads have nothing to reap
        }
        return SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, $dead): bool {
            $state = $this->records->searchState($datasetId);
            if ($state === null || $state->status !== 'planning' || !$dead($state)) {
                return false;
            }
            if ($this->snapshots->restore($datasetId, 'planning_failed', 'worker_died')) { return true; }
            $state = $state->with(['status' => 'stopped', 'error' => 'worker_died', 'stopReason' => 'planning_failed', 'pending' => null, 'planner' => null]);
            $this->records->update($datasetId, ['search' => $state->toArray()]);
            return true;
        });
    }

    private function ownsPlanning(string $datasetId, string $token): bool
    {
        $state = $this->records->searchState($datasetId);
        return $state !== null && $state->status === 'planning' && ($state->planner['token'] ?? null) === $token;
    }

    /** A planner record for a search that has been dispatched but not yet claimed by a worker. */
    /** @param bool $review the plan-ready card after planning (see createFromPrompt) */
    private static function dispatchedPlanner(bool $review = true): array
    {
        return ['token' => null, 'pid' => null, 'at' => Clock::now(), 'review' => $review];
    }

    private static function plannerStale(SearchState $s): bool
    {
        $at = $s->planner['at'] ?? (strtotime($s->startedAt, Clock::now()) ?: 0);
        return (Clock::now() - (int) $at) > self::PLANNING_STALE_SEC;
    }

    /** Stopped by a planning failure: the worker errored, or it died and was reaped. */
    public static function planningFailed(SearchState $s): bool
    {
        return $s->status === 'stopped'
            && ($s->error === 'planning_failed' || ($s->error === 'worker_died' && $s->stopReason === 'planning_failed'));
    }

    /**
     * Why planning failed, as the search's stop reason: plan_too_long when the planner's answer ran
     * past the output limit even as a compact plan (the user is told so, with a retry); a cut answer
     * of another drafting call stays planning_failed, as it always was; llm_unavailable when the LLM
     * layer failed or none is configured; else planning_failed.
     */
    public static function failureReason(\Throwable $e, bool $noSynthesizer = false): string
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \App\Lib\Harvester\PlanTooLong) { return 'plan_too_long'; }
        }
        if (\App\Lib\Harvester\Llm\AnswerCut::is($e)) { return 'planning_failed'; }
        // The model declined the request (Llm\AnswerRefused): asking it again as it is would be declined and billed again.
        if (\App\Lib\Harvester\Llm\AnswerRefused::is($e)) { return 'request_declined'; }
        return ($noSynthesizer || self::fromLlmLayer($e)) ? 'llm_unavailable' : 'planning_failed';
    }

    /**
     * True when $e (or an exception it wraps) came from the LLM layer: a Taphra AI exception
     * (provider/HTTP/rate-limit/structured-output errors all extend Taphra\Ai\AiException) or
     * anything thrown from the App\Lib\Harvester\Llm namespace.
     */
    private static function fromLlmLayer(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \Taphra\Ai\AiException || str_starts_with(get_class($x), 'App\\Lib\\Harvester\\Llm\\')) {
                return true;
            }
        }
        return false;
    }

    /**
     * A plan drafted on its own (Setup's "Draft a plan", RunService::draftPlan): its AI charged as a planning step (counted()).
     */
    public function draftPlanCounted(string $datasetId, string $hints = ''): PlanVersion
    {
        return $this->counted($datasetId, fn(): PlanVersion => $this->draftPlan($datasetId, $hints));
    }

    /**
     * $call, AI asked for $datasetId's plan (a plan drafted from Setup, a change read before the first run: ChangeReader): a
     * planning step of its own, its AI counted as the API reports it (SpendProbe) and charged when it answers (PlanningCharge),
     * as planning's own is. One that fails is charged for what it spent too (the operator, 2026-11-23).
     * Hosted, an account that can start nothing is refused before any AI is asked, as an AI action is.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     * @throws AiActionRefused when the account cannot be charged a planning now; nothing is asked
     */
    public function counted(string $datasetId, \Closure $call): mixed
    {
        if (($why = PlanningCharge::refusal($this->records->get($datasetId))) !== null) { throw new AiActionRefused($why); }
        $probe = \App\Lib\Harvester\Llm\SpendProbe::start();
        $step = bin2hex(random_bytes(8));
        $done = false;
        try {
            $out = $call();
            $done = true;
            return $out;
        } finally {
            $usd = $probe->stop();
            if ($done) { $this->charges?->charge($datasetId, $step, $usd); }
            else { $this->charges?->absorb($datasetId, $step, $usd); }
        }
    }

    public function draftPlan(string $datasetId, string $hints = ''): PlanVersion
    {
        if ($this->drafter === null) {
            throw new \RuntimeException('RunService: draftPlan requires a PlanDrafter (an LLM).');
        }
        $ds = $this->records->get($datasetId);

        $existing = $this->plans->forDataset($datasetId);
        $maxVersion = 0;
        $previous = null;
        foreach ($existing as $pv) {
            if ($pv->version > $maxVersion) {
                $maxVersion = $pv->version;
                $previous = $pv;
            }
        }

        $body = $this->drafter->draft($ds, $previous, $hints);

        $draft = new PlanVersion(
            id: bin2hex(random_bytes(8)),
            datasetId: $datasetId,
            version: $maxVersion + 1,
            cycle: 1,
            body: $body,
            status: PlanStatus::Draft,
            provenance: ['source' => 'llm'],
            feasibility: [],
            creditEstimate: [],
            createdAt: gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            approvedAt: null,
        );

        $feasibility = $this->feasibility->assess($draft, $ds);
        $creditEstimate = $this->cost->estimate($draft, $ds);

        $draft = $draft->with(['feasibility' => $feasibility, 'creditEstimate' => $creditEstimate]);

        $this->plans->save($draft);
        return $draft;
    }

    /** @param string $source who edited it (provenance.source): the user, or the planner's self-check */
    public function editPlan(string $planVersionId, array $body, string $source = 'user'): PlanVersion
    {
        $pv = $this->plans->find($planVersionId);
        if ($pv === null) { throw new \RuntimeException("PlanVersion not found: {$planVersionId}"); }
        // Drafts and the live Approved plan are editable (approved edits in place and apply on
        // the next cycle); only historical Superseded versions are frozen.
        if (!in_array($pv->status, [PlanStatus::Draft, PlanStatus::Approved], true)) {
            throw new \RuntimeException("Cannot edit a {$pv->status->value} plan version");
        }
        // Engine v2: what the person adds to a v2 plan is theirs, run first (Engine\Plan\PersonEdits).
        $body = \App\Lib\Engine\Plan\PersonEdits::mark($pv->body, $body, $source);
        // While a pass runs on the approved plan, the edit becomes the NEXT approved version (the
        // running pass keeps the version it started with; the next pass picks this one up).
        if ($pv->status === PlanStatus::Approved && $this->hasActiveRun($pv->datasetId)) {
            return $this->newVersion($pv, $body, $source);
        }
        $updated = $pv->with(['body' => $body, 'provenance' => ['source' => $source]]);
        $this->plans->save($updated);
        return $updated;
    }

    /**
     * A change applied as the plan of the next run (a proposal applied, StrategyProposals::answer; a change read, PlanChange):
     * always a new Approved version of the search's approved plan, the highest version + 1, the one before Superseded, so a run
     * that went on keeps the plan it ran and the change shows as a version of its own. A body whose seeds changed has their
     * steps synced as editPlanTerms does; any other body is kept as it is given. Its supply and its cost are estimated again
     * from that body, as a draft's are, so the plan card's estimate is the new plan's.
     *
     * @param array<string, mixed> $body the plan's whole body, changed
     * @param string $source who changed it (provenance.source)
     */
    public function reviseForChange(string $datasetId, array $body, string $source = 'change'): PlanVersion
    {
        $pv = $this->approvedPlan($datasetId);
        if ($pv === null) { throw new \RuntimeException("No approved plan to change for {$datasetId}"); }
        $seedsChanged = array_key_exists('seeds', $body) && array_values((array) $body['seeds']) !== array_values((array) ($pv->body['seeds'] ?? []));
        if ($seedsChanged) {
            $body = self::withSeeds($body, array_values(array_map('strval', (array) ($body['queries'] ?? []))), array_values(array_map('strval', (array) $body['seeds'])));
        }
        $out = $this->newVersion($pv, $body, $source, true);
        // As a Setup edit does: a seed the change removed also leaves the dataset's seed_urls, so it is not run.
        if ($seedsChanged) { $this->dropRemovedSeeds($pv, array_values(array_map('strval', (array) $body['seeds']))); }
        return $out;
    }

    /**
     * $pv's next version, Approved with $body (the highest version + 1), saved before $pv is Superseded, so the search always
     * has an Approved plan. $estimate: its feasibility and credit estimate made from $body (as draftPlan's), else $pv's kept.
     * @param array<string, mixed> $body
     */
    private function newVersion(PlanVersion $pv, array $body, string $source, bool $estimate = false): PlanVersion
    {
        $version = 0;
        foreach ($this->plans->forDataset($pv->datasetId) as $other) { $version = max($version, $other->version); }
        $now  = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $next = new PlanVersion(
            id: bin2hex(random_bytes(8)), datasetId: $pv->datasetId, version: $version + 1, cycle: $pv->cycle,
            body: $body, status: PlanStatus::Approved, provenance: ['source' => $source],
            feasibility: $pv->feasibility, creditEstimate: $pv->creditEstimate, createdAt: $now, approvedAt: $now,
        );
        if ($estimate) {
            $ds = $this->records->get($pv->datasetId);
            $next = $next->with(['feasibility' => $this->feasibility->assess($next, $ds), 'creditEstimate' => $this->cost->estimate($next, $ds)]);
        }
        $this->plans->save($next);
        $this->plans->save($pv->with(['status' => PlanStatus::Superseded]));
        return $next;
    }

    /** One plan version by id, or null. */
    public function planVersion(string $planVersionId): ?PlanVersion
    {
        return $this->plans->find($planVersionId);
    }

    /**
     * Edit a plan's keywords and seed URLs (Setup), keeping the rest of its body. The drafter
     * lists seed URLs twice: in `seeds` and as `scrape.css` steps in `sources` (the engine's
     * steps, see PlannerPlanDrafter and EngineRunExecutor::planBody), so the steps are synced:
     * removed seeds lose their step, new ones gain one, every other step stays as it was.
     * Same rules as editPlan (a new version while a pass runs).
     *
     * @param list<string> $queries
     * @param list<string> $seeds
     */
    public function editPlanTerms(string $planVersionId, array $queries, array $seeds): PlanVersion
    {
        $pv = $this->planVersion($planVersionId);
        if ($pv === null) { throw new \RuntimeException("PlanVersion not found: {$planVersionId}"); }
        $out = $this->editPlan($planVersionId, self::withSeeds($pv->body, array_values($queries), array_values($seeds)));
        $this->dropRemovedSeeds($pv, array_values($seeds));
        return $out;
    }

    /**
     * A seed the person removed in Setup also leaves the dataset's sources.seed_urls, so it is not read:
     * the seeds the plan had and $seeds lacks. A dataset that holds none of them is not written.
     *
     * @param list<string> $seeds
     */
    private function dropRemovedSeeds(PlanVersion $before, array $seeds): void
    {
        $key = static fn($u): string => \App\Lib\Harvester\Discovery\SeedUrlsStrategy::key((string) $u);
        $removed = array_diff(array_map($key, (array) ($before->body['seeds'] ?? [])), array_map($key, $seeds));
        $ds = $this->records->get($before->datasetId);
        $have = is_array($ds->sources['seed_urls'] ?? null) ? $ds->sources['seed_urls'] : [];
        $kept = array_values(array_filter($have, static fn($u): bool => !in_array($key($u), $removed, true)));
        if (count($kept) === count($have)) { return; }
        $this->records->update($before->datasetId, ['sources' => array_replace($ds->sources, ['seed_urls' => $kept])]);
    }

    /**
     * Correct what the search looks for (the plan review's "Looking for", understand_first): the
     * kind one row is and what makes it in scope, saved as the plan's edit (editPlan: a new version
     * while a pass runs) and on the search's sources, which the row-kind check reads (entity_type).
     * The kind's other words are dropped with an edited kind (they named the old one). A kind that is
     * only a relation ("competitors") is refused; a plan with no reading is left as it is.
     */
    public function editUnderstanding(string $planVersionId, string $kind, string $criteria): PlanVersion
    {
        $pv = $this->planVersion($planVersionId);
        if ($pv === null) { throw new \RuntimeException("PlanVersion not found: {$planVersionId}"); }
        $a = \App\Lib\Harvester\Understanding\Assignment::fromArray($pv->body['understanding'] ?? null);
        if ($a === null) { throw new \RuntimeException('This plan has no reading of the request to correct.'); }
        $kind = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $kind)), 0, 80);
        $criteria = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $criteria)), 0, 200);
        if ($kind === '' || \App\Lib\Harvester\Understanding\Assignment::isRelation($kind)) {
            throw new \InvalidArgumentException('Say what one row is as a kind of thing, such as the kind of product or business.');
        }
        [$body, $sources] = PlanEdits::understanding($pv->body, $this->records->get($pv->datasetId)->sources, $kind, $criteria);
        $out = $this->editPlan($planVersionId, $body);
        $this->records->update($pv->datasetId, ['sources' => $sources]);
        return $out;
    }

    /** $body with new queries and seeds, its scrape.css steps synced to the seeds. */
    private static function withSeeds(array $body, array $queries, array $seeds): array
    {
        // The engine reads `steps` when present, else `sources` (EngineRunExecutor::planBody).
        $key   = array_key_exists('steps', $body) ? 'steps' : 'sources';
        $steps = [];
        $have  = [];
        foreach ((array) ($body[$key] ?? []) as $step) {
            $isSeed = is_array($step) && ($step['tool'] ?? '') === 'scrape.css';
            $url    = $isSeed ? (string) ($step['params']['url'] ?? '') : '';
            if ($isSeed && $url !== '') {
                if (!in_array($url, $seeds, true) || isset($have[$url])) { continue; }   // removed (or duplicate) seed
                $have[$url] = true;
            }
            $steps[] = $step;
        }
        foreach ($seeds as $url) {
            if (!isset($have[$url])) {
                $steps[] = ['tool' => 'scrape.css', 'params' => ['url' => $url], 'purpose' => self::SEED_ADDED];
            }
        }
        return array_replace($body, ['queries' => $queries, 'seeds' => $seeds, $key => $steps]);
    }

    /** True while one of the dataset's runs is queued or running. */
    private function hasActiveRun(string $datasetId): bool
    {
        foreach ($this->runs->forDataset($datasetId) as $r) {
            if (in_array($r->status, [RunStatus::Queued, RunStatus::Running], true)) { return true; }
        }
        return false;
    }

    /**
     * $planVersionId becomes the search's plan (Approved: the one its passes run), the one before Superseded. $stamp: approved now
     * (approvedAt); false: the plan a search waits on its plan-ready card with, approved once its run's first pass starts
     * (confirmPlan: the person's Proceed, never a first look).
     */
    public function approvePlan(string $planVersionId, bool $stamp = true): PlanVersion
    {
        $pv = $this->plans->find($planVersionId);
        if ($pv === null) { throw new \RuntimeException("PlanVersion not found: {$planVersionId}"); }

        // Supersede any previously-Approved versions for the same dataset
        foreach ($this->plans->forDataset($pv->datasetId) as $existing) {
            if ($existing->id !== $pv->id && $existing->status === PlanStatus::Approved) {
                $this->plans->save($existing->with(['status' => PlanStatus::Superseded]));
            }
        }

        $approved = $pv->with([
            'status' => PlanStatus::Approved,
            'approvedAt' => $stamp ? gmdate('Y-m-d\TH:i:s\Z', Clock::now()) : null,
        ]);
        $this->plans->save($approved);
        return $approved;
    }

    /**
     * The search's plan approved now, when it is not yet (approvePlan without its stamp): its run's first pass starts. Nothing for
     * a plan approved before, or a search with none.
     */
    public function confirmPlan(string $datasetId): void
    {
        $pv = $this->approvedPlan($datasetId);
        if ($pv !== null && $pv->approvedAt === null) {
            $this->plans->save($pv->with(['approvedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]));
        }
    }

    /** The latest Approved plan version for a dataset, or null when none is approved. */
    public function approvedPlan(string $datasetId): ?PlanVersion
    {
        $plan = null;
        foreach ($this->plans->forDataset($datasetId) as $pv) {
            if ($pv->status === PlanStatus::Approved && ($plan === null || $pv->version > $plan->version)) {
                $plan = $pv;
            }
        }
        return $plan;
    }

    public function getPlan(string $datasetId): ?PlanVersion
    {
        $versions = $this->plans->forDataset($datasetId);

        $latestDraft = null;
        $latestApproved = null;

        foreach ($versions as $pv) {
            if ($pv->status === PlanStatus::Draft) {
                if ($latestDraft === null || $pv->version > $latestDraft->version) {
                    $latestDraft = $pv;
                }
            } elseif ($pv->status === PlanStatus::Approved) {
                if ($latestApproved === null || $pv->version > $latestApproved->version) {
                    $latestApproved = $pv;
                }
            }
        }

        return $latestDraft ?? $latestApproved;
    }
}
