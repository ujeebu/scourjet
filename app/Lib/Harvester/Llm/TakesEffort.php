<?php
namespace App\Lib\Harvester\Llm;

/**
 * A client whose requests can name how much the model thinks: ScourJet's level (Effort: low, medium, high, xhigh, max;
 * null for none), sent in the form its API takes (AnthropicClient, OpenAiClient). TaphraLlm names the effort of each
 * call's purpose.
 */
interface TakesEffort
{
    /** This client, its requests naming $effort (null: none, the model's own default). */
    public function withEffort(?string $effort): static;
}
