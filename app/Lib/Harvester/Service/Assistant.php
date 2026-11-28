<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;

/**
 * The assistant behind the command center's prompt (spec 6.4): the engine's, built apart from the page. The page asks it
 * after the limits, the funds (once the search has run) and the content check, so it only ever sees text that passed
 * them. It answers with a typed reply (AssistReply: answer, note, proposal, plan_changed, command, clarify, refused), or
 * null to leave the text to the steering path (a change in words: before the first run the plan is made again with it,
 * after it a steering note).
 */
interface Assistant
{
    /** @param array $state Workbook::state() @return ?array a typed reply (AssistReply) */
    public function reply(Dataset $ds, string $text, array $state): ?array;

    /** The person's answer to one of its proposals: apply or skip. @return ?array a typed reply (a command's result, or a note) */
    public function answer(Dataset $ds, string $proposalId, string $action): ?array;
}
