<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

/**
 * One v2 pass in the planning log (PlanningEvents): its `search` line as it starts, a `decision` line each time the action
 * model picks the next action (every runnable candidate, recorded before the selection with its features and scores then,
 * the one selected with probability 1: the choice is made in code, deterministically), an `action` line each time an action
 * settles a step (written once the next one starts, so the pass's last one carries the stop that ended the pass), a
 * `reconsider` line for each reconsideration, and its `pass_end` with the pass's totals.
 *
 * The numbers add up: the actions' credits, the credits read outside them in the loop (a round's backlog of detail pages,
 * the gap fill after each batch, the search links waited for) and those outside the loop (before it, and its closing fill)
 * are the pass's credits. Raw yield stays apart: new unique rows (each entity once), rows merged into one already kept, rows
 * a step's detail pages filled; no audited correctness here (labels say it, later).
 *
 * Never fails the pass: what it cannot record is counted by the log.
 */
final class PassRecorder
{
    private int $step = 0;
    private int $batch = 0;
    private int $round = 0;
    private ?string $decision = null;
    /** @var ?array<string, mixed> the last action's line, written when the next one starts or the loop ends */
    private ?array $pending = null;
    /** @var array{credits: float, ai_usd: float, new_unique_rows: int, merged_rows: int, filled_rows: int, rows: int, value: float, actions: int} */
    private array $sum = ['credits' => 0.0, 'ai_usd' => 0.0, 'new_unique_rows' => 0, 'merged_rows' => 0, 'filled_rows' => 0, 'rows' => 0, 'value' => 0.0, 'actions' => 0];
    /** @var array{backlog: float, fill: float, links: float, crawl: float} credits read in the loop outside its actions (crawl: a stopped job's last bill, v2_crawl) */
    private array $parts = ['backlog' => 0.0, 'fill' => 0.0, 'links' => 0.0, 'crawl' => 0.0];
    private float $reconsiderUsd = 0.0;
    private float $sampleUsd = 0.0;
    private bool $ended = false;

    public function __construct(
        private readonly PlanningEvents $log,
        private readonly string $datasetId,
        private readonly ?string $searchId,
        private readonly ?string $runId,
    ) {}

    public function log(): PlanningEvents { return $this->log; }

    /** The most candidates a decision line lists (the selected one always among them). */
    public function maxCandidates(): int { return $this->log->fields()->maxCandidates(); }

    /** @param array<string, mixed> $fields PlanningFacts::search */
    public function search(array $fields): void
    {
        $this->write('search', $fields);
    }

    /** A batch of the action loop begins, in round $round. */
    public function batch(int $round): void
    {
        $this->batch++;
        $this->round = $round;
    }

    /**
     * The action model's choice, as ActionModel::lastDecision gives it.
     *
     * @param array{decided_by: string, total: int, pages: int, candidates: list<array<string, mixed>>} $d
     */
    public function decision(array $d): void
    {
        try {
            $this->step++;
            $this->decision = 'd' . $this->step;
            $selected = null;
            foreach ($d['candidates'] as $c) {
                if (!empty($c['selected'])) { $selected = $c['action_id'] ?? null; break; }
            }
            $this->write('decision', ['dataset_id' => $this->datasetId, 'decision_id' => $this->decision, 'step' => $this->step,
                'batch' => $this->batch, 'round' => $this->round, 'decided_by' => $d['decided_by'], 'selected_action_id' => $selected,
                'deterministic' => true, 'pages_allowed' => $d['pages'], 'candidates_total' => $d['total'],
                'candidates_logged' => count($d['candidates']), 'candidates' => $d['candidates']]);
        } catch (\Throwable $e) {
            $this->log->failed($e);
        }
    }

    /**
     * A step of an action settled (ActionLoop): its line is written when the next starts or the loop ends.
     *
     * @param array<string, mixed> $fields
     */
    public function action(array $fields): void
    {
        try {
            $this->flush();
            $this->sum['credits'] += (float) ($fields['credits'] ?? 0.0);
            $this->sum['ai_usd'] += (float) ($fields['ai_usd'] ?? 0.0);
            foreach (['new_unique_rows', 'merged_rows', 'filled_rows', 'rows'] as $k) { $this->sum[$k] += (int) ($fields[$k] ?? 0); }
            $this->sum['value'] += (float) ($fields['value'] ?? 0.0);
            $this->sum['actions']++;
            $this->pending = ['dataset_id' => $this->datasetId, 'decision_id' => $this->decision, 'step' => $this->step, 'batch' => $this->batch,
                'round' => $this->round] + $fields;
        } catch (\Throwable $e) {
            $this->log->failed($e);
        }
    }

    /** Credits the loop read outside its actions: 'backlog', 'fill', 'links' or 'crawl'. */
    public function spent(string $part, float $credits): void
    {
        if (isset($this->parts[$part]) && is_finite($credits)) { $this->parts[$part] += $credits; }
    }

    /**
     * A source's judged sample (Engine\Run\SourceSamples, the parked source_samples): its family, the rows checked, how many
     * were the search's kind, another kind or unsure, what it decided (kept, lowered, left) and its share of the check's cost.
     *
     * @param array<string, mixed> $fields
     */
    public function sample(array $fields): void
    {
        $this->sampleUsd += (float) ($fields['cost_usd'] ?? 0.0);
        $this->write('sample', ['dataset_id' => $this->datasetId, 'step' => $this->step, 'batch' => $this->batch, 'round' => $this->round] + $fields);
    }

    /**
     * A crawl decision (Engine\Run\CrawlAction, the parked v2_crawl): the tool and host, what was decided (start, resume,
     * skip, wait, stop, done, pause) and why, the job's caps, and the estimate it was weighed on (the quote's credits a page,
     * the host's rows a page, the useful rows a credit expected, and the best other action's).
     *
     * @param array<string, mixed> $fields
     */
    public function crawl(array $fields): void
    {
        $this->write('crawl', ['dataset_id' => $this->datasetId, 'step' => $this->step, 'batch' => $this->batch, 'round' => $this->round] + $fields);
    }

    /** @param array<string, mixed> $fields */
    public function reconsider(array $fields): void
    {
        $this->reconsiderUsd += (float) ($fields['cost_usd'] ?? 0.0);
        $this->write('reconsider', ['dataset_id' => $this->datasetId, 'step' => $this->step, 'batch' => $this->batch, 'round' => $this->round] + $fields);
    }

    /** The loop ended (or failed: $reason null): its last action is written, with the stop that ended the pass. */
    public function loopEnded(?string $reason, ?string $rule = null): void
    {
        if ($this->pending !== null && $reason !== null) {
            $this->pending += ['stop_reason' => $reason, 'stop_rule' => $rule, 'ended_pass' => true];
        }
        $this->flush();
    }

    /**
     * The pass ended (EngineRunExecutor): its totals as the pass counted them, and the recorder's own beside them.
     *
     * @param array<string, mixed> $fields credits, ai_usd, rows_kept, stop_reason, stop_rule, rounds, families
     */
    public function passEnd(array $fields): void
    {
        if ($this->ended) { return; }
        $this->ended = true;
        try {
            $this->flush();
            $credits = (float) ($fields['credits'] ?? 0.0);
            $ai = (float) ($fields['ai_usd'] ?? 0.0);
            $inLoop = $this->sum['credits'] + array_sum($this->parts);
            $this->write('pass_end', ['dataset_id' => $this->datasetId] + $fields + [
                'steps' => $this->step,
                'batches' => $this->batch,
                'actions' => $this->sum['actions'],
                'credits_by_part' => ['actions' => round($this->sum['credits'], 4), 'backlog' => round($this->parts['backlog'], 4),
                    'fill' => round($this->parts['fill'], 4), 'links' => round($this->parts['links'], 4)]
                    + ($this->parts['crawl'] > 0.0 ? ['crawl' => round($this->parts['crawl'], 4)] : [])
                    + ['outside_loop' => round(max(0.0, $credits - $inLoop), 4)],
                'ai_by_part' => ['actions' => round($this->sum['ai_usd'], 6), 'reconsider' => round($this->reconsiderUsd, 6)]
                    + ($this->sampleUsd > 0.0 ? ['samples' => round($this->sampleUsd, 6)] : [])
                    + ['other' => round(max(0.0, $ai - $this->sum['ai_usd'] - $this->reconsiderUsd - $this->sampleUsd), 6)],
                'new_unique_rows' => $this->sum['new_unique_rows'],
                'merged_rows' => $this->sum['merged_rows'],
                'filled_rows' => $this->sum['filled_rows'],
                'rows' => $this->sum['rows'],
                'value' => round($this->sum['value'], 4),
                'log_errors' => $this->log->errors(),
                'lines_written' => $this->log->lines() + 1,
            ]);
        } catch (\Throwable $e) {
            $this->log->failed($e);
        }
    }

    private function flush(): void
    {
        if ($this->pending === null) { return; }
        $line = $this->pending;
        $this->pending = null;
        $this->write('action', $line);
    }

    /** @param array<string, mixed> $fields */
    private function write(string $type, array $fields): void
    {
        $this->log->write($type, $fields, $this->searchId, $this->runId);
    }
}
