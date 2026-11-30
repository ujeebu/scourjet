<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Policy\{ContentRefused, PolicyUnavailable, RefusalCopy};
use App\Lib\Harvester\Steering\ChangeReading;
use App\Lib\Harvester\Understanding\Assignment;

/**
 * A change to a search's plan in the person's words (spec item 3, behind change_cards), before or after a run: read in one
 * AI call against the plan as it stands (RunService::readChange, told context()), shown as the card's lines before and after
 * (PlanCard::changes of the plan as it would be: edited(), in memory), and made only when the person applies it.
 *
 * - propose() reads the change and keeps it as the search's one open change (stats.plan_change: {id, state, words, reading,
 *   from_plan, basis, changes, run, at}); its reply is a proposal card (AssistReply::proposal, id "chg_" and 12 hex) with
 *   Apply, Edit and Skip, or a command or a refusal when it cannot be read.
 * - apply() makes it: the search's fields and a new version of its plan (RunService::applyChange, checked first), kept for
 *   the plan card (AppliedChange), then by the search's state: a plan waiting on its card is priced again, a search that ended
 *   waits on its card for the next run (SearchLoop::findMore asking). A change to what one row is plans the search again
 *   before its first run (replanWith; one whose planning fails gives the plan back and is failed, ReplanSnapshot) and needs a
 *   new search after it; a change that changes nothing in the plan is the person's note ('note_path': the caller saves it as
 *   the steering path does, which knows a run that goes on).
 * - While a run of the search goes on (RunService::runGoingOn) a change to the plan is not applied: its card offers Edit and
 *   Skip and says it can be applied when that run ends; an Apply sent then changes nothing and says the same. current() is the
 *   card as it stands now, Apply offered again once the run has ended.
 * - The plan the reading was made against must still be the plan (its basis, the context's fingerprint) for it to apply; if
 *   it changed (Setup, a proposal applied, another change), nothing is applied, and again() reads the same words against the
 *   plan as it is (a reading of its own, paid as one).
 * - skip() leaves the plan as it was.
 * - The change's states, each move under the record lock, are PlanChangeRecords'.
 */
final class PlanChange
{
    /** A change card's id starts so (then 12 hex). */
    public const ID_PREFIX = 'chg_';

    public const READ = 'How I read your change';
    public const NOTHING = 'Your change does not change the plan';
    public const ROWS_ONLY = 'It is about which rows are kept.';
    /** Why, when the reading says nothing in the plan changes and gives no reason of its own. */
    public const FOUND_NOTHING = 'I found nothing in the plan that it changes.';
    public const NOTE_LABEL = 'Save as a note';
    public const NEW_KIND = 'This changes what one row is, so it needs a new search.';
    public const REPLANS = 'Apply plans the search again with your change.';
    public const QUESTION = 'Answer the question above first.';
    public const PLANNING = 'Wait for the plan, then change it.';
    public const NO_PLAN = 'There is no plan to change yet.';
    public const NO_WORDS = 'Write what to change, or ask about this search, first.';
    public const AI_DOWN = 'I could not read your change: the AI did not answer. The plan is as you reviewed it. Try again.';
    /** Said when what makes a row count is carried in the request: the plan has no reading of the request to hold it. */
    public const CRITERIA_IN_REQUEST = 'There is no reading of the request to hold what makes a row count, so it is added to the request.';
    public const NOT_OPEN = 'This change is not open any more.';
    public const CHANGED_SINCE = 'The plan changed since I read your change.';
    public const SKIP_SAID = 'Skipped. The plan is as it was.';
    public const READING_SAID = 'Your change is being read again.';
    public const APPLIED_REVIEW = 'Applied. The plan shows what changed.';
    public const PLANNING_AGAIN = 'Planning again with your change. The plan shows what changed when it is ready.';
    /** The lists a reading holds at most BOUNDS of, in words, for a card that says which were cut (ChangeReading::$capped). */
    private const CAPPED = ['conditions' => 'conditions', 'columns_add' => 'columns to add', 'columns_remove' => 'columns to remove',
        'searches_drop' => 'searches to remove', 'searches_add' => 'searches to add', 'site_searches_drop' => 'site searches to remove'];

    private readonly PlanChangeRecords $records;

    public function __construct(private readonly RunService $svc, ?PlanChangeRecords $records = null)
    {
        $this->records = $records ?? new PlanChangeRecords($svc);
    }

    /**
     * An AssistReply: a proposal (id "chg_" and 12 hex), or a command or refused reply. $checked: the words were checked just
     * before, in this request (the command center checks every message before the engine's assistant sees it), so the reading
     * does not check them again (RunService::readChange).
     */
    public function propose(string $datasetId, string $words, bool $checked = false): array
    {
        return $this->read($datasetId, $words, null, $checked);
    }

    /**
     * $words read against the plan as it is, kept as the search's open change: propose(), or again() for the change $replaces
     * (kept only while that one is still the search's, being read: a change sent meanwhile is never overwritten).
     */
    private function read(string $datasetId, string $words, ?string $replaces, bool $checked = false): array
    {
        $words = trim($words);
        if ($words === '') { return AssistReply::command('change', self::NO_WORDS); }
        $ds = $this->svc->getDataset($datasetId);
        if (($why = self::waits($ds)) !== null) { return AssistReply::command('change', $why); }
        $plan = $this->svc->approvedPlan($datasetId);
        if ($plan === null) { return AssistReply::command('change', self::NO_PLAN); }
        $card = $this->card($ds, $plan);
        $context = self::context($ds, $plan, $card);
        try {
            $reading = $this->svc->readChange($datasetId, $context, $words, $checked);
        } catch (\RuntimeException $e) {
            if (($refused = self::refusal($e)) !== null) { return $refused; }
            error_log('SJ change of ' . $datasetId . ' not read: ' . $e::class . ': ' . $e->getMessage());
            return AssistReply::command('change', self::AI_DOWN);
        }
        $changes = $this->preview($ds, $plan, $card, $reading);
        $id = self::ID_PREFIX . bin2hex(random_bytes(6));
        $reply = $this->reply($datasetId, $id, $ds, $plan, $reading, $changes, $words);
        // What the card offers once no run goes on (offer, note), kept so current() can offer it again then.
        $record = ['id' => $id, 'state' => PlanChangeRecords::OPEN, 'words' => $words, 'reading' => $reading->toArray(), 'from_plan' => $plan->id,
            'basis' => self::basis($context, $card, $reading), 'changes' => $changes, 'run' => AppliedChange::nextRun($this->svc->runs($datasetId)),
            'offer' => $reply['actions'], 'note' => $reply['note'], 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
        return $this->records->keep($datasetId, $record, $replaces) ? $this->now($datasetId, $reply) : AssistReply::command('proposal', self::NOT_OPEN);
    }

    /**
     * The card's lines for $reading on $ds and $plan as they are: the card's changes (PlanCard::changes of edited()), with the
     * waiting searches it leaves out. The same at Apply as at the reading, unless something it touches changed since.
     * @param array<string, mixed> $card @return list<array<string, mixed>>
     */
    private function preview(Dataset $ds, PlanVersion $plan, array $card, ChangeReading $reading): array
    {
        [$eds, $eplan] = self::edited($ds, $plan, $reading);
        return self::withSkipped(PlanCard::changes($card, $this->card($eds, $eplan), $reading), self::skippedSuggestions($ds, $plan, $reading));
    }

    /**
     * A change card ($reply, a proposal of this class) as it stands now: the search's open change offers Apply only while no run
     * goes on (else Edit and Skip, and when it can be applied); one read against a plan that changed since offers Read it again;
     * one being read again says so and offers nothing until its new card comes; any other reply, or a change answered already,
     * is as it is.
     */
    public function current(string $datasetId, array $reply): array
    {
        if (($reply['kind'] ?? '') !== 'proposal' || ($rec = $this->records->get($datasetId, (string) ($reply['id'] ?? ''))) === null) { return $reply; }
        if (PlanChangeRecords::beingRead($rec)) {
            return AssistReply::proposal((string) $rec['id'], self::READING_SAID, [], [], '', 'Apply', (string) ($rec['words'] ?? ''));
        }
        return match (PlanChangeRecords::stateOf($rec)) {
            PlanChangeRecords::OPEN => $this->now($datasetId, array_replace($reply, ['actions' => (array) ($rec['offer'] ?? $reply['actions']), 'note' => (string) ($rec['note'] ?? $reply['note'] ?? '')])),
            PlanChangeRecords::REPLACED => self::changedSince((string) $rec['id'], (string) ($rec['words'] ?? '')),
            default => $reply,
        };
    }

    /** The state of the search's change $proposalId (PlanChangeRecords::stateOf), or null when the search's change is another one. */
    public function state(string $datasetId, string $proposalId): ?string
    {
        $rec = $this->records->get($datasetId, $proposalId);
        return $rec === null ? null : (PlanChangeRecords::beingRead($rec) ? PlanChangeRecords::READING : PlanChangeRecords::stateOf($rec));
    }

    /**
     * Whether Apply of the open change $proposalId plans the search again (a change to what one row is, before the first run:
     * the planner's AI, replanned()), so its caller can count it as a message that uses AI before it is made.
     */
    public function replans(string $datasetId, string $proposalId): bool
    {
        $rec = $this->records->get($datasetId, $proposalId);
        return $rec !== null && PlanChangeRecords::stateOf($rec) === PlanChangeRecords::OPEN
            && ChangeReading::fromArray((array) ($rec['reading'] ?? []))->kind !== null && $this->svc->canReplan($datasetId);
    }

    /** The change $proposalId, taken to be made as a note (apply()'s note_path) that the steering path did not save: open again. */
    public function reopen(string $datasetId, string $proposalId): void
    {
        $this->records->reopen($datasetId, $proposalId);
    }

    /**
     * The same words read again against the plan as it is (a reading of its own, read()), for the search's change $proposalId
     * read against a plan that changed since (replaced: the card that offers Read it again): a new card, the old one done with.
     * Taken under the record lock while it is read (READING), so a second Read it again meanwhile asks nothing; put back as it
     * was when no card comes.
     */
    public function again(string $datasetId, string $proposalId): array
    {
        // Taken once, under the record lock: a second Read it again while this one is read says so, and pays for nothing.
        [$rec, $busy] = $this->records->claimToRead($datasetId, $proposalId);
        if ($busy) { return AssistReply::command('proposal', self::READING_SAID); }
        if ($rec === null) { return AssistReply::command('proposal', self::NOT_OPEN); }
        $reply = null;
        try {
            return $reply = $this->read($datasetId, (string) ($rec['words'] ?? ''), $proposalId);
        } finally {
            // Not read (the AI down, a refusal, the search busy): the change is as it was, to read again or edit.
            if (($reply['kind'] ?? null) !== 'proposal') { $this->records->restore($datasetId, $proposalId, PlanChangeRecords::stateOf($rec)); }
        }
    }

    /**
     * An AssistReply command (or plan_changed, or refused); ['kind' => 'note_path', 'words' => ...] for a change that changes
     * nothing in the plan (taken: the caller saves the words as a note, and reopen()s it when the note is not saved). While the
     * change is being read again, it says so and makes nothing.
     */
    public function apply(string $datasetId, string $proposalId): array
    {
        [$rec, $busy] = $this->records->claim($datasetId, $proposalId);
        if ($busy) { return AssistReply::command('proposal', self::READING_SAID); }
        if ($rec === null) { return AssistReply::command('proposal', self::NOT_OPEN); }
        $state = PlanChangeRecords::OPEN;   // until it is made: anything that stops it leaves it open to try again
        try {
            [$reply, $state] = $this->made($datasetId, $rec);
            return $reply;
        } finally {
            if ($state !== PlanChangeRecords::APPLIED) { $this->records->mark($datasetId, $proposalId, $state); }
        }
    }

    public function skip(string $datasetId, string $proposalId): array
    {
        return AssistReply::command('proposal', match ($this->records->skip($datasetId, $proposalId)) {
            PlanChangeRecords::SKIPPED => self::SKIP_SAID,
            PlanChangeRecords::READING => self::READING_SAID,   // its new card comes with the reading
            default => self::NOT_OPEN,
        });
    }

    /**
     * The change made, in memory only: [the dataset as it would be, the plan as it would be]. The request is the reading's when
     * it has one; what one row is and what makes it count go into the reading of the request (the plan's, else the search's, as
     * the card reads it), through the card's own edit (PlanEdits::understanding); with no reading, the kind goes into
     * entity_type and what makes a row count is added to the request (carriesCriteria()); the place as the card's Where sets
     * it; a column is removed by its name or label only when it can be (PlanEdits::removable: never one that tells rows apart,
     * nor the last) and added when the search has none like it, the duplicate key kept to the columns left; the searches are the
     * plan's without those dropped (by their number, among the plan's) and with those added, never none (the first stays);
     * a site search is dropped by its number among the plan's inputs. Numbers past the plan's own name nothing in it.
     *
     * @return array{0: Dataset, 1: PlanVersion}
     */
    public static function edited(Dataset $ds, PlanVersion $plan, ChangeReading $r): array
    {
        $body = $plan->body;
        $sources = $ds->sources;
        $objective = $r->request ?? $ds->objective;
        if ($r->kind !== null || $r->criteria !== null) {
            $u = PlanEdits::understanding($body, $sources, $r->kind, $r->criteria);
            if ($u !== null) {
                [$body, $sources] = $u;
            } else {
                if ($r->kind !== null) { [$body['entity_type'], $sources['entity_type']] = [$r->kind, $r->kind]; }
                // No reading to hold what makes a row count: the request carries it (as the person's words are added to it).
                if (self::carriesCriteria($ds, $plan, $r) && !str_contains(mb_strtolower($objective), mb_strtolower((string) $r->criteria))) {
                    $objective = rtrim(trim($objective), '.') . '. ' . mb_strtoupper(mb_substr((string) $r->criteria, 0, 1)) . mb_substr((string) $r->criteria, 1);
                }
            }
        }
        if ($r->where !== null) { $sources = PlanEdits::where($sources, $r->where); }

        $schema = array_values($ds->schema);
        foreach ($r->columnsRemove as $name) {
            $at = PlanEdits::columnAt($schema, $name, true);
            if ($at !== null && PlanEdits::removable($schema, $ds->dedupKey, $at)) { array_splice($schema, $at, 1); }
        }
        foreach ($r->columnsAdd as $name) {
            if (PlanEdits::columnAt($schema, $name, true) === null) { $schema = PlanEdits::withColumn($schema, $name); }
        }

        $queries = self::queries($plan);
        $next = PlanEdits::searches($queries, array_values(array_intersect_key($queries, array_flip($r->searchesDrop))), $r->searchesAdd, true);
        if ($next !== $queries) { $body['queries'] = $next; }
        if ($r->siteSearchesDrop !== []) {
            $n = -1;
            $body['inputs'] = array_values(array_filter((array) ($body['inputs'] ?? []), static function ($in) use (&$n, $r): bool {
                return !is_array($in) || !in_array(++$n, $r->siteSearchesDrop, true);
            }));
        }
        return [$ds->with(['objective' => $objective, 'schema' => $schema, 'dedupKey' => PlanEdits::dedupKeyFor($ds->dedupKey, $schema),
            'sources' => $sources]), $plan->with(['body' => $body])];
    }

    /**
     * What the interpreter is told: the plan as the card shows it, its columns by name, its searches numbered (the self-check's
     * searches waiting to be applied after them, so a change can leave them out too) and its site searches (its inputs) in words.
     *
     * @return array{request: string, row: string, criteria: string, where: string, columns: list<string>, searches: list<string>, site_searches: list<string>, rows_cap: int}
     */
    public static function context(Dataset $ds, PlanVersion $plan, array $card): array
    {
        $searches = array_values(array_map('strval', (array) ($card['searches'] ?? [])));
        return [
            'request' => (string) ($card['request'] ?? $ds->objective),
            'row' => (string) ($card['row']['kind'] ?? ''),
            'criteria' => (string) ($card['row']['criteria'] ?? ''),
            'where' => (string) ($card['where'] ?? ''),
            'columns' => array_values(array_map('strval', array_column((array) ($card['columns'] ?? []), 'name'))),
            'searches' => [...$searches, ...array_column(self::suggestions($ds, $searches), 'query')],
            'site_searches' => array_values(array_map(self::inputText(...), array_values(array_filter((array) ($plan->body['inputs'] ?? []), 'is_array')))),
            'rows_cap' => (int) ($card['rows'] ?? 0),
        ];
    }

    // ── Parts ───────────────────────────────────────────────────────────────

    /**
     * The change of $rec made: [its reply, its state now]. Refused (the content check, the funds) or not possible now (a run goes
     * on, asked first, or one that started meanwhile: RunGoesOn), it stays open; read against a plan that changed since in any
     * part its card's lines show (stillReads()), nothing is applied (it is replaced: Read it again). A note is the steering
     * path's, which knows a run that goes on. @param array<string, mixed> $rec
     * @return array{0: array, 1: string}
     */
    private function made(string $datasetId, array $rec): array
    {
        $ds = $this->svc->getDataset($datasetId);
        if (($why = self::waits($ds)) !== null) { return [AssistReply::command('proposal', $why), PlanChangeRecords::OPEN]; }
        $reading = ChangeReading::fromArray((array) ($rec['reading'] ?? []));
        $changes = array_values((array) ($rec['changes'] ?? []));
        $note = $reading->kind === null && ($reading->rowsOnly || $changes === []);
        // A change to the plan while a run goes on waits for its end, whatever changed meanwhile: asked first.
        if (!$note && $reading->kind === null && ($run = $this->svc->runGoingOn($datasetId)) !== null) {
            return [AssistReply::command('proposal', self::applyWhenEnds($run->cycle)), PlanChangeRecords::OPEN];
        }
        $plan = $this->svc->approvedPlan($datasetId);
        $card = $plan !== null ? $this->card($ds, $plan) : [];
        if ($plan === null || !$this->stillReads($ds, $plan, $card, $rec, $reading)) {
            return [self::changedSince((string) $rec['id'], (string) ($rec['words'] ?? '')), PlanChangeRecords::REPLACED];
        }
        try {
            if ($reading->kind !== null) { return $this->replanned($datasetId, $reading, (string) ($rec['words'] ?? ''), $card, (string) $rec['id']); }
            if ($note) { return [['kind' => 'note_path', 'words' => (string) ($rec['words'] ?? '')], PlanChangeRecords::APPLIED]; }
            [$eds, $eplan] = self::edited($ds, $plan, $reading);
            $this->svc->applyChange($datasetId, $eplan->body, self::patch($ds, $eds), $changes);
        } catch (\RuntimeException $e) {
            if (($refused = self::refusal($e)) !== null) { return [$refused, PlanChangeRecords::OPEN]; }
            throw $e;
        }
        $skip = array_column(self::skippedSuggestions($ds, $plan, $reading), 'id');
        if ($skip !== []) { $this->svc->answerProposals($datasetId, [], $skip); }
        $cut = $this->judgedAgain($datasetId, $reading);
        return [AssistReply::command('proposal', trim($this->goOn($datasetId) . ' ' . self::cutSaidOf(count($cut)))), PlanChangeRecords::APPLIED];
    }

    /**
     * After a change to what counts or the place was applied once a run had found rows, those rows judged again under the new
     * plan's checks (RunService::judgeAgainAfterChange): a row it rejects is cut with the reason. A judging that fails (the AI, the
     * funds) leaves the rows as they were, the change applied. @return list<string> the rows it cut
     */
    private function judgedAgain(string $datasetId, ChangeReading $r): array
    {
        if (($r->criteria === null && $r->where === null && $r->request === null) || $this->svc->runs($datasetId) === []) { return []; }
        try {
            return $this->svc->judgeAgainAfterChange($datasetId);
        } catch (\Throwable $e) {
            error_log('SJ change of ' . $datasetId . ': the rows found so far were not judged again: ' . $e::class . ': ' . $e->getMessage());
            return [];
        }
    }

    /** What a change applied says of the rows found so far it cut ('' for none). */
    public static function cutSaidOf(int $n): string
    {
        return match (true) {
            $n <= 0 => '',
            $n === 1 => '1 row found so far no longer fits and was cut, with the reason. You can put it back from Cut rows.',
            default => number_format($n) . ' rows found so far no longer fit and were cut, each with the reason. You can put them back from Cut rows.',
        };
    }

    /** Whether $reply is the answer of one that moved nothing (the change answered already, or not the search's any more). */
    public static function notOpen(array $reply): bool
    {
        return ($reply['kind'] ?? '') === 'command' && ($reply['result'] ?? '') === self::NOT_OPEN;
    }

    /** "You can apply this when run N ends.": what a change card says while run $run goes on. */
    public static function applyWhenEnds(int $run): string
    {
        return 'You can apply this when run ' . $run . ' ends.';
    }

    /** The card of a change read against a plan that changed since: nothing applied, Read it again (again()), Edit or Skip. */
    private static function changedSince(string $id, string $words): array
    {
        return AssistReply::proposal($id, self::CHANGED_SINCE, [], ['again', 'edit', 'skip'], '', 'Apply', $words);
    }

    /**
     * $reply (a change card that offers what it would with no run going on) as it stands now: while a run goes on, a change to
     * the plan is not offered (Apply goes, its note says when it can be); a note (Save as a note) and the rest are as they are.
     */
    private function now(string $datasetId, array $reply): array
    {
        $run = in_array('apply', $reply['actions'], true) && ($reply['apply_label'] ?? 'Apply') === 'Apply' ? $this->svc->runGoingOn($datasetId) : null;
        if ($run === null) { return $reply; }
        return array_replace($reply, ['actions' => array_values(array_diff($reply['actions'], ['apply'])),
            'note' => trim($reply['note'] . ' ' . self::applyWhenEnds($run->cycle))]);
    }

    /**
     * A change to what one row is: before the first run the search plans again with it (its new request as the request, else the
     * person's words added to it), the card as it is now kept so the new plan says what changed; after it, it needs a new search.
     * A planning that failed already (planned in this process) gave the search back: why, and the change failed (ReplanSnapshot).
     * @param array<string, mixed> $card @return array{0: array, 1: string}
     */
    private function replanned(string $datasetId, ChangeReading $r, string $words, array $card, string $id): array
    {
        if (!$this->svc->canReplan($datasetId)) { return [AssistReply::command('proposal', self::NEW_KIND), PlanChangeRecords::OPEN]; }
        $this->svc->patchDataset($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats,
            ['plan_card_before' => ['lines' => PlanCard::lines($card), 'plan' => $card['planId'] ?? null]])]);
        if (!$this->svc->replanWith($datasetId, $r->request ?? $words, $r->request !== null, $words, $id)) {
            return [AssistReply::command('proposal', self::NEW_KIND), PlanChangeRecords::OPEN];
        }
        $ds = $this->svc->getDataset($datasetId);
        $failed = ($ds->search['status'] ?? '') !== 'planning' ? ReplanSnapshot::saidOf($ds) : null;
        return $failed !== null ? [AssistReply::command('proposal', $failed), PlanChangeRecords::FAILED] : [AssistReply::planChanged([], self::PLANNING_AGAIN), PlanChangeRecords::APPLIED];
    }

    /**
     * After a change is applied (no run goes on), the search goes on by its state, and says so: a plan waiting on its card is
     * priced again; a search that ended waits on its card for the next run; a paused one, or one waiting on a decision, starts
     * its next run with it.
     */
    private function goOn(string $datasetId): string
    {
        $run = AppliedChange::nextRun($this->svc->runs($datasetId));
        $s = (array) $this->svc->getDataset($datasetId)->search;
        $status = (string) ($s['status'] ?? '');
        if ($status === 'waiting' && !empty($s['pending']['review'])) {
            $this->svc->repriceReview($datasetId);
            return self::APPLIED_REVIEW;
        }
        if ($status === 'done' || ($status === 'stopped' && ($s['error'] ?? null) !== 'planning_failed')) {
            $this->svc->searchLoop()?->findMore($datasetId, true, true);
            return 'Applied. The plan for run ' . $run . ' is below. Nothing runs until you proceed.';
        }
        return 'Applied. Run ' . $run . ' uses the new plan when it starts.';   // paused, or waiting on a decision
    }

    /**
     * The proposal card for a reading; its note ends with the lists the reading holds no more of than it can (cutSaid()), so a
     * change cut to fit is never shown as all of it. @param list<array<string, mixed>> $changes
     */
    private function reply(string $datasetId, string $id, Dataset $ds, PlanVersion $plan, ChangeReading $r, array $changes, string $words): array
    {
        $cut = self::cutSaid($r->capped);
        $note = static fn(string $n): string => trim($n . ' ' . $cut);
        $kept = trim(self::keptColumns($ds, $r) . (self::carriesCriteria($ds, $plan, $r) ? ' ' . self::CRITERIA_IN_REQUEST : ''));
        if ($r->kind !== null) {
            return $this->svc->canReplan($datasetId)
                ? AssistReply::proposal($id, self::READ, $changes, ['apply', 'edit', 'skip'], $note(self::REPLANS), 'Apply', $words)
                : AssistReply::proposal($id, self::READ, $changes, ['edit', 'skip'], $note(self::NEW_KIND), 'Apply', $words);
        }
        if ($r->rowsOnly || $changes === []) {
            $why = $r->why !== '' ? $r->why : ($kept !== '' ? $kept : ($r->rowsOnly ? self::ROWS_ONLY : self::FOUND_NOTHING));
            return AssistReply::proposal($id, self::NOTHING, [], ['apply', 'edit', 'skip'], $note($why), self::NOTE_LABEL, $words);
        }
        return AssistReply::proposal($id, self::READ, $changes, ['apply', 'edit', 'skip'], $note($kept), 'Apply', $words);
    }

    /**
     * Which lists a reading filled to its bound (ChangeReading::$capped, BOUNDS), in words: "Some of your change may be missing: I
     * read at most 20 searches to add." ('' for none), so a change cut to fit is never taken for all of it.
     * @param list<string> $capped
     */
    public static function cutSaid(array $capped): string
    {
        $lists = [];
        foreach (self::CAPPED as $key => $words) {
            if (in_array($key, $capped, true)) { $lists[] = ChangeReading::BOUNDS[$key] . ' ' . $words; }
        }
        if ($lists === []) { return ''; }
        $last = array_pop($lists);
        return 'Some of your change may be missing: I read at most ' . ($lists !== [] ? implode(', ', $lists) . ' and ' : '') . $last . '.';
    }

    /** True when the reading changes what makes a row count and there is no reading of the request to hold it (edited() adds it to the request). */
    private static function carriesCriteria(Dataset $ds, PlanVersion $plan, ChangeReading $r): bool
    {
        return $r->criteria !== null && $r->criteria !== ''
            && Assignment::fromArray($plan->body['understanding'] ?? ($ds->sources['understanding'] ?? null)) === null;
    }

    /** The columns the reading would remove that stay (they tell rows apart, or are the last), in words; '' for none. */
    private static function keptColumns(Dataset $ds, ChangeReading $r): string
    {
        $schema = array_values($ds->schema);
        $kept = [];
        foreach ($r->columnsRemove as $name) {
            $at = PlanEdits::columnAt($schema, $name, true);
            if ($at !== null && !PlanEdits::removable($schema, $ds->dedupKey, $at)) { $kept[] = Workbook::label((string) $schema[$at]['name']); }
        }
        if ($kept === []) { return ''; }
        return implode(' and ', $kept) . (count($kept) === 1 ? ' stays: the search needs it to tell rows apart.' : ' stay: the search needs them to tell rows apart.');
    }

    /** A refusal as its reply (the content check, the funds, a run that started after Apply asked, no words), else null. */
    private static function refusal(\Throwable $e): ?array
    {
        return match (true) {
            $e instanceof ContentRefused => AssistReply::policy($e),
            $e instanceof PolicyUnavailable => AssistReply::refused('policy', RefusalCopy::unavailable()),
            $e instanceof AiActionRefused => AssistReply::funds($e),
            $e instanceof RunGoesOn => AssistReply::command('proposal', self::applyWhenEnds($e->run)),   // one started after Apply asked
            $e instanceof NoChangeWords => AssistReply::command('change', self::NO_WORDS),   // spaces of a kind trim() keeps
            default => null,
        };
    }

    /** Why a change cannot be read or made now (a question or the planning waits), or null. */
    private static function waits(Dataset $ds): ?string
    {
        $s = (array) $ds->search;
        if (($s['status'] ?? '') === 'waiting' && is_array($s['pending']['question'] ?? null)) { return self::QUESTION; }
        return ($s['status'] ?? '') === 'planning' ? self::PLANNING : null;
    }

    /** The plan card of $ds with $plan (its steering's rules on Keep), as the reading and its preview read it. @return array<string, mixed> */
    private function card(Dataset $ds, PlanVersion $plan): array
    {
        return PlanCard::build($ds, $plan, [], $this->svc->steeringProfile($ds->id));
    }

    /**
     * The context's fingerprint: what a reading was made against, compared when it is applied. The self-check's searches waiting
     * to be applied are left out (they come and go between runs without changing the plan), unless the reading leaves one out
     * (a number past the plan's own searches). @param array<string, mixed> $context @param array<string, mixed> $card
     */
    private static function basis(array $context, array $card, ChangeReading $r): string
    {
        $own = count((array) ($card['searches'] ?? []));
        if (array_filter($r->searchesDrop, static fn(int $i): bool => $i >= $own) === []) { $context['searches'] = array_slice((array) $context['searches'], 0, $own); }
        return md5((string) json_encode($context));
    }

    /**
     * Whether the reading $rec kept still reads the plan as it is: the same plan, its basis the same, and its card's lines made
     * again from the search and plan as they are now (preview()) the same as the lines the person saw, so a change in any part
     * they touch (a column made unique or a row's identity, a search, a site, a rule) counts as a change since.
     * @param array<string, mixed> $card @param array<string, mixed> $rec
     */
    private function stillReads(Dataset $ds, PlanVersion $plan, array $card, array $rec, ChangeReading $r): bool
    {
        return $plan->id === ($rec['from_plan'] ?? null) && self::basis(self::context($ds, $plan, $card), $card, $r) === ($rec['basis'] ?? null)
            && $this->preview($ds, $plan, $card, $r) === array_values((array) ($rec['changes'] ?? []));
    }

    /** The plan's searches as the card numbers them (PlanCard::build). @return list<string> */
    private static function queries(PlanVersion $plan): array
    {
        return array_values(array_filter(array_map(static fn($q) => is_scalar($q) ? trim((string) $q) : '', (array) ($plan->body['queries'] ?? [])), 'strlen'));
    }

    /**
     * The self-check's searches waiting to be applied (open add_query proposals, StrategyProposals) that the plan does not have.
     * @param list<string> $searches @return list<array{id: string, query: string}>
     */
    private static function suggestions(Dataset $ds, array $searches): array
    {
        $out = [];
        foreach ((array) ($ds->stats['proposals'] ?? []) as $p) {
            $q = is_array($p) ? trim((string) ($p['query'] ?? '')) : '';
            if (($p['kind'] ?? '') === 'add_query' && ($p['state'] ?? '') === StrategyProposals::OPEN && $q !== '' && !in_array($q, $searches, true)
                && !in_array($q, array_column($out, 'query'), true)) {
                $out[] = ['id' => (string) $p['id'], 'query' => $q];
            }
        }
        return $out;
    }

    /** The waiting searches the reading drops (its numbers past the plan's own). @return list<array{id: string, query: string}> */
    private static function skippedSuggestions(Dataset $ds, PlanVersion $plan, ChangeReading $r): array
    {
        $queries = self::queries($plan);
        $waiting = self::suggestions($ds, $queries);
        return array_values(array_filter($waiting, static fn(int $i): bool => in_array(count($queries) + $i, $r->searchesDrop, true), ARRAY_FILTER_USE_KEY));
    }

    /**
     * $changes with a line for the waiting searches the change leaves out, after the searches' line (else before Keep).
     * @param list<array<string, mixed>> $changes @param list<array{id: string, query: string}> $skipped @return list<array<string, mixed>>
     */
    private static function withSkipped(array $changes, array $skipped): array
    {
        if ($skipped === []) { return $changes; }
        $line = ['key' => 'suggested', 'what' => 'Suggested searches', 'from' => '', 'to' => count($skipped) . ' skipped',
            'detail' => array_map(static fn(array $s): string => 'Skipped: ' . $s['query'], $skipped)];
        $keys = array_column($changes, 'key');
        $at = ($i = array_search('searches', $keys, true)) !== false ? $i + 1 : (($i = array_search('keep', $keys, true)) !== false ? $i : count($changes));
        array_splice($changes, $at, 0, [$line]);
        return $changes;
    }

    /** A plan input (a site search, or a search of a kind) in words, as the interpreter reads it. */
    private static function inputText(array $in): string
    {
        if (is_string($in['site'] ?? null)) { return \App\Lib\Harvester\Discovery\SiteSearchStrategy::label($in['site'], (array) ($in['search'] ?? [])); }
        $params = (array) ($in['params'] ?? []);
        $said = implode(', ', array_map(static fn($k, $v): string => $k . '=' . (is_scalar($v) ? (string) $v : (string) json_encode($v)), array_keys($params), $params));
        return trim((is_scalar($in['query'] ?? null) ? (string) $in['query'] : '') . ($said !== '' ? ' (' . $said . ')' : ''));
    }

    /** The search's fields $edited changes on $ds. @return array<string, mixed> */
    private static function patch(Dataset $ds, Dataset $edited): array
    {
        $out = [];
        foreach (['objective', 'schema', 'dedupKey', 'sources'] as $k) {
            if ($ds->{$k} !== $edited->{$k}) { $out[$k] = $edited->{$k}; }
        }
        return $out;
    }
}
