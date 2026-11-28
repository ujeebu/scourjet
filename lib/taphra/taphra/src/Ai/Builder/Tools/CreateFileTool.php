<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;

/**
 * Writes a file to the project. Paths must be relative to the project root
 * and within the app/ directory. Parent directories are created automatically.
 *
 * If the target file already exists and a $confirmFn is provided, the user
 * is asked to confirm the overwrite. Without a $confirmFn the overwrite is
 * denied automatically (safe default).
 */
class CreateFileTool extends AiTool
{
    private string $projectRoot;
    /** @var callable|null */
    private $confirmFn;
    /** @var string[] */
    private array $created = [];
    /** @var array<array{path:string, backup:string}> */
    private array $overwritten = [];

    public function __construct(string $projectRoot, ?callable $confirmFn = null)
    {
        $this->projectRoot = rtrim(realpath($projectRoot) ?: $projectRoot, '/\\');
        $this->confirmFn   = $confirmFn;
    }

    public function name(): string        { return 'create_file'; }
    public function description(): string { return 'Write a file to the project. Path must be relative to the project root (e.g. "app/Controllers/PostController.class.php").'; }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'path'    => ['type' => 'string', 'description' => 'Relative path from project root, e.g. app/Controllers/PostController.class.php'],
                'content' => ['type' => 'string', 'description' => 'Full file content'],
            ],
            'required'   => ['path', 'content'],
        ];
    }

    public function execute(array $params): mixed
    {
        $relativePath = ltrim($params['path'], '/\\');

        // Security: must stay within project root and under app/
        if (!str_starts_with($relativePath, 'app/') && !str_starts_with($relativePath, 'app\\')) {
            return ['error' => "Files must be written under app/. Got: $relativePath"];
        }

        $fullPath = $this->projectRoot . DIRECTORY_SEPARATOR . $relativePath;

        // Prevent path traversal
        $realDir = realpath(dirname($fullPath)) ?: dirname($fullPath);
        if (!str_starts_with($realDir, $this->projectRoot)) {
            return ['error' => 'Path traversal detected.'];
        }

        // Confirm overwrite if file already exists; capture backup for rollback
        if (file_exists($fullPath)) {
            if ($this->confirmFn === null) {
                return ['error' => "File already exists and overwrite was denied: $relativePath"];
            }
            if (!($this->confirmFn)("Overwrite existing file: $relativePath")) {
                return ['error' => "Overwrite denied by user: $relativePath"];
            }
            $this->overwritten[] = ['path' => $relativePath, 'backup' => file_get_contents($fullPath)];
        }

        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($fullPath, $params['content']);
        $this->created[] = $relativePath;

        return ['ok' => true, 'path' => $relativePath];
    }

    /** @return string[] */
    public function createdFiles(): array
    {
        return $this->created;
    }

    /** @return array<array{path:string, backup:string}> */
    public function overwrittenFiles(): array
    {
        return $this->overwritten;
    }
}
