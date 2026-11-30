<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\SandboxViolation;
use Taphra\Ai\Builder\TerminalText;
use Taphra\Ai\Builder\TextDiff;

/**
 * Writes a file to the project for the AI builder.
 *
 * Paths must be relative to the project root and stay under app/; see
 * ProjectSandbox for the full containment rules (no absolute paths, no
 * ".." above the root, no symbolic links leading out). Parent directories
 * are created as needed.
 *
 * Every write, new file or overwrite, is shown to $confirmFn first and only
 * happens when it returns true. Without a $confirmFn nothing is written
 * (safe default); pass fn() => true to approve every write.
 *
 * When a BuildReceipt is attached, the file's previous state is recorded
 * before the write, so the change can be rolled back.
 */
class CreateFileTool extends AiTool
{
    private string         $projectRoot;
    private ProjectSandbox $sandbox;
    /** @var callable|null */
    private $confirmFn;
    private ?BuildReceipt  $receipt = null;

    /** @var string[]  Files that did not exist before this tool wrote them. */
    private array $created = [];

    /** @var array<array{path:string, backup:string}>  Existing files replaced, with their original content. */
    private array $overwritten = [];

    /** @var string[]  Every path written, in order, without duplicates. */
    private array $written = [];

    /**
     * Write under $projectRoot (see ProjectSandbox), asking $confirmFn before every write:
     * fn(string $message): bool gets the prompt text and returns true to approve. Without a
     * $confirmFn every write is refused.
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

    /** The tool name the model calls: create_file. */
    public function name(): string        { return 'create_file'; }
    /** What the model is told the tool does. */
    public function description(): string { return 'Write a file to the project. Path must be relative to the project root and under app/ (e.g. "app/Controllers/PostController.class.php"). The user approves each write.'; }

    /**
     * Takes the relative path and the full content of the file.
     */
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

    /**
     * Write the file once the user approves it. A file that already holds this content is left
     * alone and reported as unchanged. Problems come back to the model as ['error' => ...]
     * instead of exceptions: a path outside the sandbox, a refused write, a directory or file
     * that cannot be written. The state of each path before its first write is kept for rollback.
     *
     * @return array<string, mixed>
     */
    public function execute(array $params): mixed
    {
        $path    = (string) ($params['path'] ?? '');
        $content = (string) ($params['content'] ?? '');

        try {
            [$rel, $full] = $this->sandbox->resolveForWrite($path);
        } catch (SandboxViolation $e) {
            return ['error' => $e->getMessage()];
        }

        $exists = is_file($full);

        if ($exists && file_get_contents($full) === $content) {
            return ['ok' => true, 'path' => $rel, 'unchanged' => true];
        }

        $message = $exists
            ? $this->overwriteMessage($rel, (string) file_get_contents($full), $content)
            : $this->createMessage($rel, $content);

        if ($this->confirmFn === null || !($this->confirmFn)($message)) {
            return ['error' => ($exists ? 'Overwrite' : 'Write') . " was not approved by the user: {$rel}"];
        }

        // Record the previous state before touching the file.
        if ($exists && !in_array($rel, $this->created, true)) {
            $seen = array_column($this->overwritten, 'path');
            if (!in_array($rel, $seen, true)) {
                $this->overwritten[] = ['path' => $rel, 'backup' => (string) file_get_contents($full)];
            }
        } elseif (!$exists && !in_array($rel, array_column($this->overwritten, 'path'), true)) {
            $this->created[] = $rel;
        }
        $this->receipt?->recordBeforeWrite($rel, $full, 'create_file');

        $dir = dirname($full);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['error' => "Could not create directory for {$rel}"];
        }

        if (file_put_contents($full, $content) === false) {
            return ['error' => "Could not write {$rel}"];
        }

        if (!in_array($rel, $this->written, true)) {
            $this->written[] = $rel;
        }
        $this->receipt?->recordWritten($rel, $full);

        return ['ok' => true, 'path' => $rel, 'overwritten' => $exists];
    }

    /** @return string[]  Files this tool created (they did not exist before). */
    public function createdFiles(): array
    {
        return $this->created;
    }

    /** @return array<array{path:string, backup:string}> */
    public function overwrittenFiles(): array
    {
        return $this->overwritten;
    }

    /** @return string[]  Every file this tool wrote, new or overwritten. */
    public function writtenFiles(): array
    {
        return $this->written;
    }

    /** The whole new file, every line shown. */
    private function createMessage(string $rel, string $content): string
    {
        return "Create {$rel} (" . self::countLines($content) . ' lines, ' . strlen($content) . ' bytes'
             . self::controlNote($content) . ")\n" . self::preview($content, '+ ');
    }

    /** Every changed line of the overwrite, with a little context. */
    private function overwriteMessage(string $rel, string $old, string $new): string
    {
        return "Overwrite existing file {$rel} (" . self::countLines($new) . ' lines, was ' . self::countLines($old)
             . self::controlNote($new) . ")\n" . implode("\n", TextDiff::unified($old, $new));
    }

    /**
     * Lines of a text, each prefixed. Every line is included unless $max is
     * given (approval prompts always show everything).
     */
    public static function preview(string $text, string $prefix, int $max = PHP_INT_MAX): string
    {
        $lines = explode("\n", rtrim(str_replace("\r\n", "\n", $text), "\n"));
        $shown = array_slice($lines, 0, $max);
        $out   = implode("\n", array_map(static fn(string $l): string => $prefix . $l, $shown));
        if (count($lines) > $max) {
            $out .= "\n  ... " . (count($lines) - $max) . ' more lines';
        }
        return $out;
    }

    /**
     * The number of lines in $text. A final line feed does not start another line.
     */
    public static function countLines(string $text): int
    {
        return $text === '' ? 0 : substr_count($text, "\n") + (str_ends_with($text, "\n") ? 0 : 1);
    }

    /** Warns in the prompt title when the text holds characters a terminal would not show. */
    public static function controlNote(string $text): string
    {
        return TerminalText::hasControlCharacters($text)
            ? '; WARNING: contains control characters, shown escaped'
            : '';
    }
}
