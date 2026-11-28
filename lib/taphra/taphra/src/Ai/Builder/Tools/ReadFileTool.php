<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;

/**
 * Reads a file from the project so the agent can inspect existing code
 * before modifying or extending it.
 */
class ReadFileTool extends AiTool
{
    private string $projectRoot;

    public function __construct(string $projectRoot)
    {
        $this->projectRoot = rtrim(realpath($projectRoot) ?: $projectRoot, '/\\');
    }

    public function name(): string        { return 'read_file'; }
    public function description(): string { return 'Read the contents of an existing project file. Path must be relative to the project root.'; }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => 'Relative path from project root'],
            ],
            'required'   => ['path'],
        ];
    }

    public function execute(array $params): mixed
    {
        $relativePath = ltrim($params['path'], '/\\');
        $fullPath     = $this->projectRoot . DIRECTORY_SEPARATOR . $relativePath;

        // Prevent path traversal
        $real = realpath($fullPath);
        if ($real === false || !str_starts_with($real, $this->projectRoot)) {
            return ['error' => "File not found or outside project: $relativePath"];
        }

        if (!is_file($real)) {
            return ['error' => "Not a file: $relativePath"];
        }

        return ['path' => $relativePath, 'content' => file_get_contents($real)];
    }
}
