<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The review form as posted: each part's verdict (Good or Fix) and, for a fix, the reviewer's take; or "All good", which
 * accepts every part. A part left unanswered, or fixed with no take, is an error on that part (the form comes back with
 * what was typed). A take is kept to its first TAKE_MAX characters.
 */
final class ReviewForm
{
    public const TAKE_MAX = 4000;

    /**
     * @param array<string, string> $verdicts part => good|fix
     * @param array<string, string> $takes part => text
     */
    private function __construct(
        public readonly array $verdicts,
        public readonly array $takes,
        public readonly bool $allGood,
        public readonly int $planVersion,
    ) {}

    /** @param array<string, mixed> $post */
    public static function fromPost(array $post): self
    {
        $allGood = isset($post['all_good']);
        $verdicts = [];
        $takes = [];
        foreach (ReviewParts::keys() as $part) {
            $v = $allGood ? Review::GOOD : ($post['verdict'][$part] ?? null);
            if (in_array($v, [Review::GOOD, Review::FIX], true)) { $verdicts[$part] = $v; }
            $t = $post['take'][$part] ?? '';
            $takes[$part] = is_string($t) ? mb_substr(trim(str_replace("\r\n", "\n", $t)), 0, self::TAKE_MAX) : '';
        }
        return new self($verdicts, $takes, $allGood, is_numeric($post['plan_version'] ?? null) ? (int) $post['plan_version'] : 0);
    }

    /** @return array<string, string> part => what is wrong with it, in words */
    public function errors(): array
    {
        $out = [];
        foreach (ReviewParts::keys() as $part) {
            $v = $this->verdicts[$part] ?? null;
            if ($v === null) { $out[$part] = 'Choose Good or Fix.'; }
            elseif ($v === Review::FIX && $this->takes[$part] === '') { $out[$part] = 'Say what it should be.'; }
        }
        return $out;
    }

    /** The review this form makes of $plan (call when errors() is empty): a fixed part keeps what the plan proposed. */
    public function review(string $id, PlanReading $plan, string $by, string $at): Review
    {
        $parts = [];
        foreach (ReviewParts::keys() as $part) {
            $parts[$part] = ($this->verdicts[$part] ?? Review::GOOD) === Review::FIX
                ? ['verdict' => Review::FIX, 'take' => $this->takes[$part], 'proposed' => $plan->proposed($part)]
                : ['verdict' => Review::GOOD];
        }
        return new Review($id, $plan->version(), $parts, $by, $at);
    }
}
