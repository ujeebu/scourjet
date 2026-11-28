<?php
namespace App\Lib\Harvester\Exploration;

/**
 * Durable, per-job, machine-learned memory of WHERE we've looked — distinct from the
 * human job config (which says WHAT to harvest) and the human SteeringProfile (row taste).
 * Updated from each run's retrospective; read by the next run's Planner/Evaluator.
 */
final class ExplorationProfile
{
    /**
     * @param list<string> $exhaustedSources domains already drained — deprioritize next run
     * @param list<string> $untappedAvenues concrete new directions to try next run
     * @param list<string> $avoidQueries query patterns already drained
     */
    public function __construct(
        public readonly array $exhaustedSources = [],
        public readonly array $untappedAvenues = [],
        public readonly string $coverageNotes = '',
        public readonly array $avoidQueries = [],
    ) {}

    public static function empty(): self { return new self(); }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $list = static fn($v) => array_values(array_map('strval', (array) ($v ?? [])));
        return new self(
            exhaustedSources: $list($a['exhausted_sources'] ?? []),
            untappedAvenues: $list($a['untapped_avenues'] ?? []),
            coverageNotes: (string) ($a['coverage_notes'] ?? ''),
            avoidQueries: $list($a['avoid_queries'] ?? []),
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'exhausted_sources' => $this->exhaustedSources,
            'untapped_avenues' => $this->untappedAvenues,
            'coverage_notes' => $this->coverageNotes,
            'avoid_queries' => $this->avoidQueries,
        ];
    }

    public function hasContent(): bool
    {
        return $this->exhaustedSources !== [] || $this->untappedAvenues !== []
            || $this->coverageNotes !== '' || $this->avoidQueries !== [];
    }
}
