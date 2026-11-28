<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Assist\AnswerPrompt;

/**
 * A person's question about their search, answered in one AI call (Assist\AnswerPrompt) at the answer's output room
 * (AiActions::maxTokens('answer')), as an AI action of its own (AiActions, kind answer): refused before any AI is asked when
 * the budgets or the account cannot fund it, metered from the API's usage, one cost line (llm:assist:answer), debited hosted.
 * An answer that cannot be used (no answer, a cut or unreadable one) is not charged. Nothing is saved here: the answer is
 * returned.
 */
final class QuestionAnswers
{
    public function __construct(
        private readonly AiActions $actions,
        private readonly AnswerPrompt $prompt,
    ) {}

    /**
     * The answer to $question about $datasetId, from $context (Assist\AssistContext::of).
     *
     * @param array<string, mixed> $context
     * @return array{kind: 'answer'|'change', text: string, note: string, facts: list<array{label: string, value: string}>, filters: list<array{label: string, column: string, op: string, value: string}>}
     * @throws AiActionRefused when the budgets or the account cannot fund it; nothing is asked then
     * @throws \RuntimeException the AI did not answer
     */
    public function answer(string $datasetId, array $context, string $question): array
    {
        return $this->actions->run($datasetId, 'answer', fn(): array => $this->prompt->ask($context, $question, AiActions::maxTokens('answer')));
    }
}
