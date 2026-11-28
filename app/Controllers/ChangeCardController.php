<?php

namespace App\Controllers;

use App\Lib\Account\Edition;
use App\Lib\Clock;
use App\Lib\Harvester\Service\{AssistLimits, AssistLog, AssistReply, CommandFeed, PlanChange, PlanChangeRecords, ProposalCard, RunService, Workbook};

/**
 * The answers to a change card in the command center's feed (spec item 3, change_cards on: a change in words read by
 * PlanChange, its id PlanChange::ID_PREFIX), posted to the route of every proposal's answer, POST
 * /datasets/{id}/assist/{pid}/{action} (DatasetController::assistAnswer hands a change card's here): apply, again or skip.
 *
 * - Apply: PlanChange::apply. A change that changes nothing in the plan is the person's note, saved by the steering path
 *   ($note: DatasetController's), which asks first while a run goes on ("Apply this change", its card returned as it is); a
 *   note not saved leaves the change open to try again (PlanChange::reopen).
 * - Read it again: PlanChange::again, a reading of its own.
 * - Skip: PlanChange::skip.
 * An answer that asks the AI (Read it again, a note's steering read, a re-plan for a new kind of row) is a message as a typed
 * one is (AssistLimits: counted, and one of the server's places while it is asked); one the limits refuse asks nothing and
 * leaves the card as it was, the reason after it. A reading (propose(), Read it again) is asked only while searches can run
 * (hosted: HostedReadiness, as the steering path asks first), else refused in the steering path's words, nothing read.
 *
 * The answer is the card's exchange again. A card done with (made, saved, skipped, read again) is closed with what the answer
 * said, kept on the search's log as that card's answer, so it stays closed after a reload; a new reading follows as an exchange
 * of its own, marked as the one that renews the card (data-renews: proposal-card.js moves keyboard focus to it). An answer that
 * moved nothing (the card answered already in another tab, or a newer change replaced it) keeps nothing: the card shows the
 * answer it has, else that it is not open any more. A card still open (a run goes on, the plan changed since, a refusal, being
 * read again) is shown as it stands (PlanChange::current), followed by the answer when the card does not say it itself (a
 * refusal shown, not kept: it took nothing, as a typed message's refusal is not). Then, out of band,
 * the state's regions a message puts back (the commands, the spend, the plan-ready line, the notes) and, after an Apply that
 * changed a plan waiting on its card, that card (preflight C19: the feed's key does not move then, so nothing else shows it).
 */
final class ChangeCardController
{
    use DatasetViews;

    public const ACTIONS = ['apply', 'again', 'skip'];
    /** What a card read again says, closed: its new reading follows it. */
    public const READ_AGAIN = 'Read again against the plan as it is now. The new reading is below.';
    /** The state's regions an answer puts back, as a message's do (DatasetController::ccReply). */
    private const REGIONS = ['toolbar', 'strip', 'ready', 'chips', 'ccpill', 'spend', 'notes', 'steern', 'leave'];

    /** @var \Closure(string): bool whether searches cannot run now (true: refused and logged, with where it was asked) */
    private readonly \Closure $unready;

    /** @param ?\Closure(string): bool $unready whether searches cannot run now (default: the edition's Operations::readinessRefuse) */
    public function __construct(private readonly RunService $svc, private readonly PlanChange $changes, private readonly AssistLimits $limits, ?\Closure $unready = null)
    {
        $this->unready = $unready ?? static fn(string $where): bool => \App\Lib\Edition\Extensions::operations()->readinessRefuse($where);
    }

    /** The controller for $svc's change cards, as the dataset page answers them: its limits the server's (AssistLimits::under). */
    public static function of(RunService $svc): self
    {
        return new self($svc, new PlanChange($svc), AssistLimits::under(dirname(Edition::storageDir())));
    }

    /**
     * A change in words read as a card (PlanChange::propose; $checked: the words were checked on their way here), once searches can
     * run; else the steering path's refusal (DatasetController::steerTake), nothing read. The command center's prompt sends it here.
     * @return array<string, mixed> an AssistReply
     */
    public function propose(string $id, string $words, bool $checked): array
    {
        return $this->unavailable($id) ?? $this->changes->propose($id, $words, $checked);
    }

    /**
     * The answer $action to the change card $pid of search $id, as HTML for the feed.
     * @param \Closure(string): array{0: array, 1: ?string} $note the steering path for words that change nothing in the plan:
     *   [its typed reply, or the HTML of the "Apply this change" card it asks first with]
     */
    public function answer(string $id, string $pid, string $action, \Closure $note): string
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $t0 = microtime(true);
        $waited = CommandFeed::planWaits($this->state($id));
        [$reply, $ask] = match ($action) {
            'apply' => $this->apply($id, $pid, $note),
            'again' => $this->paid($id, fn(): array => [$this->unavailable($id) ?? $this->changes->again($id, $pid), null]),
            default => [$this->changes->skip($id, $pid), null],
        };
        if ($ask !== null) { return $ask; }   // asked first: "Apply this change" (HX-Retarget #sj-apply)
        $usd = $this->usdSince($id, $since);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $asked = AssistLog::asked($this->svc->assistEvents($id), $pid);
        $state = $this->changes->state($id, $pid);
        $wb = $this->state($id);
        $out = in_array($state, [PlanChangeRecords::OPEN, PlanChangeRecords::REPLACED, PlanChangeRecords::READING], true)
            ? $this->stillOpen($id, $asked, $reply, $usd, $ms, $wb)
            : $this->closed($id, $pid, $asked, $reply, $usd, $ms, $wb);
        foreach (self::REGIONS as $region) { $out .= self::view('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true]); }
        if ($action === 'apply' && in_array($state, [PlanChangeRecords::APPLIED, PlanChangeRecords::FAILED], true) && $waited && CommandFeed::planWaits($wb)) {
            $out .= PlanCardController::inline($this->svc, $id, true);
        }
        return $out;
    }

    /**
     * Apply: the change made (planning the search again for a new kind of row asks the AI: a message), or its note saved by the
     * steering path (it reads the note: a message). @return array{0: array, 1: ?string} [reply, the ask's HTML]
     */
    private function apply(string $id, string $pid, \Closure $note): array
    {
        if ($this->changes->replans($id, $pid)) { return $this->paid($id, fn(): array => [$this->changes->apply($id, $pid), null]); }
        $r = $this->changes->apply($id, $pid);
        if (($r['kind'] ?? '') !== 'note_path') { return [$r, null]; }
        [$reply, $ask] = $this->paid($id, static fn(): array => $note((string) ($r['words'] ?? '')));
        if ($ask !== null || ($reply['kind'] ?? '') !== 'note') { $this->changes->reopen($id, $pid); }
        return [$reply, $ask];
    }

    /**
     * $call (an answer that asks the AI) as one of the search's and the account's messages, as a typed message is
     * (DatasetController::assistReply): counted first, then one of the server's places while it is asked; refused by either,
     * nothing is asked and the limit's words are the reply. @param \Closure(): array{0: array, 1: ?string} $call
     * @return array{0: array, 1: ?string}
     */
    private function paid(string $id, \Closure $call): array
    {
        if (($why = $this->limits->take($id, $this->svc->getDataset($id)->workspaceId)) !== null) { return [AssistReply::refused('limit', $why), null]; }
        $lease = $this->limits->lease();
        if ($lease === null) { return [AssistReply::refused('limit', AssistLimits::BUSY), null]; }
        try {
            return $call();
        } finally {
            $this->limits->release($lease);
        }
    }

    /**
     * The card done with: closed with what its answer said (kept as its answer), and a new reading after it as its own exchange. An
     * answer that moved nothing (PlanChange::notOpen) keeps nothing: the card says the answer it has, else that.
     * @param ?array{words: string, reply: array} $asked @param array<string, mixed> $wb
     */
    private function closed(string $id, string $pid, ?array $asked, array $reply, float $usd, int $ms, array $wb): string
    {
        $renewed = ($reply['kind'] ?? '') === 'proposal' && ($reply['id'] ?? '') !== $pid;   // Read it again's new card
        $answer = $renewed ? AssistReply::command('proposal', self::READ_AGAIN) : $reply;
        $moved = !PlanChange::notOpen($reply);
        $had = AssistLog::answerTo($this->svc->assistEvents($id), $pid);   // kept already (a re-plan that failed keeps its own)
        if ($moved && $had !== AssistLog::saidOf($answer)) { $this->svc->noteAssist($id, '', $answer, $renewed ? 0.0 : $usd, $renewed ? 0 : $ms, $pid); }
        $said = $moved ? AssistLog::saidOf($answer) : ($had ?? AssistLog::saidOf($reply));
        $out = $asked !== null ? $this->exchange($id, $asked['words'], $asked['reply'] + ['answered' => $said], $wb)
            : ($renewed ? '' : $this->exchange($id, '', $reply, $wb));
        return $renewed ? $out . $this->kept($id, $reply, $usd, $ms, $wb, $pid) : $out;
    }

    /** The steering path's refusal while searches cannot run (hosted), asked before a reading; null when it may be read. */
    private function unavailable(string $id): ?array
    {
        return ($this->unready)('change ' . $id) ? AssistReply::command('steer', DatasetController::aiUnavailableMessage('Steering')) : null;
    }

    /**
     * The card still open, as it stands now, and the answer after it when the card does not say it itself (a refusal, the AI
     * down). @param ?array{words: string, reply: array} $asked @param array<string, mixed> $wb
     */
    private function stillOpen(string $id, ?array $asked, array $reply, float $usd, int $ms, array $wb): string
    {
        if ($asked === null) { return $this->kept($id, $reply, $usd, $ms, $wb); }
        $card = (AssistReply::clean($this->changes->current($id, $asked['reply'])) ?? $asked['reply']) + ['cost' => $asked['reply']['cost'] ?? ''];
        $said = AssistLog::saidOf($reply);
        $itself = $said !== '' && (str_contains((string) $card['summary'], $said) || str_contains((string) ($card['note'] ?? ''), $said));
        $after = match (true) {
            $itself => '',
            ($reply['kind'] ?? '') === 'refused' => $this->exchange($id, '', $reply, $wb),   // shown, not kept: it took nothing
            default => $this->kept($id, $reply, $usd, $ms, $wb),
        };
        return $this->exchange($id, $asked['words'], $card, $wb) . $after;
    }

    /**
     * $reply as an exchange of its own (no words of the person's: it answers the card above), kept on the search's log; $renews, the
     * card a new reading renews (Read it again's). @param array<string, mixed> $wb
     */
    private function kept(string $id, array $reply, float $usd, int $ms, array $wb, ?string $renews = null): string
    {
        $this->svc->noteAssist($id, '', $reply, $usd, $ms);
        return $this->exchange($id, '', $reply + ['cost' => AssistLog::said($usd)], $wb, $renews);
    }

    /**
     * One exchange of the feed (_cc_reply), its proposal's card made for it; $renews, the change card it renews (data-renews, for
     * proposal-card.js: only in the answer that made it). @param array<string, mixed> $wb
     */
    private function exchange(string $id, string $words, array $reply, array $wb, ?string $renews = null): string
    {
        $card = ProposalCard::forReply($id, $reply);
        if ($card !== null && $renews !== null) { $card['data']['renews'] = $renews; }
        return self::view('_cc_reply', ['words' => $words, 'reply' => $reply, 'card' => $card, 'datasetId' => $id, 'wb' => $wb, 'live' => false]);
    }

    /** @return array<string, mixed> the search's state (Workbook::state) */
    private function state(string $id): array
    {
        return (new Workbook($this->svc))->snapshot($id)['state'];
    }

    /** What the answer's AI cost (a reading, a note's, their content checks), in dollars; 0 when its lines cannot be read. */
    private function usdSince(string $id, string $since): float
    {
        try {
            return AssistLog::aiUsdSince($this->svc->cost('dataset', $id)->entries, $since);
        } catch (\Throwable $e) {
            error_log('SJ command center: the cost of a change card answer on ' . $id . ': ' . $e->getMessage());
            return 0.0;
        }
    }
}
