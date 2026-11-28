<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Harvester\Domain\Dataset;

/**
 * Where a search's quick first answer comes from (the parked scout_answer): the stored answers of a head-to-head run
 * (StoredScoutSource, for the battery), or a model with web search asked live (LiveScoutSource, for later).
 */
interface ScoutSource
{
    /** The first answer to the search's request, or null when there is none (no answer, or no row in it). */
    public function answer(Dataset $d): ?ScoutAnswer;
}
