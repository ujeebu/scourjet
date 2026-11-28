<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Llm\SpendProbe;
use App\Lib\Harvester\Service\DatasetSynthesizer;
use App\Lib\Harvester\Service\PlanDrafter;
use App\Lib\Harvester\Service\ScopedSynthesizer;

/**
 * A review request planned by the real pipeline, as a new search is: the setup's synthesizer reads it into the search's
 * structure, then engine v2's source plan is drafted on that structure (ReviewDataset, in memory). Its AI is measured as
 * planning measures it (a spend probe over both calls), and a failure is an attempt with its reason and its cost.
 */
final class LivePlanPipeline implements PlanPipeline
{
    /**
     * @param string $model the deciding model's name, for a plan whose body names none
     * @param ?\Closure(): float $clock seconds (App\Lib\Clock::micro by default)
     */
    public function __construct(
        private readonly DatasetSynthesizer $synthesizer,
        private readonly PlanDrafter $drafter,
        private readonly string $model,
        private readonly ?\Closure $clock = null,
    ) {}

    public function plan(ReviewRequest $r): PlanAttempt
    {
        $started = $this->now();
        $synth = $this->synthesizer instanceof ScopedSynthesizer ? $this->synthesizer->forWorkspace(WorkspaceContext::default()->id) : $this->synthesizer;
        $structure = [];
        $body = [];
        $error = '';
        $probe = SpendProbe::start();
        try {
            $structure = $synth->synthesize($r->text, null);
            $body = $this->drafter->draft(ReviewDataset::of($r, $structure));
        } catch (\Throwable $e) {
            $error = mb_substr($e::class . ': ' . trim($e->getMessage()), 0, 300);
        } finally {
            $usd = $probe->stop();
        }
        $model = is_string($body['v2']['model'] ?? null) && $body['v2']['model'] !== '' ? $body['v2']['model'] : $this->model;
        return new PlanAttempt($error === '', $structure, $body, $model, $usd, round(max(0.0, $this->now() - $started), 2), $error);
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : \App\Lib\Clock::micro();
    }
}
