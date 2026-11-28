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

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function register(AiTool $tool): self
    {
        $this->tools[$tool->name()] = $tool;
        return $this;
    }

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

    public function has(string $name): bool
    {
        $this->ensureDiscovered();
        return isset($this->tools[$name]);
    }

    /**
     * Auto-discover all AiTool subclasses in app/AiTools/.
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

        foreach (get_declared_classes() as $class) {
            if (is_subclass_of($class, AiTool::class) && !(new \ReflectionClass($class))->isAbstract()) {
                $tool = new $class();
                $this->tools[$tool->name()] = $tool;
            }
        }

        $this->discovered = true;
        return $this;
    }

    private function ensureDiscovered(): void
    {
        if (!$this->discovered) {
            $this->discover();
        }
    }
}
