<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/** What one generator run did: how many it planned and failed, what it spent, and whether the cap stopped it. */
final class GenerationReport
{
    public function __construct(
        public readonly int $planned,
        public readonly int $failed,
        public readonly int $left,
        public readonly float $spentUsd,
        public readonly float $totalUsd,
        public readonly float $capUsd,
        public readonly bool $stoppedByCap,
        public readonly float $nextExpectedUsd,
    ) {}

    public function summary(): string
    {
        $s = sprintf('Planned %d, failed %d, for $%.2f (all runs: $%.2f of the $%.2f cap).', $this->planned, $this->failed,
            $this->spentUsd, $this->totalUsd, $this->capUsd);
        if ($this->stoppedByCap) {
            $s .= sprintf(' Stopped by the cap: %d not planned (the next would cost about $%.2f).', $this->left, $this->nextExpectedUsd);
        }
        return $s;
    }
}
