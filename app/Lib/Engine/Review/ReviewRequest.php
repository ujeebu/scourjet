<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * One request of the plan review's set (app/Config/engine/plan-review/requests.json), as a person typed it, with what the
 * set says of it: its language, difficulty and kind (a short label, data only), whether it is held out (never an example
 * for the planner, only a measure of it) and whether its entity type is an unusual one.
 */
final class ReviewRequest
{
    /** An id is a slug: it names the request's files and its address. */
    public const ID = '/^[a-z0-9][a-z0-9-]{0,63}$/';

    public function __construct(
        public readonly string $id,
        public readonly string $language,
        public readonly string $text,
        public readonly string $difficulty,
        public readonly string $kind,
        public readonly bool $heldOut,
        public readonly bool $unusual,
    ) {}

    /** @param array<string, mixed> $a one entry of the data file */
    public static function fromArray(array $a): self
    {
        $id = is_string($a['id'] ?? null) ? $a['id'] : '';
        if (preg_match(self::ID, $id) !== 1) {
            throw new \InvalidArgumentException('a plan-review request needs a slug id, got "' . $id . '"');
        }
        foreach (['language', 'text', 'difficulty', 'kind'] as $k) {
            if (!is_string($a[$k] ?? null) || trim($a[$k]) === '') {
                throw new \InvalidArgumentException("plan-review request $id has no $k");
            }
        }
        foreach (['held_out', 'unusual'] as $k) {
            if (!is_bool($a[$k] ?? null)) {
                throw new \InvalidArgumentException("plan-review request $id needs $k as true or false");
            }
        }
        return new self($id, strtolower(trim($a['language'])), trim($a['text']), strtolower(trim($a['difficulty'])), trim($a['kind']),
            $a['held_out'], $a['unusual']);
    }

    /** @return array<string, string> what a fair sample of the set balances (PlanOrder), dimension => value */
    public function traits(): array
    {
        return [
            'language' => $this->language,
            'difficulty' => $this->difficulty,
            'unusual' => $this->unusual ? 'yes' : 'no',
            'held_out' => $this->heldOut ? 'yes' : 'no',
        ];
    }
}
