<?php
namespace Taphra\Ai;

/**
 * Prompt template — loads .prompt.php files from a configured directory.
 *
 * Usage:
 *   $messages = Prompt::load('summarise-article')
 *       ->with(['article' => $text, 'language' => 'French'])
 *       ->toMessages();
 *
 *   AI::provider()->complete($messages);
 *
 * A .prompt.php file must return an anonymous class extending Prompt:
 *
 *   return new class extends Prompt {
 *     public function system(): string { return 'You are a translator.'; }
 *     public function user(): string   { return 'Translate: {text}'; }
 *   };
 *
 * ── Standalone usage ─────────────────────────────────────────────────────────
 *
 *   Prompt::setPromptsPath('/path/to/app/Prompts');
 *
 * ── Inside Taphra framework ─────────────────────────────────────────────────
 *   Wired automatically in bootstrap.php using APP_PATH.
 */
abstract class Prompt
{
    /** @var array<string, mixed> */
    protected $vars = [];

    /** @var string|null */
    private static $promptsPath = null;

    /**
     * Set the directory where .prompt.php files are stored.
     * The framework wires this in bootstrap.php; standalone callers set it manually.
     */
    public static function setPromptsPath(string $path): void
    {
        self::$promptsPath = $path;
    }

    /**
     * Load a prompt template by name.
     * The file is named <name>.prompt.php inside the configured prompts directory.
     */
    public static function load(string $name): self
    {
        if (self::$promptsPath === null && class_exists('Taphra\\PackageWiring')) {
            // Framework bootstrap wiring; absent when the package is used alone.
            \Taphra\PackageWiring::applyTo(self::class);
        }
        $basePath = self::$promptsPath;

        if ($basePath === null) {
            if (defined('APP_PATH')) {
                $basePath = APP_PATH . DIRECTORY_SEPARATOR . 'Prompts';
            } else {
                throw new AiException(
                    "Prompts path not configured. Call Prompt::setPromptsPath() or define APP_PATH."
                );
            }
        }

        $file = $basePath . DIRECTORY_SEPARATOR . "{$name}.prompt.php";

        if (!file_exists($file)) {
            throw new AiException("Prompt file not found: $file");
        }

        $prompt = require $file;

        if (!$prompt instanceof self) {
            throw new AiException("Prompt file must return an instance of " . self::class . ": $file");
        }

        return $prompt;
    }

    /**
     * Bind variables for interpolation.
     *
     * Replaces {variable_name} placeholders in system() and user() strings.
     */
    public function with(array $vars): self
    {
        $this->vars = array_merge($this->vars, $vars);
        return $this;
    }

    /**
     * Build the messages array for direct use with a provider.
     *
     * @return array<array{role: string, content: string}>
     */
    public function toMessages(): array
    {
        $messages = [];

        $system = $this->interpolate($this->system());
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }

        $user = $this->interpolate($this->user());
        if ($user !== '') {
            $messages[] = ['role' => 'user', 'content' => $user];
        }

        return $messages;
    }

    /**
     * Render the fully-interpolated user prompt as a plain string.
     */
    public function render(): string
    {
        return $this->interpolate($this->user());
    }

    // ── Override in subclasses ────────────────────────────────────────────────

    public function system(): string
    {
        return '';
    }

    /**
     * The user message template. {name} placeholders are filled from with(); a placeholder
     * with no value is left as it is.
     */
    abstract public function user(): string;

    /**
     * Declare expected variable names and their descriptions (for docs/validation).
     * @return array<string, string>
     */
    public function variables(): array
    {
        return [];
    }

    // ── Interpolation ─────────────────────────────────────────────────────────

    private function interpolate(string $template): string
    {
        return preg_replace_callback('/\{(\w+)\}/', function (array $m) {
            return array_key_exists($m[1], $this->vars)
                ? (string) $this->vars[$m[1]]
                : $m[0]; // leave unresolved placeholders unchanged
        }, $template);
    }
}
