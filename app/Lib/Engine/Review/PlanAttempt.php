<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/** One attempt at planning a review request: the setup's structure and the plan body, or why it failed; what it cost either way. */
final class PlanAttempt
{
    /**
     * @param array<string, mixed> $structure the synthesizer's output (name, objective, schema, sources, dedupKey, budget)
     * @param array<string, mixed> $plan the plan body (v1's keys and the v2 block)
     */
    public function __construct(
        public readonly bool $ok,
        public readonly array $structure,
        public readonly array $plan,
        public readonly string $model,
        public readonly float $usd,
        public readonly float $seconds,
        public readonly string $error = '',
    ) {}
}
