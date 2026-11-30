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
    /**
     * A plan as the model wrote it; see fromArray().
     *
     * @param array<int, array<string, mixed>> $files         Files to write in order: path, type, description
     * @param array<int, array<string, mixed>> $routes        Routes to add: method, path, description
     * @param array<int, string>               $commandsAfter Commands to run after the files are written
     * @param array<int, string>               $outOfScope    Steps left to the user
     */
    public function __construct(
        public string $summary,
        public array  $files,
        public array  $routes,
        public array  $commandsAfter,
        public array  $outOfScope
    ) {}

    /**
     * The plan from the decoded structured answer (snake_case keys commands_after and
     * out_of_scope). Missing keys become empty.
     */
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
