<?php
namespace App\Lib\Harvester\Service\Engine;

use App\Lib\Harvester\Domain\RunStage;

final class ActivityBridge
{
    private float $lastTotal = 0.0;

    public function __construct(
        private readonly mixed $onEvent,
    ) {}

    public function handle(array $activity): void
    {
        $text = (string) ($activity['activity'] ?? '');
        // An explicit stage/type (e.g. a provider 'error' event) wins over text inference.
        $stage = RunStage::tryFrom((string) ($activity['stage'] ?? '')) ?? $this->deriveStage($text);
        $type = (string) ($activity['type'] ?? 'progress');
        if ($type === '') { $type = 'progress'; }
        // A step that started (StepStarted) says only what the pass is doing: no credits, no metrics; what was spent before
        // it is the next line's.
        if ($type === \App\Lib\Harvester\Campaign\StepStarted::TYPE) {
            ($this->onEvent)($stage, $type, $text, 0.0, []);
            return;
        }

        $creditsTotal = (float) ($activity['credits_total'] ?? 0);
        $delta = max(0.0, $creditsTotal - $this->lastTotal);
        $this->lastTotal = $creditsTotal;

        $metrics = [
            'iteration'    => $activity['iteration'] ?? null,
            'rows'         => $activity['rows'] ?? null,
            'credits_total'=> $creditsTotal,
            'by_step'      => $activity['credits_by_step'] ?? [],
            'coverage'     => $activity['coverage'] ?? [],
        ];

        // The reading AI's spend so far this pass (USD), once there is any: the workbook shows the spend live.
        if ((float) ($activity['llm_usd'] ?? 0) > 0) {
            $metrics['llm_usd'] = round((float) $activity['llm_usd'], 6);
        }

        ($this->onEvent)($stage, $type, $text, $delta, $metrics);
    }

    private function deriveStage(string $text): RunStage
    {
        $lower = strtolower($text);
        if (str_contains($lower, 'discover')) {
            return RunStage::Discover;
        }
        if (str_contains($lower, 'search')) {
            return RunStage::Search;
        }
        if (str_contains($lower, 'enrich') || str_contains($lower, 'extract')) {
            return RunStage::Extract;
        }
        if (str_contains($lower, 'scor') || str_contains($lower, 'gate') || str_contains($lower, 'judg')) {
            return RunStage::Score;
        }
        if (str_contains($lower, 'evaluat')) {
            return RunStage::Learn;
        }
        if (str_contains($lower, 'monitor')) {
            return RunStage::Learn;
        }
        return RunStage::Discover;
    }
}
