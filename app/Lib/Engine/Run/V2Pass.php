<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\DecidingModel;
use App\Lib\Engine\Log\PassRecorder;
use App\Lib\Engine\Log\PlanningEvents;
use App\Lib\Engine\Memory\CompositeSourceMemory;
use App\Lib\Engine\Memory\SourceMemory;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * Builds engine v2's action loop for one pass: the plan's priors (its ranks, the person's sources), what past runs of
 * the same kind of row remember (SourceMemory: v2's own, with what v1's searches learned about sites), the columns a row
 * is worth more for (the search's, less those the person hid), and the reconsideration between batches when a deciding
 * model is wired. What one pass hands the next (the steering its last review saw) is kept per search under
 * <storage>/engine-v2/. With the planning log on (Engine\Log), a pass's choices and outcomes are recorded in its storage's
 * planning-log/ (recorder()); a V2Pass with no storage records nothing.
 */
final class V2Pass
{
    /**
     * @param ?\Closure(?LlmMeter): Llm $deciding the deciding model's client for one pass, metered on the pass's own meter
     *        (its AI is the pass's, billed and capped with it); null: no reconsideration
     */
    public function __construct(
        private readonly ?SourceMemory $memory = null,
        private readonly ?\Closure $deciding = null,
        private readonly string $model = '',
        private readonly ?string $stateDir = null,
        /** The storage the pass's planning log is written in (null: none, nothing is recorded). */
        private readonly ?string $storageDir = null,
        /**
         * @var ?\Closure(?LlmMeter): Llm the judged samples' client for one pass (the fast model, metered on the pass's meter;
         * the parked source_samples); null: no samples
         */
        private readonly ?\Closure $sampleJudge = null,
    ) {}

    /**
     * The install's: its memory in the storage's knowledge folder with v1's learned store beside it, the deciding model for
     * reconsiderations, the fast model for the judged samples.
     */
    public static function wired(string $storageDir, Llm $llm): self
    {
        return new self(CompositeSourceMemory::inStorage($storageDir), static fn(?LlmMeter $meter): Llm => DecidingModel::client($llm, Reconsider::PURPOSE, $meter),
            DecidingModel::name(), rtrim($storageDir, '/') . '/engine-v2', $storageDir, static fn(?LlmMeter $meter): Llm => self::sampleClient($llm, $meter));
    }

    /**
     * The judged samples' client: the fast model on the pass's meter under its own purpose (SourceSamples::PURPOSE), as the
     * row-kind net's client is made (RunServiceFactory); a test's own client is used as it is.
     */
    private static function sampleClient(Llm $base, ?LlmMeter $meter): Llm
    {
        return $base instanceof \App\Lib\Harvester\Llm\TaphraLlm
            ? new \App\Lib\Harvester\Llm\TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), $meter, SourceSamples::PURPOSE, $base->providerName())
            : $base;
    }

    /**
     * The planning log of a pass of $d in this storage (null: the log is off, or this V2Pass has no storage). Never fails.
     */
    public function recorder(Dataset $d, ?string $runId): ?PassRecorder
    {
        $log = PlanningEvents::open($this->storageDir, $d->workspaceId, $d->id);
        $search = is_string($d->search['id'] ?? null) && $d->search['id'] !== '' ? (string) $d->search['id'] : null;
        return $log !== null ? new PassRecorder($log, $d->id, $search, $runId) : null;
    }

    /**
     * @param array<string, mixed> $planBody
     * @param \Closure(): SteeringProfile $steering the search's steering now
     * @param \Closure(): list<array<string, mixed>> $rows the search's stored rows
     * @param ?SuggestionBox $box where the reconsideration's suggestions wait for the person as cards, and the accepted ones
     *        come back (the parked reconsider_cards; null: said in the Log only)
     * @param ?\App\Lib\Harvester\Money\AccountRate $rate the pass's account rate, read once a pass (hosted: a step's AI weighed and
     *        a sample's AI said in credits at it; null: the stand-in weight, and dollars of AI)
     */
    public function loop(array $planBody, Dataset $d, ?\Closure $steering = null, ?\Closure $rows = null, float $aiCapUsd = 0.0, int $creditCap = 0,
        ?LlmMeter $meter = null, ?PassRecorder $log = null, ?SuggestionBox $box = null, ?\App\Lib\Harvester\Money\AccountRate $rate = null): ActionLoop
    {
        // Each source's first rows checked before more is spent on it (parked source_samples), against what one row is (the
        // search's kind as the dataset says it, else as its plan does) and the request's own checks on its columns.
        $samples = $this->sampleJudge !== null && SourceSamples::on()
            ? new SourceSamples(new \App\Lib\Harvester\Judge\KindCheck(($this->sampleJudge)($meter)), self::kindSources($d->sources, $planBody), $d->objective,
                static fn(): float => $meter?->usdSpent() ?? 0.0, $log, null, $d->schema, $rate)
            : null;
        $remembered = $this->memory?->familyPriors($d) ?? [];
        $model = new ActionModel(PlanPriors::fromPlanBody($planBody, $remembered));
        // A search's result pages weighed by the local reranker's score against the request (parked model_rank; off: null).
        $model->useRanker(PageRanker::forPass($d, $planBody));
        // The families the person stopped in an earlier round or run stay stopped.
        foreach ($box !== null ? Suggestions::leftByPerson($d) : [] as $left) { $model->leaveForPerson($left['family'], $left['label']); }
        $reconsider = $this->deciding !== null
            ? new Reconsider(($this->deciding)($meter), $this->model, $planBody, $d->objective, $steering ?? static fn(): SteeringProfile => SteeringProfile::empty(),
                $rows ?? static fn(): array => [], $aiCapUsd, $creditCap, $this->state($d)['steering_seen'] ?? null, $log, $box)
            : null;
        return new ActionLoop($model, new StopRules(), $reconsider, array_values(array_map('strval', (array) ($d->output['hidden_columns'] ?? []))), $log, $samples,
            CrawlAction::on() ? static fn(LoopParts $p): ?CrawlAction => CrawlAction::forPass($p->stepper->crawl(), $log) : null,
            // What the install knows of reading each host's page types (parked read_failure_feedback): weighed and kept.
            \App\Lib\Engine\Access\ReadFeedback::forStorage($this->storageDir),
            // Weak rows wait to count until the other sources had their turn (parked weak_rows_wait).
            WeakRows::on() ? WeakRows::forSchema((array) $d->schema, array_values(array_map('strval', (array) ($d->output['hidden_columns'] ?? [])))) : null,
            // A first answer's cited pages, read as the pass's starting candidates (parked scout_answer; none in the plan: null).
            \App\Lib\Engine\Scout\ScoutReads::forPass($planBody),
            // A step's AI weighed at the account's own rate (hosted), else the stand-in weight.
            $rate);
    }

    /**
     * The sources the row-kind check reads what one row is from (KindCheck::resolved): the dataset's, with the plan's entity
     * type and its words where the dataset states none (as the pass reads them: EngineRunExecutor::passSources).
     *
     * @param array<string, mixed> $sources @param array<string, mixed> $planBody @return array<string, mixed>
     */
    private static function kindSources(array $sources, array $planBody): array
    {
        $type = is_string($planBody['entity_type'] ?? null) ? trim($planBody['entity_type']) : '';
        if (trim((string) ($sources['entity_type'] ?? '')) === '' && $type !== '') {
            $sources['entity_type'] = $type;
            $terms = array_values(array_filter(array_map('strval', (array) ($planBody['entity_terms'] ?? [])), static fn(string $t): bool => trim($t) !== ''));
            if ($terms !== [] && empty($sources['entity_terms'])) { $sources['entity_terms'] = $terms; }
        }
        return $sources;
    }

    /** At the pass end: what each family did is remembered for the next searches of the kind, and the search's state kept. */
    public function remember(Dataset $d, array $trace): void
    {
        $seen = $trace['reconsider']['steering_seen'] ?? null;
        if (is_string($seen) && $this->stateDir !== null) {
            @mkdir($this->stateDir, 0775, true);
            file_put_contents($this->stateFile($d), (string) json_encode(['steering_seen' => $seen]), LOCK_EX);
        }
        $this->memory?->record($d, $trace);
    }

    /** What a replay needs to start this pass as it started: the memory as read (null: none). @return ?array<string, mixed> */
    public function snapshot(Dataset $d): ?array
    {
        return $this->memory instanceof \App\Lib\Engine\Memory\MemorySnapshots ? $this->memory->snapshot($d) : null;
    }

    /** @return array<string, mixed> */
    private function state(Dataset $d): array
    {
        if ($this->stateDir === null || !is_file($this->stateFile($d))) { return []; }
        $s = json_decode((string) file_get_contents($this->stateFile($d)), true);
        return is_array($s) ? $s : [];
    }

    private function stateFile(Dataset $d): string
    {
        return $this->stateDir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $d->id) . '.json';
    }
}
