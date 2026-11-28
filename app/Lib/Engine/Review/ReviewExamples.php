<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

use App\Lib\Engine\Plan\PlanExamples;
use App\Lib\Harvester\Domain\Dataset;

/**
 * The reviewed fixes the source plan sees on a similar request (the plan review's learning): up to MAX reviews of the
 * learning set that fixed at least one part, the most similar first, each as the request, what the plan proposed for each
 * fixed part and the reviewer's take. A held-out request is never one (it measures the planner); nor is the search's own
 * request. Similarity is the overlap of words (Jaccard) between the search's request and its kind (the set's label when the
 * request is one of the set, else the setup's entity type) and each example's request and kind; no shared word, no example.
 */
final class ReviewExamples implements PlanExamples
{
    public const MAX = 3;

    /** Words shorter than this carry little of a request's meaning (articles, prepositions, in any language). */
    private const MIN_WORD = 3;

    public function __construct(private readonly RequestSet $requests, private readonly ReviewStore $reviews) {}

    /** The examples kept under $storageDir (the install's request set). */
    public static function in(string $storageDir): self
    {
        return new self(RequestSet::installed(), ReviewData::in($storageDir)->reviews());
    }

    public function for(Dataset $d): array
    {
        $text = RequestSet::plain($d->request !== '' ? $d->request : $d->objective);
        $own = $this->requests->byText($text);
        $entity = is_string($d->sources['entity_type'] ?? null) ? $d->sources['entity_type'] : '';
        $words = self::words($text . ' ' . ($own?->kind ?? $entity));
        if ($words === []) { return []; }
        $reviews = $this->reviews->all();
        $found = [];
        foreach ($this->requests->all() as $r) {
            $review = $reviews[$r->id] ?? null;
            if ($r->heldOut || $review === null || $review->fixed() === [] || $r->id === $own?->id || RequestSet::plain($r->text) === $text) { continue; }
            $theirs = self::words($r->text . ' ' . $r->kind);
            $shared = count(array_intersect_key($words, $theirs));
            if ($shared === 0) { continue; }
            $found[] = ['sim' => $shared / count($words + $theirs), 'at' => $review->at, 'id' => $r->id, 'request' => $r, 'review' => $review];
        }
        usort($found, static fn(array $a, array $b): int => [$b['sim'], $b['at'], $a['id']] <=> [$a['sim'], $a['at'], $b['id']]);
        return array_map(static fn(array $f): array => [
            'request' => $f['request']->text,
            'fixes' => array_map(static fn(string $part): array => ['part' => ReviewParts::label($part),
                'proposed' => $f['review']->proposed($part), 'take' => $f['review']->take($part)], $f['review']->fixed()),
        ], array_slice($found, 0, self::MAX));
    }

    /** @return array<string, true> the distinct words of $s, lowercased */
    private static function words(string $s): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s)) ?: [] as $w) {
            if (mb_strlen($w) >= self::MIN_WORD) { $out[$w] = true; }
        }
        return $out;
    }
}
