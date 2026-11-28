<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;

/**
 * Lists files in a project directory so the agent can understand the current
 * project structure before generating new code.
 */
class ListFilesTool extends AiTool
{
    private string $projectRoot;

    public function __construct(string $projectRoot)
    {
        $this->projectRoot = rtrim(realpath($projectRoot) ?: $projectRoot, '/\\');
    }

    public function name(): string        { return 'list_files'; }
    public function description(): string { return 'List files in a project directory. Pass an empty string or "." to list the app/ directory tree.'; }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'directory' => ['type' => 'string', 'description' => 'Relative path from project root, e.g. "app/Controllers". Use "app" for the full app tree.'],
            ],
            'required'   => ['directory'],
        ];
    }

    public function execute(array $params): mixed
    {
        $relDir   = ltrim($params['directory'] ?: 'app', '/\\');
        $fullPath = $this->projectRoot . DIRECTORY_SEPARATOR . $relDir;

        $real = realpath($fullPath);
        if ($real === false || !str_starts_with($real, $this->projectRoot)) {
            return ['error' => "Directory not found: $relDir"];
        }

        if (!is_dir($real)) {
            return ['error' => "Not a directory: $relDir"];
        }

        $files = [];
        $iter  = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iter as $file) {
            if ($file->isFile()) {
                $files[] = str_replace($this->projectRoot . DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }

        sort($files);
        return ['directory' => $relDir, 'files' => $files];
    }
}
