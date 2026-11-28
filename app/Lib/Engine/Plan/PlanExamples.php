<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Harvester\Domain\Dataset;

/**
 * Reviewed plans of requests like a search's, for the source plan's prompt (SourcePlanPrompt): each the request, and for each
 * part the reviewer fixed, what the plan proposed and the reviewer's take. The plan review's store answers it
 * (Engine\Review\ReviewExamples); none by default.
 */
interface PlanExamples
{
    /** @return list<array{request: string, fixes: list<array{part: string, proposed: string, take: string}>}> the most similar first */
    public function for(Dataset $d): array;
}
