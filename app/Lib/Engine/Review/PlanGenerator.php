<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * Plans the review set within a spend cap (bin/plan-review.php). generate plans the requests with no plan yet; replan plans
 * again the held-out requests whose plan was reviewed, keeping the earlier plan, its review and score as "before" (history).
 *
 * The cap holds across runs: before each plan, the total spent so far (the ledger) plus that plan's expected cost (the
 * measured average of every attempt so far, else the configured starting estimate) must stay within it, else the run stops
 * and says what it planned. Requests go in a fair-sample order (PlanOrder), so a run the cap stopped is still a fair sample.
 * One run at a time: a run holds a lock while it spends.
 */
final class PlanGenerator
{
    public const GENERATE = 'generate';
    public const REPLAN = 'replan';

    /** @param ?\Closure(): int $now the time, in seconds */
    public function __construct(
        private readonly RequestSet $requests,
        private readonly ReviewData $data,
        private readonly PlanOrder $order,
        private readonly float $startEstimateUsd,
        private readonly ?\Closure $now = null,
    ) {}

    /**
     * The requests generate plans, in their order: those with no plan, and with $retryFailed those whose planning failed.
     *
     * @param list<string> $ids only these (none: all)
     * @return list<ReviewRequest>
     */
    public function toGenerate(array $ids = [], bool $retryFailed = false): array
    {
        $all = $this->requests->all();
        $pending = [];
        $done = [];
        foreach ($all as $r) {
            $p = $this->data->plans()->get($r->id);
            if (PlanStore::planned($p)) { $done[] = $r; continue; }
            if (($p !== null && !$retryFailed) || ($ids !== [] && !in_array($r->id, $ids, true))) { continue; }
            $pending[] = $r;
        }
        return $this->order->order($all, $pending, $done);
    }

    /**
     * The held-out requests replan plans again, in their order: those whose current plan was reviewed.
     *
     * @param list<string> $ids only these (none: all)
     * @return list<ReviewRequest>
     */
    public function toReplan(array $ids = []): array
    {
        $pending = [];
        foreach ($this->requests->all() as $r) {
            if (!$r->heldOut || ($ids !== [] && !in_array($r->id, $ids, true))) { continue; }
            if ($this->reviewedPlan($r->id) !== null) { $pending[] = $r; }
        }
        return $this->order->order($this->requests->all(), $pending);
    }

    /** What the next plan is expected to cost: the measured average so far, else the starting estimate. */
    public function expectedUsd(): float
    {
        return $this->data->spend()->average() ?? $this->startEstimateUsd;
    }

    /**
     * Plans $queue in its order until it is done or the next plan could take the total spend past $capUsd.
     *
     * @param list<ReviewRequest> $queue
     * @param string $kind self::GENERATE or self::REPLAN (said in the ledger)
     * @param ?\Closure(ReviewRequest, PlanAttempt): void $told after each attempt
     */
    public function run(array $queue, PlanPipeline $pipeline, float $capUsd, string $kind, ?\Closure $told = null): GenerationReport
    {
        $lock = $this->lock();
        try {
            $spend = $this->data->spend();
            $spend->keepTo($capUsd);
            $planned = 0;
            $failed = 0;
            $spent = 0.0;
            $left = 0;
            foreach ($queue as $i => $r) {
                if ($spend->total() + $this->expectedUsd() > $capUsd + 1e-9) {
                    $left = count($queue) - $i;
                    break;
                }
                $attempt = $pipeline->plan($r);
                // Its dollars first: a plan that cost money is counted even when saving it fails.
                $spend->add($r->id, $attempt->usd, $attempt->ok, $kind, $this->at());
                $this->data->plans()->put($r->id, $this->record($r, $attempt));
                $spent += $attempt->usd;
                $attempt->ok ? $planned++ : $failed++;
                if ($told !== null) { $told($r, $attempt); }
            }
            return new GenerationReport($planned, $failed, $left, round($spent, 6), $spend->total(), $capUsd, $left > 0, $this->expectedUsd());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The saved record of an attempt: the next version of the request's plan. A reviewed plan it replaces goes into the
     * history with its review and score; a failed one leaves nothing there.
     *
     * @return array<string, mixed>
     */
    private function record(ReviewRequest $r, PlanAttempt $a): array
    {
        $old = $this->data->plans()->get($r->id);
        $history = array_values(array_filter((array) ($old['history'] ?? []), 'is_array'));
        $review = $this->reviewedPlan($r->id) !== null ? $this->data->reviews()->get($r->id) : null;
        if ($old !== null && $review !== null) {
            unset($old['history']);
            $history[] = ['plan' => $old, 'review' => $review->toArray(), 'score' => $review->score()];
        }
        return [
            'id' => $r->id,
            'version' => PlanStore::version($old) + 1,
            'status' => $a->ok ? PlanStore::PLANNED : PlanStore::FAILED,
            'request' => $r->text,
            'structure' => $a->structure,
            'plan' => $a->plan,
            'model' => $a->model,
            'usd' => round($a->usd, 6),
            'seconds' => $a->seconds,
            'at' => $this->at(),
            'history' => $history,
        ] + ($a->ok ? [] : ['error' => $a->error]);
    }

    /** The request's current plan when it is planned and reviewed (its review judged this version). @return ?array<string, mixed> */
    private function reviewedPlan(string $id): ?array
    {
        $p = $this->data->plans()->get($id);
        $review = $this->data->reviews()->get($id);
        return PlanStore::planned($p) && $review !== null && $review->planVersion === PlanStore::version($p) ? $p : null;
    }

    /** @return resource */
    private function lock()
    {
        $file = $this->data->lockFile();
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0777, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException('cannot make the plan-review folder');
        }
        $h = fopen($file, 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('another plan-review run is spending now: wait for it to end');
        }
        return $h;
    }

    private function at(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->now !== null ? ($this->now)() : \App\Lib\Clock::now());
    }
}
