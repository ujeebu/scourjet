<?php
namespace Taphra\Ai\Builder;

/**
 * Value object representing the AI-generated build plan.
 *
 * Produced by AppBuilder::plan() via StructuredOutput before any files
 * are written. Shown to the user for confirmation before execution begins.
 */
readonly class BuildPlan
{
    public function __construct(
        public string $summary,
        public array  $files,
        public array  $routes,
        public array  $commandsAfter,
        public array  $outOfScope
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            summary:       $data['summary']        ?? '',
            files:         $data['files']          ?? [],
            routes:        $data['routes']         ?? [],
            commandsAfter: $data['commands_after'] ?? [],
            outOfScope:    $data['out_of_scope']   ?? []
        );
    }
}
