<?php
namespace App\Lib\Harvester;

/**
 * The planner's answer ran past the output limit twice: once as asked, once when asked again for
 * a compact plan (Planner::draft). The search stops with stop reason plan_too_long, which tells the
 * user so and offers a retry (SearchCopy). It wraps the second cut answer.
 */
final class PlanTooLong extends \RuntimeException
{
    public function __construct(\Throwable $cut)
    {
        parent::__construct('the plan ran past the output limit twice, the second time as a compact plan', 0, $cut);
    }
}
