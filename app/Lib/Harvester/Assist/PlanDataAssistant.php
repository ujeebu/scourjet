<?php
namespace App\Lib\Harvester\Assist;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Service\{AiActionRefused, AssistReply, QuestionAnswers, RunService};

/**
 * The plan-and-data assistant (spec item 17): a question typed into the command center gets an answer, in one AI call over what
 * the search knows of itself (AssistContext: the plan card's lines, the runs, the newest run's log and the rows found), metered
 * and billed as an AI action (QuestionAnswers). Words that do not ask (QuestionText) are left to the change path, nothing asked.
 *
 * The answer is the model's words, its facts, and its filters as links that show those rows in the table (cc.js `matches`). A
 * message the model reads as a change, in any language, is not answered: one line says so, in the person's language (the
 * model's; CHANGE when it gives none), and offers "Send it as a change" (none when the person sent it as a question: its
 * words were saved as a note already). An answer to words sent as a question
 * whose note is still saved says so on a line of its own: the note steers the next run. Refused for want of funds, it says so
 * (nothing asked, nothing charged); when the AI does not answer, one plain line says so: hosted, that nothing was charged (an
 * unusable answer is ScourJet's own cost); self-hosted, only that no answer came back (its tokens are the person's own AI bill).
 */
final class PlanDataAssistant implements QuestionAssistant
{
    /** What a message the model read as a change gets when the model gave no line in the person's language. */
    public const CHANGE = AnswerPrompt::CHANGE_LINE;
    public const NOTHING_SAVED = AnswerPrompt::NOTHING_SAVED;
    /** What a question gets when the AI did not answer (hosted; self-hosted), or the search could not be read for it. */
    public const AI_DOWN = 'I could not answer: the AI did not answer. Nothing was charged. Try again.';
    public const AI_DOWN_SELF_HOSTED = 'I could not answer. No answer came back. Try again.';
    public const UNREAD = 'I could not answer: this search could not be read just now. Nothing was charged. Try again.';
    /** The line an answer to words sent as a question adds while their note is still saved (the model's, in the person's language, first). */
    public const NOTE_KEPT = AnswerPrompt::NOTE_KEPT;
    /** Marks an answer the model read as a change (its value 'change'): the caller may take the words down the change path instead. */
    public const READ_AS = 'read_as';

    public function __construct(
        private readonly QuestionText $questions,
        private readonly AssistContext $context,
        private readonly QuestionAnswers $answers,
        /** Whether a failed answer says nothing was charged (hosted); null: the edition's. */
        private readonly ?bool $hosted = null,
    ) {}

    /** The assistant over $svc's searches, or null when it has no AI to answer with (RunService::answers). */
    public static function of(RunService $svc): ?self
    {
        $answers = $svc->answers();
        return $answers === null ? null : new self(new QuestionText(), new AssistContext($svc), $answers);
    }

    public function takes(string $text): bool
    {
        return $this->questions->is($text);
    }

    /** The answer to a question, null for words that do not ask (the change path's). */
    public function reply(Dataset $ds, string $text, array $state): ?array
    {
        return $this->takes($text) ? $this->ask($ds, $text, $state) : null;
    }

    public function ask(Dataset $ds, string $text, array $state, bool $sentAsQuestion = false): array
    {
        try {
            $context = $this->context->of($ds, $state);
        } catch (\Throwable $e) {
            error_log('SJ assistant: the context of ' . $ds->id . ' was not read: ' . $e::class . ': ' . $e->getMessage());
            return AssistReply::command('answer', self::UNREAD);
        }
        // Sent as a question while their note is saved: the model is told (NOTE), and says so in the person's language.
        $note = $sentAsQuestion && $this->context->hasNote($ds->id, $text);
        try {
            $a = $this->answers->answer($ds->id, $context + ['note' => $note], $text);
        } catch (AiActionRefused $e) {
            return AssistReply::funds($e);
        } catch (\Throwable $e) {
            error_log('SJ assistant: no answer for ' . $ds->id . ': ' . $e::class . ': ' . $e->getMessage());
            return AssistReply::command('answer', ($this->hosted ?? \App\Lib\Account\Edition::isHosted()) ? self::AI_DOWN : self::AI_DOWN_SELF_HOSTED);
        }
        if ($a['kind'] === 'change') {
            $line = $a['text'] !== '' ? $a['text'] : ($sentAsQuestion ? self::CHANGE : self::CHANGE . ' ' . self::NOTHING_SAVED);
            // READ_AS: the command center hands the words to the change path in the same message (one handling, one reply), and
            // shows this line only where there is none.
            return self::answerOf($line) + ($sentAsQuestion ? [] : ['resend' => true]) + [self::READ_AS => 'change'];
        }
        $kept = $note ? "\n" . ($a['note'] !== '' ? $a['note'] : self::NOTE_KEPT) : '';
        return self::answerOf($a['text'] . $kept, $a['facts'], array_map(self::link(...), $a['filters']));
    }

    /** It makes no proposals. */
    public function answer(Dataset $ds, string $proposalId, string $action): ?array
    {
        return null;
    }

    /** @param list<array{label: string, value: string}> $facts @param list<array{label: string, filter: array}> $links */
    private static function answerOf(string $text, array $facts = [], array $links = []): array
    {
        return ['kind' => 'answer', 'text' => $text, 'facts' => $facts, 'links' => $links, 'sources' => [], 'credits' => 0.0];
    }

    /**
     * A filter of the answer as a link that shows its rows (cc.js `matches`): {column, empty}, {column, contains} or {column, equals}.
     * @param array{label: string, column: string, op: string, value: string} $f @return array{label: string, filter: array<string, mixed>}
     */
    private static function link(array $f): array
    {
        $filter = match ($f['op']) {
            'empty' => ['column' => $f['column'], 'empty' => true],
            'filled' => ['column' => $f['column'], 'empty' => false],
            'contains' => ['column' => $f['column'], 'contains' => $f['value']],
            default => ['column' => $f['column'], 'equals' => $f['value']],
        };
        return ['label' => $f['label'], 'filter' => $filter];
    }
}
