<?php
namespace App\Lib\Harvester;

final class RunSummary
{
    /**
     * @param list<array<string,mixed>> $iterations
     * @param array<string,float> $coverage per-field fraction of rows with a value
     */
    /** @param array<string,mixed> $retrospective deterministic run outcome (sources drained, coverage, queries) */
    public function __construct(
        public readonly int $runId,
        public readonly int $totalRows,
        public readonly int $totalCredits,
        public readonly string $stopReason,
        public readonly array $iterations,
        public readonly array $coverage = [],
        public readonly array $retrospective = [],
    ) {}
}
