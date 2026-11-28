<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The review list's figures: every request with its state (not planned, failed, to review, reviewed), the filters, the
 * counts per state, the average score of the learning set and of the held-out set apart, and the spend against its cap.
 * A plan is reviewed only when its review judged that version: a request planned again is to review again.
 */
final class ReviewBoard
{
    public const TO_REVIEW = 'to_review';
    public const FAILED = 'failed';
    public const NOT_PLANNED = 'not_planned';
    public const REVIEWED = 'reviewed';

    /** state => its name on the page, in the list's order (what needs review first) */
    public const STATUSES = [self::TO_REVIEW => 'To review', self::FAILED => 'Failed', self::NOT_PLANNED => 'Not planned', self::REVIEWED => 'Reviewed'];

    public const LEARNING = 'learning';
    public const HELD_OUT = 'held_out';

    /** @var ?list<BoardEntry> */
    private ?array $entries = null;

    public function __construct(
        private readonly RequestSet $requests,
        private readonly ReviewData $data,
        private readonly float $defaultCapUsd,
    ) {}

    /** @return list<BoardEntry> in the set's order */
    public function entries(): array
    {
        if ($this->entries === null) {
            $plans = $this->data->plans()->all();
            $reviews = $this->data->reviews()->all();
            $this->entries = array_map(static function (ReviewRequest $r) use ($plans, $reviews): BoardEntry {
                $plan = isset($plans[$r->id]) ? new PlanReading($plans[$r->id]) : null;
                $review = $reviews[$r->id] ?? null;
                $current = $plan !== null && $plan->planned() && $review !== null && $review->planVersion === $plan->version();
                $status = match (true) {
                    $plan === null => self::NOT_PLANNED,
                    !$plan->planned() => self::FAILED,
                    $current => self::REVIEWED,
                    default => self::TO_REVIEW,
                };
                return new BoardEntry($r, $status, $plan, $current ? $review : null);
            }, $this->requests->all());
        }
        return $this->entries;
    }

    public function entry(string $id): ?BoardEntry
    {
        foreach ($this->entries() as $e) {
            if ($e->request->id === $id) { return $e; }
        }
        return null;
    }

    /**
     * The filters a query asks for, each kept only when it is one of its known values.
     *
     * @param array<string, mixed> $query
     * @return array{q: string, language: string, difficulty: string, kind: string, status: string, set: string}
     */
    public function filters(array $query): array
    {
        $opt = $this->options();
        $one = static fn(string $k, array $allowed): string => is_string($query[$k] ?? null) && in_array($query[$k], $allowed, true) ? $query[$k] : '';
        return [
            'q' => is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 200) : '',
            'language' => $one('language', $opt['language']),
            'difficulty' => $one('difficulty', $opt['difficulty']),
            'kind' => $one('kind', $opt['kind']),
            'status' => $one('status', array_keys(self::STATUSES)),
            'set' => $one('set', [self::LEARNING, self::HELD_OUT]),
        ];
    }

    /**
     * The entries the filters keep, what needs review first (STATUSES' order), then the set's order.
     *
     * @param array{q?: string, language?: string, difficulty?: string, kind?: string, status?: string, set?: string} $f
     * @return list<BoardEntry>
     */
    public function filtered(array $f): array
    {
        $q = mb_strtolower(trim((string) ($f['q'] ?? '')));
        $kept = array_filter($this->entries(), static function (BoardEntry $e) use ($f, $q): bool {
            $r = $e->request;
            return ($q === '' || str_contains(mb_strtolower($r->text . ' ' . $r->id . ' ' . $r->kind), $q))
                && (($f['language'] ?? '') === '' || $r->language === $f['language'])
                && (($f['difficulty'] ?? '') === '' || $r->difficulty === $f['difficulty'])
                && (($f['kind'] ?? '') === '' || $r->kind === $f['kind'])
                && (($f['status'] ?? '') === '' || $e->status === $f['status'])
                && (($f['set'] ?? '') === '' || $r->heldOut === ($f['set'] === self::HELD_OUT));
        });
        $rank = array_flip(array_keys(self::STATUSES));
        $at = array_flip(array_map(static fn(BoardEntry $e): string => $e->request->id, $this->entries()));
        usort($kept, static fn(BoardEntry $a, BoardEntry $b): int => [$rank[$a->status], $at[$a->request->id]] <=> [$rank[$b->status], $at[$b->request->id]]);
        return $kept;
    }

    /** @return array<string, int> each state's count, and 'all' */
    public function counts(): array
    {
        $out = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($this->entries() as $e) { $out[$e->status]++; }
        return ['all' => count($this->entries())] + $out;
    }

    /**
     * The average score of the reviewed plans, the learning set and the held-out set apart (a held-out one measures the
     * planner, never teaches it).
     *
     * @return array{learning: ?float, learning_n: int, held_out: ?float, held_out_n: int}
     */
    public function averages(): array
    {
        $scores = [self::LEARNING => [], self::HELD_OUT => []];
        foreach ($this->entries() as $e) {
            if (($s = $e->score()) !== null) { $scores[$e->request->heldOut ? self::HELD_OUT : self::LEARNING][] = $s; }
        }
        $avg = static fn(array $xs): ?float => $xs === [] ? null : round(array_sum($xs) / count($xs), 1);
        return ['learning' => $avg($scores[self::LEARNING]), 'learning_n' => count($scores[self::LEARNING]),
            'held_out' => $avg($scores[self::HELD_OUT]), 'held_out_n' => count($scores[self::HELD_OUT])];
    }

    /** @return array{usd: float, cap: float, attempts: int} what planning cost so far, against the last run's cap (else the default) */
    public function spend(): array
    {
        $ledger = $this->data->spend();
        return ['usd' => $ledger->total(), 'cap' => $ledger->cap() ?? $this->defaultCapUsd, 'attempts' => $ledger->attempts()];
    }

    /** The next request to review after $after, in the set's order and round again; null when none is left. */
    public function next(string $after): ?string
    {
        $ids = array_map(static fn(BoardEntry $e): string => $e->request->id, $this->entries());
        $from = array_search($after, $ids, true);
        $n = count($ids);
        for ($i = 1; $i <= $n; $i++) {
            $e = $this->entries()[(($from === false ? -1 : $from) + $i) % $n];
            if ($e->status === self::TO_REVIEW && $e->request->id !== $after) { return $e->request->id; }
        }
        return null;
    }

    /** @return array{language: list<string>, difficulty: list<string>, kind: list<string>} each filter's values, as the set has them */
    public function options(): array
    {
        $col = fn(string $k): array => array_values(array_unique(array_map(static fn(ReviewRequest $r): string => $r->{$k}, $this->requests->all())));
        $kinds = $col('kind');
        sort($kinds);
        return ['language' => $col('language'), 'difficulty' => $col('difficulty'), 'kind' => $kinds];
    }
}
