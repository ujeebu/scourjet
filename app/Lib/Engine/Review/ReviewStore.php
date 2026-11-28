<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The reviews, one file per request (reviews/<id>.json): reviewing a plan again replaces its review. Each review saved is
 * also a label of the planning log (Engine\Log\Labels) in the storage given, when the log is on.
 */
final class ReviewStore
{
    /** @param ?string $logStorage the storage whose planning log labels each review saved (null: none) */
    public function __construct(private readonly RecordFiles $files, private readonly ?string $logStorage = null) {}

    public function get(string $id): ?Review
    {
        $d = $this->files->get($id);
        return $d !== null ? Review::fromArray($d) : null;
    }

    /** @param ?string $reviewerId who reviewed it, as an id (the admin's workspace; null: from the review's own `by`) */
    public function put(Review $review, ?string $reviewerId = null): void
    {
        $this->files->put($review->id, $review->toArray());
        \App\Lib\Engine\Log\Labels::planReview($this->logStorage, $review->id, $review, $reviewerId);
    }

    /** @return array<string, Review> by request id */
    public function all(): array
    {
        $out = [];
        foreach ($this->files->all() as $id => $d) {
            if (($r = Review::fromArray($d)) !== null) { $out[$id] = $r; }
        }
        return $out;
    }
}
