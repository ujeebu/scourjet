<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/** Plans one review request: the real setup and planner in the app (LivePlanPipeline), a script in tests. */
interface PlanPipeline
{
    public function plan(ReviewRequest $r): PlanAttempt;
}
