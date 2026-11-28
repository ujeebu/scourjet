<?php
namespace App\Lib\Harvester\Evaluator;

final class EvaluatorVerdict
{
    /** @param list<string> $nextQueries */
    public function __construct(
        public readonly array $nextQueries,
        public readonly bool $diminishingReturns,
        public readonly string $notes,
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            nextQueries: array_values(array_map('strval', (array) ($a['next_queries'] ?? []))),
            diminishingReturns: (bool) ($a['diminishing_returns'] ?? false),
            notes: (string) ($a['notes'] ?? ''),
        );
    }
}
