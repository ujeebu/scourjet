<?php
namespace App\Lib\Harvester\Assist;

use App\Lib\Harvester\Domain\Dataset;

/**
 * An assistant that answers questions only (PlanDataAssistant). The page asks it only for words it takes (a question), or that
 * the person sent as a question ("Ask it as a question" under a note); any other words go the change path as they would with no
 * assistant, with no check or charge of its own. A note's reply then offers to ask its words as a question.
 */
interface QuestionAssistant extends \App\Lib\Harvester\Service\Assistant
{
    /** Whether it answers $text (a question); false leaves it to the change path, nothing asked. */
    public function takes(string $text): bool;

    /**
     * The answer to $text, asked whatever its grammar ($sentAsQuestion: the person sent it as a question), a typed reply
     * (Service\AssistReply). @param array<string, mixed> $state Workbook::state() @return array<string, mixed>
     */
    public function ask(Dataset $ds, string $text, array $state, bool $sentAsQuestion = false): array;
}
