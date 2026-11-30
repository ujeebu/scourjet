<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\SandboxViolation;
use Taphra\Ai\Builder\TextDiff;

/**
 * Patches an existing file with a targeted search-and-replace.
 *
 * Safer than rewriting the whole file when only a small change is needed
 * (e.g. adding a route to routes.yml, adding a method to a controller).
 *
 * The same containment rules as create_file apply (see ProjectSandbox).
 * Every patch is shown to $confirmFn first and only happens when it
 * returns true; without a $confirmFn nothing is patched.
 *
 * The original content is captured before patching so BuildReceipt can
 * restore it on rollback.
 *
 * Inputs:
 *   path    relative path from project root (must be under app/)
 *   search  exact string to find, matching one place only (use read_file first if unsure)
 *   replace replacement string
 */
class UpdateFileTool extends AiTool
{
    private string         $projectRoot;
    private ProjectSandbox $sandbox;
    /** @var callable|null */
    private $confirmFn;
    private ?BuildReceipt  $receipt = null;

    /** @var array<array{path:string, original:string}> */
    private array $patched = [];

    /**
     * @param callable|null $confirmFn  fn(string $message): bool, asked before every patch.
     *                                  Null denies every patch; pass fn() => true to allow all.
     */
    public function __construct(string $projectRoot, ?callable $confirmFn = null)
    {
        $this->sandbox     = new ProjectSandbox($projectRoot);
        $this->projectRoot = $this->sandbox->root();
        $this->confirmFn   = $confirmFn;
    }

    /** Record every change in this receipt before it happens. */
    public function trackWith(?BuildReceipt $receipt): void
    {
        $this->receipt = $receipt;
    }

    /** The tool name the model calls: update_file. */
    public function name(): string        { return 'update_file'; }
    /**
     * What the model is told the tool does and when to use it instead of create_file.
     */
    public function description(): string
    {
        return 'Patch an existing file with a targeted search-and-replace. '
             . 'Use this instead of create_file when modifying existing files (e.g. adding routes to routes.yml). '
             . 'Use read_file first to get the exact content to search for. The user approves each patch.';
    }

    /**
     * Takes the relative path, the exact text to find and its replacement.
     */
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

    /**
     * Replace the search text once the user approves the diff. A path outside the sandbox, a
     * missing file, a search text that is empty, not found or found more than once, a refused
     * patch and a failed write come back as ['error' => ...]. The content before the first
     * patch of each path is kept for rollback.
     *
     * @return array<string, mixed>
     */
    public function execute(array $params): mixed
    {
        try {
            [$rel, $full] = $this->sandbox->resolveForWrite((string) ($params['path'] ?? ''));
        } catch (SandboxViolation $e) {
            return ['error' => $e->getMessage()];
        }

        if (!is_file($full)) {
            return ['error' => "File not found: {$rel}. Use create_file to create new files."];
        }

        $search  = (string) ($params['search'] ?? '');
        $replace = (string) ($params['replace'] ?? '');
        $current = (string) file_get_contents($full);

        if ($search === '' || !str_contains($current, $search)) {
            return [
                'error' => "Search string not found in {$rel}. "
                         . 'Use read_file first to confirm the exact content.',
            ];
        }

        // The search text must match one place only, or the patch could land in the wrong one.
        $pos = strpos($current, $search);
        if (strpos($current, $search, $pos + 1) !== false) {
            return [
                'error' => "Search string matches more than once in {$rel}. "
                         . 'Include more of the surrounding lines so it matches exactly one place.',
            ];
        }
        $newContent = substr_replace($current, $replace, $pos, strlen($search));

        // Show every changed line of the file as it will be after the patch.
        $message = "Patch {$rel}" . (CreateFileTool::controlNote($replace) !== '' ? ' (' . ltrim(CreateFileTool::controlNote($replace), '; ') . ')' : '') . "\n"
                 . implode("\n", TextDiff::unified($current, $newContent));

        if ($this->confirmFn === null || !($this->confirmFn)($message)) {
            return ['error' => "Patch was not approved by the user: {$rel}"];
        }

        // Capture original before patching (for rollback)
        if (!in_array($rel, array_column($this->patched, 'path'), true)) {
            $this->patched[] = ['path' => $rel, 'original' => $current];
        }
        $this->receipt?->recordBeforeWrite($rel, $full, 'update_file');

        if (file_put_contents($full, $newContent) === false) {
            return ['error' => "Could not write {$rel}"];
        }
        $this->receipt?->recordWritten($rel, $full);

        return ['ok' => true, 'path' => $rel];
    }

    /**
     * @return array<array{path:string, original:string}>
     */
    public function patchedFiles(): array
    {
        return $this->patched;
    }
}
