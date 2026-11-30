<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\SandboxViolation;

/**
 * Reads a file from the project so the agent can inspect existing code
 * before modifying or extending it.
 *
 * Paths must be relative and stay inside the project after symbolic links
 * are followed (see ProjectSandbox). Secrets such as .env files and the
 * .git directory are not readable, because file content is sent to the
 * AI provider.
 */
class ReadFileTool extends AiTool
{
    /** Largest file returned to the model, in bytes. */
    private const MAX_BYTES = 200_000;

    private string         $projectRoot;
    private ProjectSandbox $sandbox;

    /**
     * Read files under $projectRoot only (see ProjectSandbox).
     */
    public function __construct(string $projectRoot)
    {
        $this->sandbox     = new ProjectSandbox($projectRoot);
        $this->projectRoot = $this->sandbox->root();
    }

    /** The tool name the model calls: read_file. */
    public function name(): string        { return 'read_file'; }
    /** What the model is told the tool does. */
    public function description(): string { return 'Read the contents of an existing project file. Path must be relative to the project root.'; }

    /**
     * Takes the relative path of the file.
     */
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

    /**
     * The file as ['path' => ..., 'content' => ...]. A path outside the sandbox or to a secret,
     * a missing file, a directory and a file over 200000 bytes come back as ['error' => ...].
     *
     * @return array<string, mixed>
     */
    public function execute(array $params): mixed
    {
        $path = (string) ($params['path'] ?? '');

        try {
            [$rel, $full] = $this->sandbox->resolveForRead($path);
        } catch (SandboxViolation $e) {
            return ['error' => $e->getMessage()];
        }

        if (!file_exists($full)) {
            return ['error' => "File not found: {$rel}"];
        }
        if (!is_file($full)) {
            return ['error' => "Not a file: {$rel}"];
        }
        if (filesize($full) > self::MAX_BYTES) {
            return ['error' => "File is too large to read ({$rel}, " . filesize($full) . ' bytes).'];
        }

        return ['path' => $rel, 'content' => file_get_contents($full)];
    }
}
