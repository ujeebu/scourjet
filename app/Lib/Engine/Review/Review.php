<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The reviewer's verdict on one plan: each part Good or Fix, a fixed part with the reviewer's take and what the plan
 * proposed for it (kept with the review, so the planner's example says what was fixed even after the plan moved on), who
 * reviewed it and when, and the plan version it judged. Its score is the share of parts accepted unchanged.
 */
final class Review
{
    public const GOOD = 'good';
    public const FIX = 'fix';

    /** @param array<string, array{verdict: string, take?: string, proposed?: string}> $parts */
    public function __construct(
        public readonly string $id,
        public readonly int $planVersion,
        public readonly array $parts,
        public readonly string $by,
        public readonly string $at,
    ) {}

    /** The share of the parts accepted unchanged, in percent (0 to 100). */
    public function score(): int
    {
        if ($this->parts === []) { return 0; }
        $good = count(array_filter($this->parts, static fn(array $p): bool => ($p['verdict'] ?? '') === self::GOOD));
        return (int) round(100 * $good / count($this->parts));
    }

    /** @return list<string> the parts the reviewer fixed, in the page's order */
    public function fixed(): array
    {
        return array_values(array_filter(array_keys($this->parts), fn(string $p): bool => $this->verdict($p) === self::FIX));
    }

    public function verdict(string $part): ?string
    {
        $v = $this->parts[$part]['verdict'] ?? null;
        return in_array($v, [self::GOOD, self::FIX], true) ? $v : null;
    }

    public function take(string $part): string
    {
        return (string) ($this->parts[$part]['take'] ?? '');
    }

    public function proposed(string $part): string
    {
        return (string) ($this->parts[$part]['proposed'] ?? '');
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): ?self
    {
        if (!is_string($a['id'] ?? null) || !is_array($a['parts'] ?? null)) { return null; }
        $parts = [];
        foreach ($a['parts'] as $k => $p) {
            if (!is_array($p) || !in_array($p['verdict'] ?? null, [self::GOOD, self::FIX], true)) { continue; }
            $parts[(string) $k] = array_filter(['verdict' => (string) $p['verdict'], 'take' => is_string($p['take'] ?? null) ? $p['take'] : '',
                'proposed' => is_string($p['proposed'] ?? null) ? $p['proposed'] : ''], static fn(string $v): bool => $v !== '');
        }
        return new self($a['id'], (int) ($a['plan_version'] ?? 0), $parts, (string) ($a['by'] ?? ''), (string) ($a['at'] ?? ''));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'plan_version' => $this->planVersion, 'parts' => $this->parts, 'score' => $this->score(),
            'by' => $this->by, 'at' => $this->at];
    }
}
