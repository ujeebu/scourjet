<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;

/**
 * Patches an existing file with a targeted search-and-replace.
 *
 * Safer than rewriting the whole file when only a small change is needed
 * (e.g. adding a route to routes.yml, adding a method to a controller).
 *
 * The original content is captured before patching so BuildReceipt can
 * restore it on rollback.
 *
 * Inputs:
 *   path    — relative path from project root (must be under app/)
 *   search  — exact string to find (use read_file first if unsure)
 *   replace — replacement string
 */
class UpdateFileTool extends AiTool
{
    private string $projectRoot;

    /** @var array<array{path:string, original:string}> */
    private array $patched = [];

    public function __construct(string $projectRoot)
    {
        $this->projectRoot = rtrim(realpath($projectRoot) ?: $projectRoot, '/\\');
    }

    public function name(): string        { return 'update_file'; }
    public function description(): string
    {
        return 'Patch an existing file with a targeted search-and-replace. '
             . 'Use this instead of create_file when modifying existing files (e.g. adding routes to routes.yml). '
             . 'Use read_file first to get the exact content to search for.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'path'    => ['type' => 'string', 'description' => 'Relative path from project root, e.g. app/Config/routes.yml'],
                'search'  => ['type' => 'string', 'description' => 'Exact string to find in the file. Must be unique within the file.'],
                'replace' => ['type' => 'string', 'description' => 'Replacement string'],
            ],
            'required' => ['path', 'search', 'replace'],
        ];
    }

    public function execute(array $params): mixed
    {
        $relativePath = ltrim($params['path'], '/\\');

        // Security: restrict to app/ and project root only
        if (!str_starts_with($relativePath, 'app/') && !str_starts_with($relativePath, 'app\\')) {
            return ['error' => "Files must be within app/. Got: $relativePath"];
        }

        $fullPath = $this->projectRoot . DIRECTORY_SEPARATOR . $relativePath;

        // Prevent path traversal
        $realDir = realpath(dirname($fullPath)) ?: dirname($fullPath);
        if (!str_starts_with($realDir, $this->projectRoot)) {
            return ['error' => 'Path traversal detected.'];
        }

        if (!file_exists($fullPath)) {
            return ['error' => "File not found: {$relativePath}. Use create_file to create new files."];
        }

        $search  = $params['search'];
        $replace = $params['replace'];
        $current = file_get_contents($fullPath);

        if (!str_contains($current, $search)) {
            return [
                'error' => "Search string not found in {$relativePath}. "
                         . 'Use read_file first to confirm the exact content.',
            ];
        }

        // Capture original before patching (for rollback)
        $alreadyTracked = false;
        foreach ($this->patched as $p) {
            if ($p['path'] === $relativePath) {
                $alreadyTracked = true;
                break;
            }
        }
        if (!$alreadyTracked) {
            $this->patched[] = ['path' => $relativePath, 'original' => $current];
        }

        // Replace only the first occurrence (safer for repeated anchors)
        $pos        = strpos($current, $search);
        $newContent = substr_replace($current, $replace, $pos, strlen($search));

        file_put_contents($fullPath, $newContent);

        return ['ok' => true, 'path' => $relativePath];
    }

    /**
     * @return array<array{path:string, original:string}>
     */
    public function patchedFiles(): array
    {
        return $this->patched;
    }
}
