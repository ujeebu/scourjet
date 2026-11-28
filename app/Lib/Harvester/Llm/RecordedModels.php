<?php
namespace App\Lib\Harvester\Llm;

/**
 * A tape that knows the models its recording's calls were made with (LlmReplay): a replay asks, for each
 * kind of call, the model its recording used, whatever model the engine names now (TaphraLlm). Its
 * answers are then found by their exact key, priced as the run priced them, and a default model that
 * changed since the recording turns no replayed call into a miss.
 */
interface RecordedModels
{
    /**
     * The model the recording's calls of $purpose asked by $caller were made with (its key's), and the model that
     * answered them when the recording kept it (null: an older recording, priced at the first); null when the
     * recording holds none of them, or they were made with more than one model. $named: the model the engine names for the
     * call now; one that differs from the recording's is counted as a call replayed on the recorded model (stats).
     *
     * @return array{model: string, answered: ?string}|null
     */
    public function recordedModel(string $purpose, string $caller, ?string $named = null): ?array;
}
