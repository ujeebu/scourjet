<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\DedupKey;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, FeedbackDraft};
use App\Lib\Harvester\Feedback\{CellMarks, LabelStore, MarkFacts, MarkLabels, MarkReason};
use App\Lib\Harvester\Repository\{RunRepository, SteeringNotesStore, SteeringProfileRepository};
use App\Lib\Harvester\Steering\{CycleReviewer, FeedbackInterpreter, FeedbackProposer, SteeringProfile};

/**
 * The user's review of a dataset and what it steers: keep/cut marks (saved at once, interpreted
 * at a pass boundary), feedback and steer-box guidance folded into the SteeringProfile, the
 * on-demand cycle review, and Clear rows. Marks change rows under the row lock only; Clear rows
 * takes the search lock (SearchLoop's) and writes the record through DatasetRecords inside it.
 *
 * Every mark (a row's keep or cut with its reason code, a cell marked wrong, a clear) is also a
 * labelled example in the workspace's LabelStore, appended after the row lock is released (the
 * store's lock is a leaf), and the site facts the marks agree on are derived from them (MarkFacts).
 *
 * Every AI call made here (the steering note, the review, the feedback draft and apply, the marks'
 * interpretation) is an action of its own (AiActions): refused before the AI is asked when the
 * budgets or the account cannot fund it, metered from the API's usage, recorded, and billed hosted.
 */
final class ReviewWorkflow
{
    /** Longest keep/cut reason kept, in characters. */
    public const REASON_MAX = 300;

    /** Rows sent to the interpreter per pass boundary (the most recent marks win). */
    private const MARKS_PER_INTERPRETATION = 100;

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly RunRepository $runs,
        private readonly PlanWorkflow $plans,
        private readonly FrontierService $frontiers,
        private readonly PageCacheService $pageCaches,
        private readonly ?SearchLoop $searchLoop = null,
        private readonly ?LlmBudget $llmBudget = null,
        private readonly ?FeedbackProposer $feedbackProposer = null,
        private readonly ?FeedbackInterpreter $feedbackInterpreter = null,
        private readonly ?SteeringProfileRepository $steering = null,
        private readonly ?CycleReviewer $cycleReviewer = null,
        private readonly ?\App\Lib\Harvester\Llm\LlmLog $llmLog = null,
        private readonly ?LabelStore $labels = null,
        private readonly ?MarkFacts $facts = null,
        /** Marks on values a learned recipe read count against the recipe. */
        private readonly ?\App\Lib\Harvester\Knowledge\RecipeMarks $recipeMarks = null,
        /** Marks on a row count against the tool that found it (its learned right rows: Knowledge\ToolMarks). */
        private readonly ?\App\Lib\Harvester\Knowledge\RulesStore $toolRules = null,
        /** Each AI call here, metered, gated and billed as a person's action (null: made as it is, counted nowhere). */
        private readonly ?AiActions $actions = null,
        /** A steering note read for the next pass's searches (parked: relation_direction). */
        private readonly ?\App\Lib\Harvester\Steering\NoteSearches $noteSearches = null,
        /** The engine's strategy changes as the person's proposals (parked: strategy_approval). */
        private readonly ?StrategyProposals $proposals = null,
        /**
         * Whose host knowledge a mark teaches (KnowledgeScope): hosted, the marking workspace's own, so $facts, $recipeMarks
         * and $toolRules are only the shape of what is written there; null or one store: those as they are.
         */
        private readonly ?\App\Lib\Harvester\Knowledge\KnowledgeScope $knowledge = null,
    ) {}

    /** The site facts the marks of $ds's workspace agree on go to that workspace's host knowledge. */
    private function factsOf(Dataset $ds): ?MarkFacts
    {
        return $this->facts === null || $this->knowledge === null || !$this->knowledge->perWorkspace() ? $this->facts
            : $this->facts->withSink(new \App\Lib\Harvester\Feedback\HostKnowledgeFacts($this->knowledge->forDataset($ds)));
    }

    /** A mark on a value a recipe read counts against that recipe in $ds's workspace's rules store. */
    private function recipeMarksOf(Dataset $ds): ?\App\Lib\Harvester\Knowledge\RecipeMarks
    {
        return $this->recipeMarks === null || $this->knowledge === null || !$this->knowledge->perWorkspace() ? $this->recipeMarks
            : $this->recipeMarks->withStore($this->knowledge->rules($ds->workspaceId));
    }

    /** The rules store the marks on $ds's rows count against its tools in: its workspace's. */
    private function toolRulesOf(string $datasetId): ?\App\Lib\Harvester\Knowledge\RulesStore
    {
        if ($this->toolRules === null || $this->knowledge === null || !$this->knowledge->perWorkspace()) { return $this->toolRules; }
        return $this->knowledge->rules($this->records->get($datasetId)->workspaceId);
    }

    /**
     * $call, the AI of an action of $kind on $datasetId (AiActions::run).
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     * @throws AiActionRefused
     */
    private function act(string $datasetId, string $kind, \Closure $call, ?string $actionId = null, string $runId = '', bool $defer = false): mixed
    {
        return $this->actions !== null ? $this->actions->run($datasetId, $kind, $call, $actionId, $runId, $defer) : $call();
    }

    /** The steering note read with its charge held back (steerProfile(..., deferCharge: true)), charged now (AiActions::charge). */
    public function chargeSteering(string $datasetId): void
    {
        $this->actions?->charge($datasetId, 'steer');
    }

    /**
     * Whether the steering note $guidance could be read for $datasetId now, by the rule its call meets when it is made (the
     * budgets, the account's funds, the call at its worst): asked before its "Apply this change" card. @throws AiActionRefused
     */
    public function checkAiAction(string $datasetId, string $guidance = ''): void
    {
        if ($this->actions === null) { return; }
        if ($this->feedbackInterpreter === null || $this->steering === null || trim($guidance) === '') {
            $this->actions->check($datasetId);
            return;
        }
        $prior = $this->steering->find($datasetId) ?? SteeringProfile::empty();
        $ds = $this->records->get($datasetId);
        [$messages, $opts] = $this->feedbackInterpreter->call($ds->objective, [], $prior, $guidance, AiActions::maxTokens('steer', $prior), self::columnsOf($ds));
        $this->actions->check($datasetId, (string) $opts['model'], \App\Lib\Harvester\Llm\TaphraLlm::promptText($messages, FeedbackInterpreter::schema()),
            \App\Lib\Harvester\Llm\TaphraLlm::outputRoom('extract', $opts), 'steer');
    }

    /**
     * Whether one AI call for $datasetId ($model, its prompt and schema as text, its output room) could be paid for now: the
     * budgets, and hosted the account's funds for the call at its worst (the content check's, before it is asked after the
     * first pass). @throws AiActionRefused
     */
    public function checkAiCall(string $datasetId, string $model, string $promptText, int $outputRoom): void
    {
        $this->actions?->check($datasetId, $model, $promptText, $outputRoom);
    }

    public function proposeFeedback(string $datasetId): FeedbackDraft
    {
        if ($this->feedbackProposer === null) {
            throw new \RuntimeException('RunService: proposeFeedback() requires a FeedbackProposer.');
        }

        $ds = $this->records->get($datasetId);
        $rows = $this->rows->rows($datasetId, ['includeCut' => true]);

        // Convert DatasetRow[] to plain arrays for FeedbackProposer
        $rowArrays = array_map(static fn(DatasetRow $r): array => $r->fields, $rows);

        // Extract schema field names
        $schemaFieldNames = array_map(
            static fn(array $f): string => (string) ($f['name'] ?? ''),
            $ds->schema
        );
        $schemaFieldNames = array_values(array_filter($schemaFieldNames));

        $feedbackConfig = [
            'ai_row_feedback'  => 'auto',
            'ai_row_threshold' => 300,
            'max_ai_rows'      => 50,
        ];

        $raw = $this->act($datasetId, 'propose', fn(): array => $this->feedbackProposer->propose(
            $ds->objective,
            $rowArrays,
            $schemaFieldNames,
            $feedbackConfig,
            AiActions::maxTokens('propose'),
        ));

        return FeedbackDraft::fromArray($raw);
    }

    /**
     * The most recent cycle review persisted for this dataset (on the latest run),
     * or null if none has been generated yet. Lets the UI re-show a review without
     * spending LLM credits to regenerate it.
     *
     * @return array{insights:list<string>, suggested_queries:list<string>, suggested_seeds:list<string>, notes:string}|null
     */
    public function storedReview(string $datasetId): ?array
    {
        $latest = $this->runs->forDataset($datasetId)[0] ?? null;
        $review = $latest?->summary['review'] ?? null;
        return is_array($review) ? $review : null;
    }

    /**
     * Post-cycle review (on-demand): ScourJet's LLM analyses what this dataset has
     * collected - field coverage and source mix derived from the rows - and proposes
     * how the next cycle could do better. The user edits the result before drafting
     * a fresh plan from it.
     *
     * @return array{insights:list<string>, suggested_queries:list<string>, suggested_seeds:list<string>, notes:string}
     */
    public function reviewCycle(string $datasetId): array
    {
        if ($this->cycleReviewer === null) {
            throw new \RuntimeException('RunService: reviewCycle() requires a CycleReviewer.');
        }
        $ds   = $this->records->get($datasetId);
        $rows = $this->rows->rows($datasetId, ['includeCut' => true]);

        $fieldNames = array_values(array_filter(array_map(
            static fn(array $f): string => (string) ($f['name'] ?? ''),
            $ds->schema
        )));

        $n = count($rows);
        $counts = [];
        $sources = [];
        $sample = [];
        $keptHosts  = [];  // hosts on rows the operator marked "keep" — steer the review toward these
        $cutHosts   = [];  // hosts on rows the operator marked "cut"  — steer the review away from these
        $cutReasons = [];  // their stated cut reasons — quality criteria to screen suggestions against
        foreach ($rows as $r) {
            $a = $r->toArray();
            $f = $a['fields'] ?? [];
            foreach ($fieldNames as $fn) {
                if (\App\Lib\Harvester\Enrich\RowPages::isVerified($r, $fn)) { $counts[$fn] = ($counts[$fn] ?? 0) + 1; }
            }
            $host = (string) ($a['source']['host'] ?? '');
            $sources[$host !== '' ? $host : 'unknown'] = ($sources[$host !== '' ? $host : 'unknown'] ?? 0) + 1;
            $state = (string) ($a['reviewState'] ?? '');
            if ($host !== '' && $state === 'kept') { $keptHosts[$host] = ($keptHosts[$host] ?? 0) + 1; }
            if ($host !== '' && $state === 'cut')  { $cutHosts[$host]  = ($cutHosts[$host] ?? 0) + 1; }
            if ($state === 'cut') {
                $reason = trim((string) ($a['reviewReason'] ?? ''));
                if ($reason !== '') { $cutReasons[$reason] = true; }
            }
            if (count($sample) < 12) { $sample[] = $f; }
        }
        $coverage = [];
        foreach ($fieldNames as $fn) { $coverage[$fn] = $n > 0 ? (int) round(($counts[$fn] ?? 0) / $n * 100) : 0; }
        arsort($sources);
        arsort($keptHosts);
        arsort($cutHosts);

        $plan = $this->plans->getPlan($datasetId);
        $currentQueries = $plan !== null
            ? array_values(array_filter(array_map('strval', (array) ($plan->body['queries'] ?? $plan->body['seeds'] ?? []))))
            : [];

        // Hosts the engine can't mine (social/maps blocklist + this job's exclude_hosts) —
        // so the reviewer proposes only actionable, extractable directory/registry sources.
        // Also fold in hosts the LAST run found blocked/empty (bot-walled): re-suggesting them
        // just burns credits, so the reviewer should route around them.
        $blockedLastRun = (array) (($this->runs->forDataset($datasetId)[0]?->summary['retrospective']['source_diagnostics']['blocked'] ?? []));
        $excludedHosts = array_values(array_unique(array_merge(
            \App\Lib\Harvester\NonSourceHosts::all(),
            array_map('strval', (array) ($ds->sources['exclude_hosts'] ?? [])),
            array_map('strval', $blockedLastRun),
        )));

        // The operator's keep/cut marks are the strongest steer — feed them to the reviewer
        // so its suggestions lean toward kept sources and away from cut ones (and their reasons).
        // Also pass the operator's free-text "note for the next cycle" (accumulated in the
        // SteeringProfile) so the review honors it directly.
        $guidance = '';
        if ($this->steering !== null) {
            $guidance = trim((string) ($this->steering->find($datasetId)?->guidance ?? ''));
        }
        $feedback = [
            'kept_hosts'  => array_slice(array_keys($keptHosts), 0, 12),
            'cut_hosts'   => array_slice(array_keys($cutHosts), 0, 12),
            'cut_reasons' => array_slice(array_keys($cutReasons), 0, 8),
            'guidance'    => $guidance,
        ];

        $review = $this->act($datasetId, 'review', fn(): array => $this->cycleReviewer->review(
            $ds->objective,
            $fieldNames,
            ['rows' => $n, 'coverage_pct' => $coverage, 'sources' => array_slice($sources, 0, 10, true)],
            $sample,
            $currentQueries,
            $excludedHosts,
            $feedback,
            AiActions::maxTokens('review'),
        ));

        // Persist on the latest run so the review survives a page reload — regenerating
        // it costs LLM credits, so we never want to silently throw it away.
        $latest = $this->runs->forDataset($datasetId)[0] ?? null;
        if ($latest !== null) {
            $summary = $latest->summary;
            $summary['review'] = $review + ['generated_at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
            $this->runs->save($latest->with(['summary' => $summary]));
        }

        return $review;
    }

    /**
     * Set the review mark of the given rows right away: 'keep' -> kept, 'cut' -> cut,
     * 'clear' -> pending, 'restore' -> kept (the workbook's Restore on a cut row: the person says
     * the cut was wrong, so the row is locked against the automatic cuts, as a kept row is; no
     * reason is asked, and it is labelled as a keep). Rows are updated in place, never deleted (the
     * workbook stream's row cursor depends on that). Ids that don't belong to $datasetId are ignored.
     *
     * A reason code (MarkReason: a cut's or a keep's own) sent with the mark is saved with it; a
     * code that is not the mark's own is dropped. A reason text without a code is mapped to one by
     * keyword; a restore takes neither. Each mark is appended to the workspace's labels.
     *
     * @param list<string> $rowIds
     * @param array<string,string> $reasons rowId => why (optional; trimmed, kept to REASON_MAX characters)
     * @param array<string,string> $codes rowId => reason code (optional)
     * @return list<DatasetRow> the rows that were marked
     */
    public function markRows(string $datasetId, array $rowIds, string $mark, array $reasons = [], array $codes = [], string $user = ''): array
    {
        return $this->markRowsWithBefore($datasetId, $rowIds, $mark, $reasons, $codes, $user)[0];
    }

    /**
     * markRows, with what each row marked was before, as read under its lock (Marks\MarkUndo keeps it for Undo).
     * @return array{0: list<DatasetRow>, 1: list<array{id: string, state: string, reason: ?string, code: ?string, mark_note: ?array}>} the rows marked and what each was before
     */
    public function markRowsWithBefore(string $datasetId, array $rowIds, string $mark, array $reasons = [], array $codes = [], string $user = ''): array
    {
        $state = ['keep' => 'kept', 'cut' => 'cut', 'clear' => 'pending', 'restore' => 'kept'][$mark]
            ?? throw new \InvalidArgumentException("Unknown row mark: {$mark}");
        if ($mark === 'restore') { [$reasons, $codes] = [[], []]; }   // a restore takes no reason or code; the cut's are dropped with it
        $out = [];
        $before = [];
        foreach (array_unique($rowIds) as $rowId) {
            // The row is re-read under the row lock and only its mark changes, so a concurrent merge
            // into it is kept (and the merge, re-reading too, keeps this mark). Marks are not row
            // updates: they take no row rev.
            $was = null;
            $row = $this->rows->markRow($datasetId, (string) $rowId, static function (DatasetRow $row) use ($state, $mark, $reasons, $codes, &$was): DatasetRow {
                $was = self::markOf($row);
                // A reason sent with the mark replaces the old one (blank = none). Without one, marking
                // the same state again keeps it; a different state, or clearing, drops it. So does the code.
                $again = $state !== 'pending' && $row->reviewState === $state;
                if ($state !== 'pending' && array_key_exists($row->id, $reasons)) {
                    $reason = mb_substr(trim((string) $reasons[$row->id]), 0, self::REASON_MAX);
                    $reason = $reason === '' ? null : $reason;
                } else {
                    $reason = $again ? $row->reviewReason : null;
                }
                $code = (string) ($codes[$row->id] ?? '');
                if ($state === 'pending') {
                    $code = null;
                } elseif ($code !== '' && MarkReason::valid($mark, $code)) {
                    // the code sent
                } elseif ($again && $row->reviewCode !== null) {
                    $code = $row->reviewCode;
                } else {
                    $code = $reason !== null ? MarkReason::fromText($state, $reason) : null;
                }
                // A reason the person gave is tagged as theirs (notes.mark): the marks' reading checks the person's words only, never
                // the engine's own cut reasons (RelevanceCuts, the steering's cuts), which carry notes of their own.
                $notes = $reason !== null ? ['mark' => ['at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]] + $row->notes : array_diff_key($row->notes, ['mark' => true]);
                return $row->with(['reviewState' => $state, 'reviewReason' => $reason, 'reviewCode' => $code, 'notes' => $notes]);
            });
            if ($row !== null && $was !== null) { $out[] = $row; $before[] = $was; }
        }
        $this->label($datasetId, $out, $mark === 'restore' ? 'keep' : $mark, null, $user);
        $this->toolMarks($datasetId, $out);
        return [$out, $before];
    }

    /**
     * Undo of a row mark (Marks\MarkUndo): each row of $before whose state is still the one the mark gave it ($after) goes
     * back to its state, reason, code and note exactly; a row that changed since is left as it is. The rows put back are
     * labelled as their state again (keep, cut or clear), and counted against their tool again, as a mark is.
     *
     * @param list<array> $before @param array<string, string> $after row id => the state the mark gave it
     * @return list<DatasetRow> the rows put back
     */
    public function restoreMarks(string $datasetId, array $before, array $after, string $user = ''): array
    {
        $out = [];
        foreach ($before as $b) {
            $id = (string) ($b['id'] ?? '');
            if (!isset($after[$id]) || !in_array($b['state'] ?? null, ['pending', 'kept', 'cut'], true)) { continue; }
            $put = false;   // the row is read back unchanged when it changed since (the change gives nothing)
            $row = $this->rows->markRow($datasetId, $id, static function (DatasetRow $row) use ($b, $after, $id, &$put): ?DatasetRow {
                if ($row->reviewState !== $after[$id]) { return null; }   // changed since: left as it is
                $put = true;
                $notes = is_array($b['mark_note'] ?? null) ? ['mark' => $b['mark_note']] + array_diff_key($row->notes, ['mark' => true]) : array_diff_key($row->notes, ['mark' => true]);
                return $row->with(['reviewState' => (string) $b['state'], 'reviewReason' => $b['reason'] ?? null, 'reviewCode' => $b['code'] ?? null, 'notes' => $notes]);
            });
            if ($row !== null && $put) { $out[] = $row; }
        }
        foreach (['kept' => 'keep', 'cut' => 'cut', 'pending' => 'clear'] as $state => $mark) {
            $this->label($datasetId, array_values(array_filter($out, static fn(DatasetRow $r): bool => $r->reviewState === $state)), $mark, null, $user);
        }
        $this->toolMarks($datasetId, $out);
        return $out;
    }

    /** A row's mark as Undo puts it back. @return array{id: string, state: string, reason: ?string, code: ?string, mark_note: ?array} */
    private static function markOf(DatasetRow $row): array
    {
        return ['id' => $row->id, 'state' => $row->reviewState, 'reason' => $row->reviewReason, 'code' => $row->reviewCode,
            'mark_note' => is_array($row->notes['mark'] ?? null) ? $row->notes['mark'] : null];
    }

    /** The rows as marked count against the tool that found them, or no longer do (Knowledge\ToolMarks). A failure is logged. @param list<DatasetRow> $rows */
    private function toolMarks(string $datasetId, array $rows): void
    {
        if ($this->toolRules === null || $rows === []) { return; }
        try {
            \App\Lib\Harvester\Knowledge\ToolMarks::noteMarks($this->toolRulesOf($datasetId), $datasetId, $rows);
        } catch (\Throwable $e) {
            error_log('SJ tool marks failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * Mark one cell of a row: $code a cell reason (MarkReason::CELL), or 'clear'. Every mark takes
     * the value out of the row (its export, coverage, dedup key and merge keys) and keeps it, so
     * clearing the mark puts it back (CellMarks). A wrong column may move the value to $moveTo, an
     * empty column of a compatible type. The row's dedup key is computed again. Null when the
     * row, the column, the code or the move is refused, or the cell is empty.
     */
    public function markCell(string $datasetId, string $rowId, string $column, string $code, string $text = '', string $user = '', ?string $moveTo = null): ?DatasetRow
    {
        return $this->markCellWithBefore($datasetId, $rowId, $column, $code, $text, $user, $moveTo)[0];
    }

    /**
     * markCell, with the mark the cell had before ({code, text, moved_to}, null for none), for Undo (Marks\MarkUndo).
     * @return array{0: ?DatasetRow, 1: ?array{code: string, text: string, moved_to: ?string}}
     */
    public function markCellWithBefore(string $datasetId, string $rowId, string $column, string $code, string $text = '', string $user = '', ?string $moveTo = null): array
    {
        if ($code !== 'clear' && !MarkReason::valid('cell', $code)) {
            return [null, null];
        }
        $ds = $this->records->get($datasetId);
        $kinds = MarkLabels::fieldTypes($ds->schema);
        $moveTo = $moveTo !== null && $moveTo !== '' ? $moveTo : null;
        if (!isset($kinds[$column]) || ($moveTo !== null && ($code !== 'wrong_column' || !self::movable($ds->schema, $column, $moveTo)))) {
            return [null, null];
        }
        $spec = $ds->dedupKey;
        $before = null;
        $row = $this->rows->markRow($datasetId, $rowId, static function (DatasetRow $row) use ($column, $code, $text, $kinds, $moveTo, $spec, &$before): ?DatasetRow {
            $empty = static fn($v): bool => $v === null || (is_string($v) && trim($v) === '');
            if ($code !== 'clear' && ($empty($row->fields[$column] ?? null) || ($moveTo !== null && !$empty($row->fields[$moveTo] ?? null)))) {
                return null;   // nothing to mark, or a move over a value
            }
            $before = $row;
            $next = CellMarks::mark($row, $column, $code, $text, null, $kinds[$column], $moveTo);
            return $next->with(['dedupKey' => DedupKey::for($next->fields, $spec !== [] ? $spec : array_keys($next->fields))]);
        });
        if ($row === null || $before === null) {
            return [null, null];
        }
        // A clear is labelled with the value it puts back; a mark with the value it was given.
        $this->label($datasetId, [$code === 'clear' ? $row : $before], $code === 'clear' ? 'clear' : 'cell', $column, $user,
            $code === 'clear' ? null : $code, $text, $moveTo !== null ? ['moved_to' => $moveTo] : []);
        $this->toolMarks($datasetId, [$row]);
        $was = $before->cellMarks[$column] ?? null;
        return [$row, is_array($was) && isset($was['code'])
            ? ['code' => (string) $was['code'], 'text' => (string) ($was['text'] ?? ''), 'moved_to' => isset($was['moved_to']) ? (string) $was['moved_to'] : null] : null];
    }

    /** True when a value of $from may move to $to: another column of the same type, or a plain text one. */
    public static function movable(array $schema, string $from, string $to): bool
    {
        $types = \App\Lib\Harvester\Entity\SchemaFields::types($schema);
        if ($from === $to || !isset($types[$from], $types[$to])) {
            return false;
        }
        return $types[$from] === $types[$to] || in_array($types[$to], ['string', 'text'], true);
    }

    /**
     * Append the marks to the workspace's labels and derive the site facts they agree on. A
     * failure is logged: the mark itself is saved.
     *
     * @param list<DatasetRow> $rows the rows as marked
     */
    private function label(string $datasetId, array $rows, string $mark, ?string $column, string $user, ?string $code = null, string $text = '', array $extra = []): void
    {
        if ($this->labels === null || $rows === []) {
            return;
        }
        try {
            $ds = $this->records->get($datasetId);
            $user = $user !== '' ? $user : 'local';
            $added = [];
            foreach ($rows as $r) {
                // A cut with no reason given is labelled `other`, as MarkReason::of reads it.
                $added[] = $this->labels->append($ds->workspaceId, ($column === null
                    ? MarkLabels::of($ds, $r, $mark, $mark === 'clear' ? null : MarkReason::of($r), (string) ($r->reviewReason ?? ''), $user)
                    : MarkLabels::of($ds, $r, $mark, $code, $text, $user, $column)) + $extra);
            }
            $this->factsOf($ds)?->derive($ds->workspaceId, $added);
            $this->recipeMarksOf($ds)?->note($added);
            // A v2 search's marks are weak labels of the planning log, in the storage the label store is in (Engine\Log).
            $dir = $this->labels->dir();
            \App\Lib\Engine\Log\Labels::marks($dir !== null ? dirname($dir) : null, $ds, $added);
        } catch (\Throwable $e) {
            error_log('SJ mark labels failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }

    }

    /**
     * At a pass boundary: if the dataset's keep/cut marks changed since they were last
     * interpreted (the digest kept in dataset stats.marks_digest), fold the current kept/cut set
     * into the SteeringProfile with ONE interpreter call. Cleared marks are simply absent from
     * that set. Skipped when the monthly LLM budget is spent, or the account cannot fund the call
     * (AiActions: the reading of the marks is an action of its own, $runId the pass it is read for);
     * failures are logged and never block the pass (the digest isn't updated then, so the next pass
     * tries again).
     */
    public function interpretMarksIfChanged(string $datasetId, string $runId = ''): void
    {
        try { $ds = $this->records->get($datasetId); } catch (\RuntimeException) { return; }
        [$marked, $digest, $texts, $relearn] = $this->marksNow($datasetId, $ds->stats);
        $lastDigest = (string) ($ds->stats['marks_digest'] ?? '');
        $canRead = $this->feedbackInterpreter !== null && $this->steering !== null;
        $stored = $this->steering?->find($datasetId) ?? SteeringProfile::empty();
        // Relearning, the person's own words go to the interpreter with their marks: their notes as written, else the guidance
        // (a profile saved before notes were kept holds their note only there, never checked then): checked with the marks' words.
        $theirs = $relearn && $this->steering !== null ? $this->theirWords($datasetId, $stored) : '';
        $checked = $theirs !== '' ? [...$texts, $theirs] : $texts;
        // The person's words on their marks (a row's reason, a cell's text) are checked together, in one call, here where they
        // are read (review N2): a set already allowed is not asked again (its digest), and the check is part of this reading.
        $textsDigest = $checked === [] ? '' : md5(implode("\n", $checked));
        $check = $checked !== [] && $textsDigest !== (string) ($ds->stats['mark_texts_checked'] ?? '');
        $read = ($digest !== $lastDigest || $relearn) && $canRead;
        if (!$check && !$read) { return; }
        $relearned = $relearn && $read ? ['steering_relearned' => ['at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]] : [];

        try {
            if ($this->llmBudget?->reason($datasetId) !== null) { return; }
            if ($read && $relearn && $marked === []) {
                // Relearning with no mark of the person's: the profile without what the engine's cuts taught it, no call (their
                // words are only kept, never sent).
                $this->steering->save($datasetId, $this->relearnPrior($stored));
                $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['marks_digest' => $digest, 'marks_basis' => 'person'] + $relearned)]);
                return;
            }
            $dropped = [];
            for ($attempt = 1; ; $attempt++) {
                try {
                    // One action, one AI line: the words' check first, then the marks' reading (when they changed or are read
                    // again). The order is strict: a word the check refuses throws before the interpreter is asked, is taken off
                    // its mark below, and the marks are gathered again without it before the reading runs.
                    $profile = $this->act($datasetId, 'marks', function () use ($ds, $checked, $check, $read, $marked, $stored, $relearn, $theirs): ?SteeringProfile {
                        if ($check) { $this->checkMarkTexts($ds, $checked); }
                        return $read ? $this->readMarks($ds, $marked, $stored, $relearn, $theirs) : null;
                    }, 'marks_' . ($runId !== '' ? $runId : bin2hex(random_bytes(8))) . ($attempt > 1 ? '_' . $attempt : ''), $runId);
                    break;
                } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
                    // The words together are refused: that try is not charged (an answer that cannot be used). Which ones, asked
                    // one by one outside the reading (a refusal is never billed); those are taken off their marks, the marks
                    // stay, and the reading goes on with the rest, once.
                    if ($attempt > 1) { throw $e; }
                    $dropped = $this->refusedMarkTexts($ds, $checked, $e);
                    $refused = array_column($dropped, 0);
                    // Their own words refused are not sent, nor kept as the guidance the re-read starts from (a profile saved before
                    // notes held them only there); a refused mark's words are taken off it. Then the marks are gathered again and
                    // checked again, before the interpreter reads any of them.
                    if ($theirs !== '' && in_array($theirs, $refused, true)) {
                        if ($theirs === trim($stored->guidance)) {
                            $stored = new SteeringProfile('', $stored->excludeRules, $stored->positives, $stored->negatives, $stored->reextractRules, $stored->notes, $stored->droppedRules);
                        }
                        $theirs = '';
                    }
                    $this->dropMarkTexts($datasetId, $refused);
                    [$marked, $digest, $texts, $relearn] = $this->marksNow($datasetId, $ds->stats);
                    $read = ($digest !== $lastDigest || $relearn) && $canRead;
                    $checked = $theirs !== '' ? [...$texts, $theirs] : $texts;
                    $textsDigest = $checked === [] ? '' : md5(implode("\n", $checked));
                    $check = $checked !== [];
                    if (!$check && !$read) { $profile = null; break; }
                }
            }
            // Rules the reading wrote on a column the search lacks are said to the person, as a note's are.
            $said = $profile !== null ? $profile->droppedSaid($stored) : '';
            if ($profile !== null) { $this->steering?->save($datasetId, $profile); }
            // Patch only these stats keys, on the record as re-read under its lock. What was taken off is said at the run's
            // start, in its Log and in a notice (RunCoordinator::droppedReasons).
            $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats,
                ($read ? ['marks_digest' => $digest, 'marks_basis' => 'person'] + $relearned : []) + ['mark_texts_checked' => $textsDigest]
                + ($said !== '' ? ['steering_said' => ['note' => str_replace('your note', 'the reading of your marks', $said), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]] : [])
                + ($dropped !== [] ? ['reasons_dropped' => ['run' => $runId, 'count' => count($dropped), 'category' => (string) $dropped[0][1]]] : []))]);
        } catch (AiActionRefused $e) {
            // Never stops the pass: the marks are read at the next pass the account can fund.
            error_log('SJ marks interpretation skipped for ' . $datasetId . ': ' . $e->reason);
        } catch (\App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Policy\ContentRefused $e) {
            // The words could not be checked (or were refused again): nothing of them is read now, the marks are read at the next run.
            error_log('SJ marks interpretation skipped for ' . $datasetId . ': the content check of the marks\' words: ' . $e::class);
        } catch (\Throwable $e) {
            error_log('SJ marks interpretation failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * The marks now: the kept and cut rows (newest first), their digest (a mark's reason and code count as part of it), the
     * person's words on them, every distinct non-empty one (rows' reasons and cells' texts), sorted, and whether a steering
     * read before (a marks digest and no marks_basis) from rows the engine cut must be read once more (49adfae16af5bead and
     * searches like it).
     * @param array<string, mixed> $stats the search's stats
     * @return array{0: list<DatasetRow>, 1: string, 2: list<string>, 3: bool}
     */
    private function marksNow(string $datasetId, array $stats = []): array
    {
        $all = $this->rows->rows($datasetId, ['includeCut' => true]);
        // The person's marks only: a row the engine cut (a relevance cut, a row held over the limit, the steering's own
        // rule) is no mark of theirs, and reading it as one turns the engine's own mistakes into steering.
        $marked = array_values(array_filter($all, static fn(DatasetRow $r): bool => in_array($r->reviewState, ['kept', 'cut'], true) && !self::cutByEngine($r)));
        $pairs = array_map(static fn(DatasetRow $r): string => $r->id . ':' . $r->reviewState . ':' . ($r->reviewReason ?? '')
            . ($r->reviewCode !== null ? ':' . $r->reviewCode : ''), $marked);
        sort($pairs);
        $texts = [];
        foreach ($all as $r) {
            $t = trim((string) ($r->reviewReason ?? ''));
            // The person's reason only, tagged when they gave it (markRows): the engine's cuts (RelevanceCuts, the steering's,
            // a held lead) write reasons of their own, which are not the person's words.
            if ($t !== '' && isset($r->notes['mark']) && in_array($r->reviewState, ['kept', 'cut'], true)) { $texts[$t] = true; }
            foreach ($r->cellMarks as $m) {
                $c = is_array($m) ? trim((string) ($m['text'] ?? '')) : '';
                if ($c !== '') { $texts[$c] = true; }
            }
        }
        $texts = array_keys($texts);
        sort($texts);
        usort($marked, static fn(DatasetRow $a, DatasetRow $b): int => Workbook::arrivalCompare($b->cycle, $b->id, $a->cycle, $a->id));   // newest first
        $relearn = (string) ($stats['marks_digest'] ?? '') !== '' && !isset($stats['marks_basis']) && array_filter($all, static fn(DatasetRow $r): bool => self::cutByEngine($r)) !== [];
        return [$marked, $pairs === [] ? '' : md5(implode(',', $pairs)), array_map('strval', $texts), $relearn];
    }

    /**
     * The marks read into the steering profile (one interpreter call), from $stored, or when relearning from relearnPrior():
     * only the rules a column of the search can apply, and with strategy_approval the rules it adds wait as proposals.
     * @param list<DatasetRow> $marked
     */
    private function readMarks(Dataset $ds, array $marked, SteeringProfile $stored, bool $relearn = false, string $theirs = ''): SteeringProfile
    {
        $feedback = array_map(static fn(DatasetRow $r): array => [
            'verdict' => $r->reviewState === 'cut' ? 'exclude' : 'keep',
            'reason'  => self::reasonOf($r),
            'row'     => $r->fields,
        ], array_slice($marked, 0, self::MARKS_PER_INTERPRETATION));
        $prior = $relearn ? $this->relearnPrior($stored) : $stored;
        if ($feedback === []) { return $prior; }   // relearning, no mark of the person's left: nothing to read
        $columns = self::columnsOf($ds);
        $profile = $this->feedbackInterpreter->interpret($ds->objective, $feedback, $prior, $theirs, AiActions::maxTokens('marks', $prior), $columns)
            ->carrying($prior)->onColumns($columns);
        if ($this->proposals !== null && StrategyProposals::on()) {
            // The rules the reading adds wait for the person (strategy_approval); a rule the marks no longer call for goes now,
            // and a rule dropped for a column the search lacks never comes back this way (both lists after onColumns()).
            $priorRules = $prior->onColumns($columns)->excludeRules;
            $new = array_values(array_filter($profile->excludeRules, static fn(array $r): bool => !in_array($r, $priorRules, false)));
            $this->proposals->propose($ds->id, array_map(static fn(array $r): array => ['kind' => 'exclude_rule', 'rule' => $r,
                'why' => 'read from your keep and cut marks', 'source' => 'marks'], $new));
            $profile = new SteeringProfile($profile->guidance, array_values(array_filter($priorRules, static fn(array $r): bool => in_array($r, $profile->excludeRules, false))),
                $profile->positives, $profile->negatives, $profile->reextractRules, $profile->notes, $profile->droppedRules);
        }
        return $profile;
    }

    /**
     * The prior a once-only re-read starts from: the row examples and exclude rules cleared (where the engine's cuts entered),
     * the guidance (a profile saved before notes were kept holds the person's note only there), the re-extract rules and the
     * rules said dropped kept.
     */
    private function relearnPrior(SteeringProfile $stored): SteeringProfile
    {
        return new SteeringProfile($stored->guidance, [], [], [], $stored->reextractRules, [], $stored->droppedRules);
    }

    /** The person's own words a re-read sends with their marks: their notes as written (the notes store), else the guidance. */
    private function theirWords(string $datasetId, SteeringProfile $stored): string
    {
        $notes = SteeringProfile::forPass($this->steering, $datasetId)->notes;
        return trim($notes !== [] ? implode("\n", $notes) : $stored->guidance);
    }

    /**
     * The person's words on the marks, checked together (one call, the search's request as context; cached by the content
     * check). @param list<string> $texts @throws \App\Lib\Harvester\Policy\ContentRefused @throws \App\Lib\Harvester\Policy\PolicyUnavailable
     */
    private function checkMarkTexts(Dataset $ds, array $texts): void
    {
        \App\Lib\Harvester\Policy\ContentChecks::installed()->check('feedback', ['reasons' => $texts] + PersonEdits::contextOf($ds), self::checkContext($ds));
    }

    /**
     * Which of the words refused together are refused on their own: [text, category] each. When none is on its own (it is
     * the words together), all of them. @param list<string> $texts @return list<array{0: string, 1: string}>
     */
    private function refusedMarkTexts(Dataset $ds, array $texts, \App\Lib\Harvester\Policy\ContentRefused $together): array
    {
        $out = [];
        foreach ($texts as $t) {
            try {
                \App\Lib\Harvester\Policy\ContentChecks::installed()->check('feedback', ['reason' => $t] + PersonEdits::contextOf($ds), self::checkContext($ds));
            } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
                $out[] = [$t, $e->category()];
            }
        }
        return $out !== [] ? $out : array_map(static fn(string $t): array => [$t, $together->category()], $texts);
    }

    /** $texts taken off the marks of $datasetId (a row's reason, a cell's text): the marks themselves stay. @param list<string> $texts */
    private function dropMarkTexts(string $datasetId, array $texts): void
    {
        if ($texts === []) { return; }
        $gone = array_fill_keys($texts, true);
        foreach ($this->rows->rows($datasetId, ['includeCut' => true]) as $r) {
            $reason = trim((string) ($r->reviewReason ?? ''));
            $cells = array_filter($r->cellMarks, static fn($m): bool => is_array($m) && isset($gone[trim((string) ($m['text'] ?? ''))]));
            if (!isset($gone[$reason]) && $cells === []) { continue; }
            $this->rows->markRow($datasetId, $r->id, static function (DatasetRow $row) use ($gone): DatasetRow {
                $marks = $row->cellMarks;
                foreach ($marks as $col => $m) {
                    if (is_array($m) && isset($gone[trim((string) ($m['text'] ?? ''))])) { $marks[$col]['text'] = ''; }
                }
                return $row->with(['cellMarks' => $marks] + (isset($gone[trim((string) ($row->reviewReason ?? ''))]) ? ['reviewReason' => null] : []));
            });
        }
    }

    /** @return array<string, string> */
    private static function checkContext(Dataset $ds): array
    {
        return ['dataset' => $ds->id, 'workspace' => $ds->workspaceId, 'channel' => $ds->createdByKey() !== null ? 'api' : 'ui'];
    }

    /**
     * A mark's reason as the steering reads it: the code's words (when the user picked one), then
     * their own. A mark saved without a code reads as its text alone, as it always did.
     */
    private static function reasonOf(DatasetRow $r): string
    {
        $text = trim((string) ($r->reviewReason ?? ''));
        if ($r->reviewCode === null || $r->reviewCode === 'other') {
            return $text;
        }
        $label = MarkReason::label($r->reviewCode);
        return $text === '' || mb_strtolower($text) === mb_strtolower($label) ? $label : $label . ': ' . $text;
    }

    /**
     * At a pass boundary (relation_direction on): the person's steering notes saved since they were last read are read
     * for the plan's searches (Steering\NoteSearches), so a note reaches the searches the next pass runs, not only the row
     * judge: the searches it rules out leave the plan (and their cursors the frontier), the ones it calls for join it.
     * With strategy_approval on they wait for the person as proposals instead. One call, an action of its own (AiActions,
     * kind notes), recorded with the run it is made for; never blocks the pass (a failure is logged and read again next time).
     */
    public function noteToSearches(string $datasetId, string $runId = ''): void
    {
        if (!\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Understanding\Assignment::SWITCH) || $this->noteSearches === null || $this->steering === null) { return; }
        try {
            $ds = $this->records->get($datasetId);
            $notes = SteeringProfile::forPass($this->steering, $datasetId)->notes;
            $digest = $notes === [] ? '' : md5(implode("\n", $notes));
            if ($digest === '' || $digest === (string) ($ds->stats['notes_digest'] ?? '')) { return; }
            if ($this->llmBudget?->reason($datasetId) !== null) { return; }
            $plan = $this->plans->approvedPlan($datasetId);
            if ($plan === null) { return; }
            $queries = array_values(array_map('strval', (array) ($plan->body['queries'] ?? [])));
            $resolved = \App\Lib\Harvester\Judge\KindCheck::resolved($ds->sources);
            $search = array_filter(['one_row_is' => $resolved['kind'], 'in_scope' => $resolved['criteria'], 'relation' => $resolved['relation'] ?? []],
                static fn($v): bool => $v !== '' && $v !== []);
            $read = $this->act($datasetId, 'notes', fn(): array => $this->noteSearches->read($ds->objective, $search, $notes, $queries),
                'notes_' . ($runId !== '' ? $runId : bin2hex(random_bytes(8))), $runId);
            // Never every search: a note that would leave the plan none (it drops them all and adds none) keeps them.
            $kept = $read['drop'] !== [] && $read['add'] === [] && array_diff($queries, $read['drop']) === [];
            if ($kept) { $read['drop'] = []; }
            if ($this->proposals !== null && StrategyProposals::on()) {
                $this->proposals->propose($datasetId, [
                    ...array_map(static fn(string $q): array => ['kind' => 'drop_query', 'query' => $q, 'why' => $read['why'], 'source' => 'note'], $read['drop']),
                    ...array_map(static fn(string $q): array => ['kind' => 'add_query', 'query' => $q, 'why' => $read['why'], 'source' => 'note'], $read['add']),
                ]);
            } elseif ($read['drop'] !== [] || $read['add'] !== []) {
                $current = $this->plans->approvedPlan($datasetId);
                if ($current !== null) {
                    $have = array_values(array_map('strval', (array) ($current->body['queries'] ?? [])));
                    $next = array_values(array_unique([...array_diff($have, $read['drop']), ...$read['add']]));
                    $this->plans->editPlan($current->id, array_replace($current->body, ['queries' => $next]), 'steering_note');
                    $this->frontiers->dropQueries($datasetId, $read['drop']);
                }
            }
            // What it changed, said in the pass's Activity (RunCoordinator: the notice of the run it was read for).
            $said = self::noteSearchesSaid($read['drop'], $read['add'], $kept, $this->proposals !== null && StrategyProposals::on());
            $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['notes_digest' => $digest,
                'note_searches' => ['dropped' => $read['drop'], 'added' => $read['add'], 'why' => $read['why'], 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]
                    + ($said !== '' ? ['said' => $said, 'run' => $runId] : [])])]);
        } catch (AiActionRefused $e) {
            error_log('SJ note for the searches skipped for ' . $datasetId . ': ' . $e->reason);
        } catch (\Throwable $e) {
            error_log('SJ note for the searches failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * What a note did to the searches, in a sentence for the pass's Activity: the searches stopped and added (the first few by
     * their words), the searches kept because the note would have left none, or the changes proposed (strategy_approval).
     *
     * @param list<string> $dropped
     * @param list<string> $added
     */
    public static function noteSearchesSaid(array $dropped, array $added, bool $kept, bool $proposed): string
    {
        $few = static function (array $qs): string {
            $shown = array_map(static fn(string $q): string => "'" . (mb_strlen($q) > 60 ? mb_substr($q, 0, 59) . '…' : $q) . "'", array_slice($qs, 0, 3));
            return implode(', ', $shown) . (count($qs) > 3 ? ' and ' . (count($qs) - 3) . ' more' : '');
        };
        $parts = [];
        if ($dropped !== []) { $parts[] = ($proposed ? 'stop ' : 'stopped ') . count($dropped) . ' (' . $few($dropped) . ')'; }
        if ($added !== []) { $parts[] = ($proposed ? 'add ' : 'added ') . count($added) . ' (' . $few($added) . ')'; }
        $out = $parts === [] ? '' : ($proposed ? 'Your note proposes to ' . implode(' and ', $parts) . ' searches, for you to apply.'
            : 'Your note changed the searches: ' . implode('; ', $parts) . '.');
        if ($kept) { $out = trim($out . ' Your note would have stopped every search, so they were all kept.'); }
        return $out;
    }

    /**
     * Steer-box guidance: folded into the SteeringProfile now, used from the next pass.
     *
     * @throws AiActionRefused when the budgets or the account cannot fund its AI; nothing is called or saved then
     * @throws \RuntimeException when there is no interpreter (no LLM) or it fails; nothing is saved then
     */
    public function steer(string $datasetId, string $guidance): void
    {
        $this->saveSteering($datasetId, $this->steerProfile($datasetId, $guidance), $guidance);
    }

    /**
     * The steering profile the note $guidance makes (its AI read now, an action of its own), not saved: merged with the
     * search's profile, or with an empty one ($fromEmpty: the profile a Start over leaves, the note its first). $deferCharge:
     * its charge held back until chargeSteering() (the change it belongs to went through); never charged otherwise.
     *
     * @throws AiActionRefused when the budgets or the account cannot fund its AI; nothing is called then
     * @throws \RuntimeException when there is no interpreter (no LLM) or it fails
     */
    public function steerProfile(string $datasetId, string $guidance, bool $fromEmpty = false, bool $deferCharge = false): SteeringProfile
    {
        if ($this->feedbackInterpreter === null || $this->steering === null) {
            throw new \RuntimeException('Steering needs an LLM: no feedback interpreter is configured.');
        }
        $ds = $this->records->get($datasetId);
        $prior = $fromEmpty ? SteeringProfile::empty() : ($this->steering->find($datasetId) ?? SteeringProfile::empty());
        $columns = self::columnsOf($ds);
        return $this->act($datasetId, 'steer',
            fn(): SteeringProfile => $this->feedbackInterpreter->interpret($ds->objective, [], $prior, $guidance, AiActions::maxTokens('steer', $prior), $columns),
            null, '', $deferCharge)->carrying($prior)->onColumns($columns);
    }

    /** The search's steering profile as saved, or null (no steering store, or none saved). */
    public function steeringProfile(string $datasetId): ?SteeringProfile
    {
        return $this->steering?->find($datasetId);
    }

    /**
     * Saves $profile as the search's steering, as it is. $note: the person's own words it was made
     * from, kept with it in the same write as a note waiting for the next run (SteeringNotes).
     * @return ?array the note kept, null when none was (no words, or a store that keeps no notes)
     */
    public function saveSteering(string $datasetId, SteeringProfile $profile, ?string $note = null): ?array
    {
        if ($this->steering === null) { throw new \RuntimeException('Steering needs a steering store.'); }
        if ($note !== null && trim($note) !== '' && $this->steering instanceof SteeringNotesStore) {
            return $this->steering->saveWithNote($datasetId, $profile, $note);
        }
        $this->steering->save($datasetId, $profile);
        return null;
    }

    /** The person's steering notes on $datasetId, oldest first, each with the run that used it (null: waiting). @return list<array> */
    public function steeringNotes(string $datasetId): array
    {
        return $this->steering instanceof SteeringNotesStore ? $this->steering->notes($datasetId) : [];
    }

    /**
     * Takes the note $noteId out of $datasetId's notes (SteeringNotesStore::deleteNote): the profile before it too, when it can be.
     * @return array{note: array, exact: bool}|null null when there is no such note, or no notes store
     */
    public function deleteNote(string $datasetId, string $noteId): ?array
    {
        return $this->steering instanceof SteeringNotesStore ? $this->steering->deleteNote($datasetId, $noteId) : null;
    }

    /**
     * A run starts: every note waiting on $datasetId is now used by run $run (its number on screen,
     * the engine's cycle; $runId its id). @return list<array> the notes it starts with
     */
    public function startRunNotes(string $datasetId, int $run, string $runId): array
    {
        return $this->steering instanceof SteeringNotesStore ? $this->steering->markNotesUsed($datasetId, $run, $runId) : [];
    }

    /** The search's column names: the only fields a steering rule can check. @return list<string> */
    private static function columnsOf(\App\Lib\Harvester\Domain\Dataset $ds): array
    {
        return array_values(array_filter(array_map(static fn($f): string => is_array($f) ? (string) ($f['name'] ?? '') : '', (array) $ds->schema), 'strlen'));
    }

    /**
     * The engine cut this row, not the person: a relevance cut at a pass end (its reason still the
     * cut's own), a row held over the row limit, or the steering's own rule applied to the rows found
     * (Also check the rows found so far). A row the person cut, or cut again with a reason or a code
     * of their own, is theirs.
     */
    public static function cutByEngine(DatasetRow $r): bool
    {
        if ($r->reviewState !== 'cut') {
            return false;
        }
        // The notes first: a row held over the row limit, or cut by the steering's own rule, is the engine's whatever code a
        // migration gave it (bin/marks-migrate.php coded every cut without one).
        if (RelevanceCuts::heldOverLimit($r) || (!empty($r->notes['steering']['cut']) && $r->reviewReason === self::STEERING_CUT)) {
            return true;
        }
        if ($r->reviewCode !== null) {
            return false;   // a relevance cut the person cut again with a code of theirs (the migration never coded those)
        }
        $relevance = (array) ($r->notes['relevance'] ?? []);
        return !empty($relevance['cut']) && (string) ($relevance['reason'] ?? '') === (string) ($r->reviewReason ?? '');
    }

    /** The reason a row cut by the steering's own rule shows (applySteeringToRows). */
    public const STEERING_CUT = 'ruled out by your steering note';

    /**
     * The steering's exclude rules checked on the rows found so far (Setup, Apply this change: "Also
     * check the rows found so far"). A row one of them rules out by its value (a field that equals or
     * contains what the rule names, SteeringProfile::shouldExclude, the check new rows get at the
     * gate) is cut with the reason, kept in its history: clearing the cut puts it back. The user's
     * marks win: only rows no one marked are cut. Local work, no credits.
     *
     * @return int the rows cut
     */
    public function applySteeringToRows(string $datasetId): int
    {
        $profile = $this->steering?->find($datasetId);
        if ($profile === null || $profile->excludeRules === []) { return 0; }
        $cut = 0;
        foreach ($this->rows->rows($datasetId) as $row) {
            if ($row->reviewState !== 'pending' || !$profile->shouldExclude($row->fields)) { continue; }
            $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => $r->reviewState !== 'pending' ? null
                : $r->with(['reviewState' => 'cut', 'reviewReason' => self::STEERING_CUT,
                    'notes' => ['steering' => ['cut' => true, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]] + $r->notes]));
            if ($saved !== null) { $cut++; }
        }
        if ($cut > 0) { $this->records->reconcileRowStats($datasetId); }
        return $cut;
    }

    /**
     * Start over: the dataset's marks no longer stand in the workspace's labels (cleared, the
     * history kept), and its steering, learned from those marks and the steer notes, is emptied.
     * The site facts the marks already taught the host knowledge stay: that is shared learning
     * (the install's; hosted, the workspace's own: KnowledgeScope).
     */
    public function forgetMarks(string $datasetId, string $user = 'local'): void
    {
        $ds = $this->records->get($datasetId);
        $this->labels?->clearDataset($ds->workspaceId, $datasetId, $user);
        $this->steering?->save($datasetId, SteeringProfile::empty());
        // The notes were folded into that steering: they go with it (Start over's confirm says so).
        if ($this->steering instanceof SteeringNotesStore) { $this->steering->clearNotes($datasetId); }
    }

    /**
     * Delete every collected row for a dataset (user-requested reset before a fresh run). The
     * search's frontier starts over too: a new epoch, so a pass still running can't write its
     * old cursors back.
     */
    public function clearRows(string $datasetId): int
    {
        $n = $this->rows->deleteAll($datasetId);
        $cleared = false;
        try {
            SearchLoop::withLockOf($this->searchLoop, $datasetId, function () use ($datasetId, &$cleared): void {
                // Its saved pages and recordings go now, as the privacy notice says of a cleared search (under the lock, like
                // the frontier reset); the recorded runs go with their rows: they can no longer be replayed.
                $this->pageCaches->clearPageCache($datasetId);
                $this->llmLog?->clear($datasetId);
                $cleared = true;
                // Patch only stats.rows, the generic keys and the duplicates (DuplicateCheck) of the rows that are gone (keeps a fresh `search`).
                $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_diff_key(array_replace($d->stats, ['rows' => 0, 'generic_keys' => []]), [DuplicateCheck::KEY => true])]);
                $this->frontiers->resetFrontier($datasetId);
            });
        } catch (\Throwable $e) {
            // The lock or the record could not be had: the pages and recordings go all the same.
            if (!$cleared) {
                $this->pageCaches->clearPageCache($datasetId);
                $this->llmLog?->clear($datasetId);
            }
        }
        return $n;
    }

    /**
     * Feedback: the rows' keep and cut flags and $guidance, folded into the SteeringProfile by one AI call (with an
     * interpreter), an action of its own, then the flags written and the profile saved. The call comes first: refused
     * (AiActionRefused) or failed, nothing is written.
     */
    public function applyFeedback(string $datasetId, array $rowFlags, string $guidance): void
    {
        $merged = $this->feedbackInterpreter !== null
            ? $this->act($datasetId, 'apply', fn(): SteeringProfile => $this->applyFeedbackNow($datasetId, $rowFlags, $guidance))
            : null;

        // Apply row-level flags: mark rows as kept or cut
        foreach ($rowFlags as $rowId => $flag) {
            $action = (string) ($flag['action'] ?? 'kept');
            $reason = (string) ($flag['reason'] ?? '');
            $newState = ($action === 'cut') ? 'cut' : 'kept';
            // Re-read under the row lock, so a concurrent merge into the row is kept.
            $this->rows->markRow($datasetId, (string) $rowId, static fn(DatasetRow $row): DatasetRow =>
                $row->with(['reviewState' => $newState, 'reviewReason' => $reason]));
        }

        // Persist the merged profile
        if ($merged !== null && $this->steering !== null) {
            $this->steering->save($datasetId, $merged);
        }
    }

    /** The flags and $guidance folded into the search's profile by the interpreter (its AI): nothing is written here. */
    private function applyFeedbackNow(string $datasetId, array $rowFlags, string $guidance): SteeringProfile
    {
        $ds = $this->records->get($datasetId);

        // Build the feedback array in the format FeedbackInterpreter expects
        $feedback = [];
        foreach ($rowFlags as $rowId => $flag) {
            $action = (string) ($flag['action'] ?? 'kept');
            $reason = (string) ($flag['reason'] ?? '');
            $row = $this->rows->find($datasetId, (string) $rowId);
            $feedback[] = [
                'verdict' => $action === 'cut' ? 'exclude' : 'keep',
                'reason'  => $reason,
                'row'     => $row ? $row->fields : [],
            ];
        }

        // Load prior profile from repo (or start empty)
        $prior = ($this->steering !== null)
            ? ($this->steering->find($datasetId) ?? SteeringProfile::empty())
            : SteeringProfile::empty();

        $columns = self::columnsOf($ds);
        return $this->feedbackInterpreter->interpret($ds->objective, $feedback, $prior, $guidance, AiActions::maxTokens('apply', $prior), $columns)
            ->carrying($prior)->onColumns($columns);
    }
}
