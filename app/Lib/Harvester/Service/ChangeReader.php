<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Steering\{ChangeInterpreter, ChangeReading};

/**
 * A person's change to a search's plan, read in one AI call (Steering\ChangeInterpreter), at the change's output room
 * (AiActions::maxTokens('change')), and paid as the content check on the same words is (PolicySpend::beforeFirstPass):
 *
 * - before the search's first pass, as a planning step (PlanWorkflow::counted): charged when it answers, as a Planning line,
 *   as a plan drafted from Setup is, whether the first run then runs or not;
 * - after it, as an AI action of its own (AiActions, kind change): refused before any AI is asked when the budgets or the
 *   account cannot fund it, metered, one cost line (llm:assist:change), debited hosted.
 *
 * Nothing is changed or saved: the reading is returned. The words are checked by the caller first (RunService::readChange).
 */
final class ChangeReader
{
    public function __construct(
        private readonly DatasetRecords $records,
        private readonly PlanWorkflow $plans,
        private readonly AiActions $actions,
        private readonly ChangeInterpreter $interpreter,
    ) {}

    /**
     * @param array{request: string, row: string, criteria: string, where: string, columns: list<string>, searches: list<string>, site_searches: list<string>, rows_cap: int} $context the plan as the reading is told it
     * @throws AiActionRefused when the account cannot fund it (after the first pass the budgets too); nothing is asked then
     * @throws \RuntimeException when the AI fails (no answer, a cut or declined one)
     */
    public function read(string $datasetId, array $context, string $words): ChangeReading
    {
        $read = fn(): ChangeReading => $this->interpreter->read($context, $words, AiActions::maxTokens('change'));
        return PolicySpend::beforeFirstPass($this->records->get($datasetId))
            ? $this->plans->counted($datasetId, $read)
            : $this->actions->run($datasetId, 'change', $read);
    }
}
