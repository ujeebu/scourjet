<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * Why the action loop stopped (spec 6.5: every stop says which rule fired). $reason is the pass's stop reason as the
 * app reads it (v1's: target_rows, max_credits, deadline, halted, max_iterations, no_moves, unproductive_sources), $rule
 * the v2 rule that fired, $words what the Log says (null: the app already says it, as for a halt).
 */
final class Stop
{
    public function __construct(
        public readonly string $reason,
        public readonly string $rule,
        public readonly ?string $words = null,
    ) {}
}
