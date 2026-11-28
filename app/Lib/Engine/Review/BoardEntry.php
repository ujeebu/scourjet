<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/** One request on the review list: its state, its current plan (when planned), the review of that plan (when reviewed). */
final class BoardEntry
{
    public function __construct(
        public readonly ReviewRequest $request,
        public readonly string $status,
        public readonly ?PlanReading $plan,
        public readonly ?Review $review,
    ) {}

    /** The current plan's score, null until it is reviewed. */
    public function score(): ?int
    {
        return $this->status === ReviewBoard::REVIEWED ? $this->review?->score() : null;
    }

    /** The score of the reviewed plan the current one replaced (a held-out request planned again), null when none. */
    public function before(): ?int
    {
        return $this->plan?->before();
    }
}
