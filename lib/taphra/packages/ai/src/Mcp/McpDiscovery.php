<?php
namespace Taphra\Ai\Mcp;

/**
 * Scans objects for #[McpTool], #[McpResource] and #[McpPrompt] native
 * PHP 8 attributes and builds the MCP capability manifest.
 *
 * Each manifest entry carries a `_handler` key that callHandler() resolves.
 * The key is the PHP method name; when two discovered objects share a method
 * name the later one is keyed as "ClassName::method" so neither is lost.
 * Tools and prompts are unique by name and resources by URI: the first one
 * discovered wins and later duplicates are skipped.
 */
class McpDiscovery
{
    /** @var array<int, array<string, mixed>> */
    private $tools     = [];

    /** @var array<int, array<string, mixed>> */
    private $resources = [];

    /** @var array<int, array<string, mixed>> */
    private $prompts   = [];

    /** @var array<string, callable>  handler key => callable */
    private $handlers  = [];

    /** @var string[]  Human readable notes about skipped duplicates. */
    private array $skipped = [];

    /** @var array<string, string>  "tool:name" (or resource:uri, prompt:name) => "Class::method" that declared it */
    private array $sources = [];

    /**
     * Register the #[McpTool], #[McpResource] and #[McpPrompt] methods of $controller (public,
     * non-static ones). A tool or prompt whose name, or a resource whose URI, is already known
     * is skipped and noted in skipped().
     */
    public function discover(object $controller): self
    {
        $ref = new \ReflectionClass($controller);

        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }
            foreach (McpAnnotation::fromMethod($method) as $ann) {
                $this->register(
                    $ann['type'],
                    $ann['attrs'],
                    [$controller, $method->getName()],
                    $method->getName(),
                    $ref->getName()
                );
            }
        }

        return $this;
    }

    /**
     * Copy every capability of another discovery into this one.
     * Duplicates follow the same first-wins rule as discover().
     */
    public function merge(McpDiscovery $other): self
    {
        foreach (['tool' => $other->tools, 'resource' => $other->resources, 'prompt' => $other->prompts] as $type => $entries) {
            foreach ($entries as $entry) {
                $key      = $entry['_handler'];
                $callable = $other->handlers[$key] ?? null;
                if ($callable === null) {
                    continue;
                }
                $method = is_array($callable) && is_string($callable[1] ?? null)
                    ? $callable[1]
                    : (str_contains($key, '::') ? substr($key, strrpos($key, ':') + 1) : $key);
                $class  = is_array($callable) && is_object($callable[0]) ? get_class($callable[0]) : 'merged';
                unset($entry['_handler']);
                $this->register($type, $entry, $callable, $method, $class);
            }
        }
        return $this;
    }

    /** The tool entries, each with its _handler key. */
    public function getTools(): array     { return $this->tools; }
    /** The resource entries, each with its _handler key. */
    public function getResources(): array { return $this->resources; }
    /** The prompt entries, each with its _handler key. */
    public function getPrompts(): array   { return $this->prompts; }

    /** @return string[] notes about duplicates that were skipped */
    public function skipped(): array      { return $this->skipped; }

    /**
     * Whether nothing was discovered: no tool, no resource and no prompt.
     */
    public function isEmpty(): bool
    {
        return $this->tools === [] && $this->resources === [] && $this->prompts === [];
    }

    /**
     * The tool entry with this MCP name, or null.
     */
    public function findTool(string $name): ?array
    {
        foreach ($this->tools as $t) {
            if ($t['name'] === $name) {
                return $t;
            }
        }
        return null;
    }

    /**
     * The resource entry with exactly this URI, or null.
     */
    public function findResource(string $uri): ?array
    {
        foreach ($this->resources as $r) {
            if ($r['uri'] === $uri) {
                return $r;
            }
        }
        return null;
    }

    /**
     * The prompt entry with this name, or null.
     */
    public function findPrompt(string $name): ?array
    {
        foreach ($this->prompts as $p) {
            if ($p['name'] === $name) {
                return $p;
            }
        }
        return null;
    }

    /**
     * Call the method behind an entry's _handler key with $params and return what it returns.
     * Exceptions thrown by the method are not caught here.
     *
     * @return mixed
     * @throws \Taphra\Ai\AiException When no handler has this key
     */
    public function callHandler(string $handlerKey, array $params = [])
    {
        if (!isset($this->handlers[$handlerKey])) {
            throw new \Taphra\Ai\AiException("MCP handler not found: $handlerKey");
        }
        return ($this->handlers[$handlerKey])($params);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $attrs
     */
    private function register(string $type, array $attrs, callable $callable, string $method, string $class): void
    {
        $entry = match ($type) {
            'tool'     => $this->toolEntry($attrs, $method),
            'resource' => $this->resourceEntry($attrs, $method),
            'prompt'   => $this->promptEntry($attrs, $method),
            default    => null,
        };
        if ($entry === null) {
            return;
        }

        $duplicate = match ($type) {
            'tool'     => $this->findTool($entry['name']) !== null,
            'resource' => $this->findResource($entry['uri']) !== null,
            'prompt'   => $this->findPrompt($entry['name']) !== null,
        };
        $label = $type === 'resource' ? $entry['uri'] : $entry['name'];
        if ($duplicate) {
            // The same method found again (a controller discovered on its own
            // and through another controller that registers it) is no clash.
            if (($this->sources["{$type}:{$label}"] ?? null) !== "{$class}::{$method}") {
                $this->skipped[] = "Duplicate MCP {$type} '{$label}' in {$class}::{$method} was skipped.";
            }
            return;
        }
        $this->sources["{$type}:{$label}"] = "{$class}::{$method}";

        $entry['_handler'] = $this->handlerKey($callable, $method, $class);

        match ($type) {
            'tool'     => $this->tools[]     = $entry,
            'resource' => $this->resources[] = $entry,
            'prompt'   => $this->prompts[]   = $entry,
        };
    }

    /**
     * Store $callable under a free handler key and return that key: the method name, else
     * "Class::method", else "Class::method#2", "#3" ... The same callable stored again gets its
     * existing key back.
     */
    private function handlerKey(callable $callable, string $method, string $class): string
    {
        $candidates = [$method, $class . '::' . $method];
        foreach ($candidates as $key) {
            if (!isset($this->handlers[$key])) {
                $this->handlers[$key] = $callable;
                return $key;
            }
            if ($this->handlers[$key] === $callable) {
                return $key;
            }
        }
        // Same class discovered twice through different instances.
        $i = 2;
        while (isset($this->handlers["{$class}::{$method}#{$i}"])) {
            $i++;
        }
        $key = "{$class}::{$method}#{$i}";
        $this->handlers[$key] = $callable;
        return $key;
    }

    /**
     * The tool entry for these attribute values: the name defaults to the method name and the
     * input schema to none; title, outputSchema and annotations are kept when set.
     */
    private function toolEntry(array $attrs, string $method): array
    {
        $entry = [
            'name'        => (string) ($attrs['name'] ?? $method),
            'description' => (string) ($attrs['description'] ?? ''),
            'inputSchema' => is_array($attrs['inputSchema'] ?? null) ? $attrs['inputSchema'] : [],
        ];
        if (!empty($attrs['title'])) {
            $entry['title'] = (string) $attrs['title'];
        }
        if (!empty($attrs['outputSchema']) && is_array($attrs['outputSchema'])) {
            $entry['outputSchema'] = $attrs['outputSchema'];
        }
        if (!empty($attrs['annotations']) && is_array($attrs['annotations'])) {
            $entry['annotations'] = $attrs['annotations'];
        }
        return $entry;
    }

    /**
     * The resource entry for these attribute values: uri, name (default: the method name),
     * description, and mimeType and title when set.
     */
    private function resourceEntry(array $attrs, string $method): array
    {
        $entry = [
            'uri'         => (string) ($attrs['uri'] ?? ''),
            'name'        => (string) ($attrs['name'] ?? $method),
            'description' => (string) ($attrs['description'] ?? ''),
        ];
        if (!empty($attrs['mimeType'])) {
            $entry['mimeType'] = (string) $attrs['mimeType'];
        }
        if (!empty($attrs['title'])) {
            $entry['title'] = (string) $attrs['title'];
        }
        return $entry;
    }

    /**
     * The prompt entry for these attribute values: name (default: the method name),
     * description, title when set, and the arguments in MCP form (see normaliseArguments()).
     */
    private function promptEntry(array $attrs, string $method): array
    {
        $entry = [
            'name'        => (string) ($attrs['name'] ?? $method),
            'description' => (string) ($attrs['description'] ?? ''),
        ];
        if (!empty($attrs['title'])) {
            $entry['title'] = (string) $attrs['title'];
        }
        $arguments = self::normaliseArguments(is_array($attrs['arguments'] ?? null) ? $attrs['arguments'] : []);
        if ($arguments !== []) {
            $entry['arguments'] = $arguments;
        }
        return $entry;
    }

    /**
     * Accepts [['name' => 'id', 'description' => '...', 'required' => true]],
     * ['id', 'slug'] or ['id' => 'Post id'].
     *
     * @return array<int, array{name:string, description?:string, required?:bool}>
     */
    private static function normaliseArguments(array $arguments): array
    {
        $out = [];
        foreach ($arguments as $key => $arg) {
            if (is_array($arg) && isset($arg['name'])) {
                $item = ['name' => (string) $arg['name']];
                if (isset($arg['description'])) {
                    $item['description'] = (string) $arg['description'];
                }
                if (isset($arg['required'])) {
                    $item['required'] = (bool) $arg['required'];
                }
                $out[] = $item;
            } elseif (is_string($arg) && is_int($key)) {
                $out[] = ['name' => $arg];
            } elseif (is_string($arg) && is_string($key)) {
                $out[] = ['name' => $key, 'description' => $arg];
            }
        }
        return $out;
    }
}
