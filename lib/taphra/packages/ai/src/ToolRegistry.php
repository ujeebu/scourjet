<?php
namespace Taphra\Ai;

/**
 * Registry for AI tools.
 *
 * Auto-discovers tools from app/AiTools/ and allows manual registration.
 *
 * Usage:
 *   $registry = ToolRegistry::getInstance();
 *   $tools    = $registry->all();
 *   $tool     = $registry->get('get_weather');
 */
class ToolRegistry
{
    /** @var self|null */
    private static $instance = null;

    /** @var AiTool[] keyed by tool name */
    private $tools = [];

    /** @var bool */
    private $discovered = false;

    /**
     * The process-wide registry, created on first use.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Add a tool under its name, replacing any tool of the same name.
     */
    public function register(AiTool $tool): self
    {
        $this->tools[$tool->name()] = $tool;
        return $this;
    }

    /**
     * The tool with this name, or null. Runs discovery first when it has not run yet.
     */
    public function get(string $name): ?AiTool
    {
        $this->ensureDiscovered();
        return $this->tools[$name] ?? null;
    }

    /** @return AiTool[] */
    public function all(): array
    {
        $this->ensureDiscovered();
        return array_values($this->tools);
    }

    /**
     * Whether a tool with this name was registered or discovered.
     */
    public function has(string $name): bool
    {
        $this->ensureDiscovered();
        return isset($this->tools[$name]);
    }

    /**
     * Auto-discover the AiTool classes of the app: those declared in app/AiTools/ (loaded
     * here) or in the {APP_NAMESPACE}\AiTools namespace. Other AiTool classes, abstract
     * ones and ones whose constructor needs arguments are skipped; add those with register().
     */
    public function discover(): self
    {
        if (!defined('APP_PATH')) {
            return $this;
        }

        $toolsPath = APP_PATH . DIRECTORY_SEPARATOR . 'AiTools';
        if (!is_dir($toolsPath)) {
            return $this;
        }

        foreach (glob($toolsPath . DIRECTORY_SEPARATOR . '*.php') as $file) {
            require_once $file;
        }

        $folder    = realpath($toolsPath) . DIRECTORY_SEPARATOR;
        $namespace = defined('APP_NAMESPACE') && APP_NAMESPACE !== '' ? APP_NAMESPACE . '\\AiTools\\' : null;

        foreach (get_declared_classes() as $class) {
            if (!is_subclass_of($class, AiTool::class)) {
                continue;
            }
            $ref   = new \ReflectionClass($class);
            $file  = $ref->getFileName() !== false ? realpath($ref->getFileName()) : false;
            $inApp = ($file !== false && str_starts_with($file, $folder))
                || ($namespace !== null && str_starts_with($class, $namespace));
            $ctor  = $ref->getConstructor();
            if (!$inApp || !$ref->isInstantiable() || ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0)) {
                continue;
            }
            $tool = $ref->newInstance();
            $this->tools[$tool->name()] = $tool;
        }

        $this->discovered = true;
        return $this;
    }

    /**
     * Run discover() before the first lookup. Without APP_PATH or an app/AiTools/ folder
     * nothing is marked discovered, so the check runs again on the next lookup.
     */
    private function ensureDiscovered(): void
    {
        if (!$this->discovered) {
            $this->discover();
        }
    }
}
