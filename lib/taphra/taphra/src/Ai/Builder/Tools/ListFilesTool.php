<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\SandboxViolation;

/**
 * Lists files in a project directory so the agent can understand the current
 * project structure before generating new code.
 *
 * The directory must be inside the project after symbolic links are
 * followed (see ProjectSandbox). Symbolic links are listed by name but
 * never followed into, and .git, .env files and vendor/ are skipped.
 */
class ListFilesTool extends AiTool
{
    /** Most entries returned in one listing. */
    private const MAX_ENTRIES = 2000;

    private const SKIP_DIRS = ['.git', 'vendor', 'node_modules'];

    private string         $projectRoot;
    private ProjectSandbox $sandbox;

    /**
     * List directories under $projectRoot only (see ProjectSandbox).
     */
    public function __construct(string $projectRoot)
    {
        $this->sandbox     = new ProjectSandbox($projectRoot);
        $this->projectRoot = $this->sandbox->root();
    }

    /** The tool name the model calls: list_files. */
    public function name(): string        { return 'list_files'; }
    /** What the model is told the tool does. */
    public function description(): string { return 'List files in a project directory. Pass an empty string or "app" to list the app/ directory tree.'; }

    /**
     * Takes the relative directory; empty means app/.
     */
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

    /**
     * The files under the directory, recursively, as sorted project-relative paths:
     * ['directory' => ..., 'files' => [...]], plus 'truncated' => true after 2000 entries.
     * Secrets, .git, vendor/ and node_modules/ are left out. Problems come back as
     * ['error' => ...].
     *
     * @return array<string, mixed>
     */
    public function execute(array $params): mixed
    {
        $dir = trim((string) ($params['directory'] ?? ''));
        if ($dir === '' || $dir === '.') {
            $dir = 'app';
        }

        try {
            [$rel, $full] = $this->sandbox->resolveForRead($dir);
        } catch (SandboxViolation $e) {
            return ['error' => $e->getMessage()];
        }

        if (!file_exists($full)) {
            return ['error' => "Directory not found: {$rel}"];
        }
        if (!is_dir($full)) {
            return ['error' => "Not a directory: {$rel}"];
        }

        $prefix = $rel === '' ? '' : $rel . '/';
        $files  = [];
        $more   = false;

        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $f): bool {
                $name = $f->getFilename();
                if ($f->isDir() && !$f->isLink() && in_array(ProjectSandbox::canonical($name), self::SKIP_DIRS, true)) {
                    return false;
                }
                return !ProjectSandbox::isSecretName($name);
            }
        );
        $iter = new \RecursiveIteratorIterator($filter);

        foreach ($iter as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isLink() || $file->isFile()) {
                if (count($files) >= self::MAX_ENTRIES) {
                    $more = true;
                    break;
                }
                $sub     = substr($file->getPathname(), strlen($full) + 1);
                $files[] = $prefix . str_replace(DIRECTORY_SEPARATOR, '/', $sub);
            }
        }

        sort($files);
        $result = ['directory' => $rel === '' ? '.' : $rel, 'files' => $files];
        if ($more) {
            $result['truncated'] = true;
        }
        return $result;
    }
}
