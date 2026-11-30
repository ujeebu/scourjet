<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Policy\{ContentRefused, PolicyUnavailable, RefusalCopy};
use App\Lib\Harvester\Steering\SteerReader;

/**
 * A message typed in the command center after a search ran: one reading decides its one handling (RunService::readSteer), before
 * anything is saved or changed, as a new search reads its request first.
 *
 * - A question goes to the plan-and-data assistant; a note (which rows to keep, nothing to guess) to the steering path, as before.
 *   take() says which; the caller hands it on, and nothing else answers the message.
 * - A change to what counts, where the search looks or the columns is read into the plan (PlanChange::propose: "How I read your
 *   change", made only once the person applies it, for the next run). A change to what counts or where that the reading would
 *   have to guess at asks first: its questions on the same card a new search asks on (QuestionCard, in the message's language),
 *   kept as the search's one open ask (stats.steer_ask: {id, state, words, questions, language, answers, at}). answer() takes the
 *   answers, or "Use your best guesses" (each question's first option), and reads the change with them.
 *
 * A new message replaces an open ask (its card then says it is not open any more); answers sent to an ask that is not open change
 * nothing.
 */
final class SteerAsk
{
    /** Where the open ask is kept on the search's stats. */
    public const KEY = 'steer_ask';
    /** An ask's id starts so (then 12 hex). */
    public const ID_PREFIX = 'ask_';
    public const OPEN = 'open';
    public const ANSWERED = 'answered';
    public const REPLACED = 'replaced';

    /** Said when the reading could not be made (the AI did not answer): nothing was saved or changed. */
    public const AI_DOWN = 'I could not read that: the AI did not answer. Nothing was saved. Try again.';

    public function __construct(private readonly RunService $svc, private readonly ?PlanChange $changes = null) {}

    /**
     * The one handling of $words: ['to' => 'question'] (the assistant answers it), ['to' => 'note'] (the steering path saves it),
     * or ['to' => 'reply', 'reply' => an AssistReply]: the questions asked first (kind ask), "How I read your change" (a proposal),
     * or why it was not read. $checked: the words were checked in this request already.
     *
     * @return array{to: string, reply?: array<string, mixed>}
     */
    public function take(string $datasetId, string $words, bool $checked = false): array
    {
        $ds = $this->svc->getDataset($datasetId);
        $plan = $this->svc->approvedPlan($datasetId);
        if ($plan === null) { return ['to' => 'note']; }   // nothing to read a change against: the steering path, as before
        $card = PlanCard::build($ds, $plan, [], $this->svc->steeringProfile($datasetId));
        try {
            $read = $this->svc->readSteer($datasetId, PlanChange::context($ds, $plan, $card), $words, $checked);
        } catch (ContentRefused $e) {
            return ['to' => 'reply', 'reply' => AssistReply::policy($e)];
        } catch (PolicyUnavailable) {
            return ['to' => 'reply', 'reply' => AssistReply::refused('policy', RefusalCopy::unavailable())];
        } catch (AiActionRefused $e) {
            return ['to' => 'reply', 'reply' => AssistReply::funds($e)];
        } catch (NoChangeWords) {
            return ['to' => 'reply', 'reply' => AssistReply::command('change', PlanChange::NO_WORDS)];
        } catch (\RuntimeException $e) {
            error_log('SJ message on ' . $datasetId . ' not read: ' . $e::class . ': ' . $e->getMessage());
            return ['to' => 'reply', 'reply' => AssistReply::command('change', self::AI_DOWN)];
        }
        $this->close($datasetId);   // a new message: an ask left open is not any more
        if ($read['handling'] !== SteerReader::CHANGE) { return ['to' => $read['handling']]; }
        if ($read['questions'] === []) { return ['to' => 'reply', 'reply' => $this->changes()->propose($datasetId, $words, true)]; }
        $id = self::ID_PREFIX . bin2hex(random_bytes(6));
        $lang = $read['language'] !== '' ? $read['language'] : self::languageOf($ds);
        $record = ['id' => $id, 'state' => self::OPEN, 'words' => trim($words), 'questions' => $read['questions'], 'language' => $lang,
            'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
        $this->svc->patchDataset($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [self::KEY => $record])]);
        return ['to' => 'reply', 'reply' => AssistReply::ask($id, $read['questions'], $lang)];
    }

    /**
     * The answers to the open ask $askId ($answers by question id: an option or the person's own words; $guesses: "Use your best
     * guesses", each question's first option), and the change read with them (PlanChange::propose). [the ask as answered (kind ask,
     * its answers), the reply that follows it]; [null, a command] when the ask is not open (answered already, replaced) or nothing
     * was answered. A refusal or an AI that did not answer leaves the ask open, its answers as they were.
     *
     * @param array<string, mixed> $answers
     * @return array{0: ?array<string, mixed>, 1: array<string, mixed>}
     */
    public function answer(string $datasetId, string $askId, array $answers, bool $guesses = false): array
    {
        $rec = $this->open($datasetId, $askId);
        if ($rec === null) { return [null, AssistReply::command('ask', PlanChange::NOT_OPEN)]; }
        $chosen = [];
        foreach ($rec['questions'] as $q) {
            $a = $guesses ? (string) $q['options'][0] : (is_scalar($answers[$q['id']] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $answers[$q['id']])) : '');
            $chosen[$q['id']] = mb_substr($a !== '' ? $a : (string) $q['options'][0], 0, 200);   // one left unanswered keeps its best guess
        }
        if (!$guesses && array_filter($rec['questions'], static fn(array $q): bool => is_scalar($answers[$q['id']] ?? null) && trim((string) $answers[$q['id']]) !== '') === []) {
            return [null, AssistReply::command('ask', 'Pick an answer, or use your best guesses.')];
        }
        $reply = $this->changes()->propose($datasetId, self::withAnswers((string) $rec['words'], $rec['questions'], $chosen));
        if (($reply['kind'] ?? '') === 'refused' || (($reply['kind'] ?? '') === 'command' && in_array($reply['result'] ?? '', [PlanChange::AI_DOWN, PlanChange::NO_WORDS], true))) {
            return [null, $reply];   // nothing taken: the questions stay open
        }
        $taken = $this->svc->patchDataset($datasetId, static function (Dataset $d) use ($askId, $chosen, $guesses): array {
            $r = $d->stats[self::KEY] ?? null;
            if (!is_array($r) || ($r['id'] ?? null) !== $askId) { return []; }
            return ['stats' => array_replace($d->stats, [self::KEY => ['state' => self::ANSWERED, 'answers' => $chosen, 'guesses' => $guesses] + $r])];
        });
        $closed = AssistReply::ask($askId, $rec['questions'], (string) $rec['language'], $chosen);
        return [($taken->stats[self::KEY]['id'] ?? null) === $askId ? $closed : null, $reply];
    }

    /** The search's open ask $askId as kept, or null when the search's ask is another one or not open. @return ?array<string, mixed> */
    public function open(string $datasetId, string $askId): ?array
    {
        $r = $this->svc->getDataset($datasetId)->stats[self::KEY] ?? null;
        return is_array($r) && ($r['id'] ?? null) === $askId && ($r['state'] ?? '') === self::OPEN && is_array($r['questions'] ?? null) && $r['questions'] !== [] ? $r : null;
    }

    /**
     * An ask card ($reply, kind ask) as it stands now: answered (its answers kept on the search), not open any more (a newer message
     * replaced it), or open. @param array<string, mixed> $reply @return array<string, mixed>
     */
    public static function current(Dataset $ds, array $reply): array
    {
        $r = $ds->stats[self::KEY] ?? null;
        if (!is_array($r) || ($r['id'] ?? null) !== ($reply['id'] ?? '')) { return $reply + ['answered' => PlanChange::NOT_OPEN]; }
        if (($r['state'] ?? '') === self::ANSWERED) { return array_replace($reply, ['answers' => (array) ($r['answers'] ?? [])]); }
        return ($r['state'] ?? '') === self::OPEN ? $reply : $reply + ['answered' => PlanChange::NOT_OPEN];
    }

    /**
     * The person's words with their answers after them, as the change is read (one line each: the question, then the answer).
     * @param list<array{id: string, text: string, options: list<string>}> $questions @param array<string, string> $chosen
     */
    public static function withAnswers(string $words, array $questions, array $chosen): string
    {
        $lines = [];
        foreach ($questions as $q) {
            if (($chosen[$q['id']] ?? '') !== '') { $lines[] = rtrim($q['text']) . ' ' . $chosen[$q['id']]; }
        }
        return trim($words) . ($lines !== [] ? "\nMy answers to your questions:\n" . implode("\n", $lines) : '');
    }

    /** The search's open ask, if any, marked replaced: a newer message came. */
    private function close(string $datasetId): void
    {
        $r = $this->svc->getDataset($datasetId)->stats[self::KEY] ?? null;
        if (!is_array($r) || ($r['state'] ?? '') !== self::OPEN) { return; }
        $this->svc->patchDataset($datasetId, static function (Dataset $d): array {
            $r = $d->stats[self::KEY] ?? null;
            return is_array($r) && ($r['state'] ?? '') === self::OPEN ? ['stats' => array_replace($d->stats, [self::KEY => ['state' => self::REPLACED] + $r])] : [];
        });
    }

    /** The language the search's request is read in (its reading's), '' when it says none. */
    private static function languageOf(Dataset $ds): string
    {
        return \App\Lib\Harvester\Understanding\Assignment::fromArray($ds->sources['understanding'] ?? null)?->language ?? '';
    }

    private function changes(): PlanChange
    {
        return $this->changes ?? new PlanChange($this->svc);
    }
}
