<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

/**
 * A model asked for a search's quick first answer (LiveScoutSource): a cheap model with a web search tool (Anthropic's web
 * search tool on the hosted key, or OpenAI's). No live client is built yet: one goes behind the AI meter and the no-network
 * guard like every other call, with its own purpose for the recordings.
 */
interface WebSearchModel
{
    /** The model's answer text to $prompt, or null when it gave none. */
    public function answer(string $prompt): ?string;

    /** What it is, for the plan (its model and tool). */
    public function name(): string;

    /** True when it searches the web: the pages its answer cites are pages it read. */
    public function searches(): bool;
}
