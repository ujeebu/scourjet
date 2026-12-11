<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;

/**
 * The command center's feed (spec 6.4), oldest first: the request as the person wrote it, then, in the order they
 * happened, one block per run of this search (its number, how it stands, its rows, how many complete, its spend; a
 * running one with its newest lines), each message sent from the prompt with its typed reply (AssistLog), and the notes
 * saved elsewhere with their status. The current things (the question and the plan before the first run, a decision,
 * the engine's proposals) follow, rendered by the page from the state. A note deleted from the feed (NoteDeletion) keeps its
 * words there, marked "Deleted", and what its deletion said follows where it happened.
 *
 * A proposal's exchange carries its card's view (card: ProposalCard::forReply). With change_cards on, a change card (a change
 * in words, PlanChange) is shown as it stands now (PlanChange::current: Apply back once a run has ended, Read it again once
 * the plan changed since its reading, "being read again" meanwhile), and one a newer change replaced says it is not open.
 */
final class CommandFeed
{
    /** The newest lines a running run's block shows. */
    public const LIVE_LINES = 3;

    /** A search stopped by one of these stopped during its newest run ("The search stopped before it finished this run"). */
    private const MID_RUN_ERRORS = ['worker_died', WorkerFailure::WORKER_ERROR, WorkerFailure::OUT_OF_MEMORY, 'ai_refused', 'ai_unavailable'];

    /** How a run that ended on a stop says it ended, whatever its record's status (its own stop reason). */
    private const CUT_OFF = ['cancelled', 'paused', 'interrupted'];

    /**
     * Whether the state has a plan (or the question before it) waiting for the person, or its first look running before its plan
     * waits (FirstLook): the feed shows the plan card then.
     * @param array<string, mixed> $wb the state (Workbook::state)
     */
    public static function planWaits(array $wb): bool
    {
        return (($wb['status'] ?? '') === 'waiting' && (($wb['ready'] ?? null) !== null || is_array($wb['pending']['question'] ?? null)))
            || ($wb['look']['state'] ?? null) === FirstLook::RUNNING;
    }

    /**
     * @param ?PlanChange $changes the change cards as they stand (default: change_cards on, the search's own; off, none)
     * @return list<array{type: string, ts: string}&array<string, mixed>>
     */
    public static function items(RunService $svc, Dataset $ds, array $wb, ?PlanChange $changes = null): array
    {
        // A change card is shown as it stands (a change typed after a run is read into one whatever change_cards says: SteerAsk).
        $changes ??= new PlanChange($svc);
        $request = trim((string) ($ds->request ?? '')) !== '' ? trim((string) $ds->request) : trim($ds->objective !== '' ? $ds->objective : $ds->name);
        $items = [['type' => 'you', 'ts' => '', 'text' => $request]];

        // Each run of the search, Find more's too (Start over deletes them), with its rows (and how many are complete)
        // counted by its cycle.
        $mine = array_reverse($svc->runs($ds->id));   // oldest first
        $byCycle = [];
        if ($mine !== []) {
            $columns = Workbook::columns($ds);
            foreach ($svc->rows($ds->id) as $r) {
                // The rows the table shows as found (ResultRows), confirmed or partly confirmed.
                if (!ResultRows::is($r)) { continue; }
                $byCycle[$r->cycle]['rows'] = ($byCycle[$r->cycle]['rows'] ?? 0) + 1;
                if (ResultRows::confirmed($r)) { $byCycle[$r->cycle]['confirmed'] = ($byCycle[$r->cycle]['confirmed'] ?? 0) + 1; }
                if (Workbook::complete($r, $columns)) { $byCycle[$r->cycle]['complete'] = ($byCycle[$r->cycle]['complete'] ?? 0) + 1; }
            }
        }
        $redactor = null;
        $stoppedIn = self::stoppedIn($ds, $mine);
        foreach ($mine as $r) {
            $live = in_array($r->status->value, ['running', 'queued'], true);
            // Ended, not folded yet: its pass end (cuts, self-check, duplicate check) is on its way, its lines still come.
            $ending = \App\Lib\Harvester\Campaign\StepStarted::ending((array) $ds->search, $r);
            $s = $r->summary;
            $lines = [];
            if ($live || $ending) {
                // Made safe as the Log and the stream make them (the same LogRedactor: keys, and hosted, addresses hidden).
                $redactor ??= LogRedactor::forViewer($ds);
                // A step that started and has its result is no line of its own; the one still going is the live line (StepStarted).
                $events = \App\Lib\Harvester\Campaign\StepStarted::history($svc->runEvents($r->id, 0));
                foreach (array_slice($events, -self::LIVE_LINES) as $e) {
                    $lines[] = ['seq' => $e->seq, 'msg' => trim($redactor->line($e->message)), 'err' => $e->type === 'error',
                        'since' => \App\Lib\Harvester\Campaign\StepStarted::isStarted($e) ? $e->ts : ''];
                }
            }
            $state = self::runState($r, $live, $r->id === $stoppedIn);
            // The search's first look (FirstLook) is named so, never as a run of its own; it says how it ended as any run does.
            $items[] = ['type' => 'run', 'ts' => (string) $r->startedAt, 'id' => $r->id, 'n' => $r->cycle, 'status' => $r->status->value, 'live' => $live,
                'state' => $state, 'name' => FirstLook::isPass($r) ? FirstLook::runName(FirstLook::CYCLE) : FirstLook::runName($r->cycle),
                'rows' => (int) ($byCycle[$r->cycle]['rows'] ?? 0), 'confirmed' => (int) ($byCycle[$r->cycle]['confirmed'] ?? 0), 'complete' => (int) ($byCycle[$r->cycle]['complete'] ?? 0),
                // What the run spent, in the words of the one spend truth (the state's SpendSummary::view): '' when the state has none.
                'spend' => (string) ($wb['spend']['runs'][$r->id] ?? ''),
                'end' => SearchCopy::passEnd($r->haltReason ?? ($s['stopReason'] ?? null), $r->status->value, $s), 'lines' => $lines, 'ending' => $ending];
        }

        // The reviewer's suggestion after the newest finished run (its first sentence), to use as a change.
        $finished = array_values(array_filter($mine, static fn($r): bool => $r->finishedAt !== null));
        if ($finished !== []) {
            try { $review = Workbook::reviewerLine($svc->storedReview($ds->id)); } catch (\RuntimeException) { $review = ''; }
            $last = end($finished);
            if ($review !== '') { $items[] = ['type' => 'review', 'ts' => (string) $last->finishedAt, 'n' => $last->cycle, 'text' => $review]; }
        }

        // The messages sent from the prompt (Start over deletes them with the runs), and the notes saved some other way.
        $said = [];
        $answered = [];   // a proposal's id => what its Apply or Skip said: its card shows that, closed
        $asks = [];       // an ask's id => its answers (SteerAsk): its card shows them, closed
        $deleted = [];    // the notes deleted from the feed, as they were: their words stay, marked deleted
        foreach ($svc->assistEvents($ds->id) as $e) {
            $m = (array) ($e['metrics'] ?? []);
            $reply = AssistReply::clean($m['reply'] ?? null);
            if ($reply === null) { continue; }
            if (isset($m['answers'])) {
                // An ask's answers close its card with them (SteerAsk); a proposal's answer says what it did.
                if ($reply['kind'] === 'ask' && isset($reply['answers'])) { $asks[(string) $m['answers']] = $reply['answers']; continue; }
                $answered[(string) $m['answers']] = AssistLog::saidOf($reply);
                continue;
            }
            if (($gone = AssistLog::deleted($m)) !== null) {   // what the deletion said, a line of its own where it happened
                $deleted[$gone['id']] = $gone;
                $items[] = ['type' => 'exchange', 'ts' => (string) $e['ts'], 'words' => '', 'reply' => $reply];
                continue;
            }
            $words = (string) ($m['words'] ?? '');
            $said[trim($words)] = true;
            $items[] = ['type' => 'exchange', 'ts' => (string) $e['ts'], 'words' => $words, 'reply' => $reply + ['cost' => AssistLog::costOf($m)]];
        }
        foreach ($items as $k => $it) {
            if ($it['type'] === 'exchange' && $it['reply']['kind'] === 'ask') {
                $aid = (string) $it['reply']['id'];
                $items[$k]['reply'] = isset($asks[$aid]) ? array_replace($it['reply'], ['answers' => $asks[$aid]]) : SteerAsk::current($ds, $it['reply']);
                continue;
            }
            if ($it['type'] !== 'exchange' || $it['reply']['kind'] !== 'proposal') { continue; }
            $pid = (string) $it['reply']['id'];
            if (isset($answered[$pid])) {
                $items[$k]['reply']['answered'] = $answered[$pid];
            } elseif ($changes !== null && str_starts_with($pid, PlanChange::ID_PREFIX)) {
                $items[$k]['reply'] = self::change($changes, $ds, $it['reply']);
            }
            $items[$k]['card'] = ProposalCard::forReply($ds->id, $items[$k]['reply']);
        }
        foreach ((array) ($wb['notes'] ?? []) as $n) {
            if (isset($said[trim((string) $n['text'])])) { continue; }
            $items[] = ['type' => 'note', 'ts' => (string) ($n['at'] ?? ''), 'id' => (string) ($n['id'] ?? ''), 'text' => (string) $n['text'], 'status' => (string) ($n['status'] ?? ''),
                'used' => ($n['run'] ?? null) !== null, 'deleted' => false];
        }
        foreach ($deleted as $n) {
            if (isset($said[trim($n['text'])]) || trim($n['text']) === '') { continue; }
            $items[] = ['type' => 'note', 'ts' => $n['at'], 'id' => $n['id'], 'text' => $n['text'], 'status' => NoteDeletion::CHIP, 'used' => false, 'deleted' => true];
        }

        // Oldest first; the request stays first.
        $head = array_shift($items);
        usort($items, static fn(array $a, array $b): int => strcmp($a['ts'], $b['ts']));
        return array_merge([$head], $items);
    }

    /**
     * A change card not answered yet, as it stands (PlanChange::current); one the search's change is no longer (a newer change
     * replaced it) is closed, saying it is not open any more. @param array<string, mixed> $reply @return array<string, mixed>
     */
    private static function change(PlanChange $changes, Dataset $ds, array $reply): array
    {
        $cost = $reply['cost'] ?? null;
        $now = ($ds->stats[PlanChangeRecords::KEY]['id'] ?? null) === $reply['id']
            ? (AssistReply::clean($changes->current($ds->id, $reply)) ?? $reply)
            : $reply + ['answered' => PlanChange::NOT_OPEN];
        return $now + ($cost !== null ? ['cost' => $cost] : []);
    }

    /**
     * How a run stands, in a word or a few: "running"; "stopped" for the run the search stopped in and a run whose worker
     * failed; "done" for a run that finished; else how it ended, in plain words ("stopped by you", "hit its credit limit").
     */
    private static function runState(\App\Lib\Harvester\Domain\Run $r, bool $live, bool $stoppedIn): string
    {
        if ($live) { return 'running'; }
        $reason = $r->haltReason ?? ($r->summary['stopReason'] ?? null);
        if ($stoppedIn || $r->status->value === 'failed') { return 'stopped'; }
        if ($r->status->value === 'complete' && !in_array($reason, self::CUT_OFF, true)) { return 'done'; }
        return lcfirst(SearchCopy::passEnd($reason, $r->status->value, $r->summary));
    }

    /**
     * The run a stopped search stopped in: its search's newest run, when what stopped it happened during a run (its worker
     * died or failed: MID_RUN_ERRORS). Null otherwise (out of credits, a limit: the run before it finished).
     *
     * @param list<\App\Lib\Harvester\Domain\Run> $runs
     */
    private static function stoppedIn(Dataset $ds, array $runs): ?string
    {
        if (($ds->search['status'] ?? '') !== 'stopped' || !in_array($ds->search['error'] ?? null, self::MID_RUN_ERRORS, true)) { return null; }
        $newest = null;
        foreach ($runs as $r) {
            if (($r->summary['search_id'] ?? null) === ($ds->search['id'] ?? false) && ($newest === null || $r->cycle > $newest->cycle)) { $newest = $r; }
        }
        return $newest?->id;
    }

    /**
     * A note's chip, from the notes as they stand (a reply's note_id, or its words), with the note's id (what Delete note
     * posts). A note with an id that is no longer among them was deleted: "Deleted", nothing to delete. Null when no note is
     * known by its words. @return ?array{status: string, used: bool, id: string, deleted: bool}
     */
    public static function noteStatus(array $wb, string $noteId, string $words): ?array
    {
        foreach ((array) ($wb['notes'] ?? []) as $n) {
            if (($noteId !== '' && ($n['id'] ?? '') === $noteId) || ($noteId === '' && trim((string) $n['text']) === trim($words))) {
                return ['status' => (string) ($n['status'] ?? ''), 'used' => ($n['run'] ?? null) !== null, 'id' => (string) ($n['id'] ?? ''), 'deleted' => false];
            }
        }
        return $noteId !== '' ? ['status' => NoteDeletion::CHIP, 'used' => false, 'id' => $noteId, 'deleted' => true] : null;
    }
}
