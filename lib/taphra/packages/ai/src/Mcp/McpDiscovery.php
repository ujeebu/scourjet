<?php
namespace Taphra\Ai\Mcp;

/**
 * Scans AppMcpController subclasses for #[McpTool], #[McpResource], #[McpPrompt]
 * native PHP 8 attributes and returns the MCP capability manifest.
 */
class McpDiscovery
{
    /** @var array */
    private $tools     = [];

    /** @var array */
    private $resources = [];

    /** @var array */
    private $prompts   = [];

    /** @var array  method name → callable */
    private $handlers  = [];

    public function discover(object $controller): self
    {
        $ref = new \ReflectionClass($controller);

        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $annotations = McpAnnotation::fromMethod($method);
            foreach ($annotations as $ann) {
                $handlerKey = $method->getName();
                $this->handlers[$handlerKey] = [$controller, $method->getName()];

                switch ($ann['type']) {
                    case 'tool':
                        $this->tools[] = [
                            'name'        => $ann['attrs']['name']        ?? $method->getName(),
                            'description' => $ann['attrs']['description'] ?? '',
                            'inputSchema' => $ann['attrs']['inputSchema']  ?? [],
                            '_handler'    => $handlerKey,
                        ];
                        break;
                    case 'resource':
                        $this->resources[] = [
                            'uri'         => $ann['attrs']['uri']         ?? '',
                            'name'        => $ann['attrs']['name']        ?? $method->getName(),
                            'description' => $ann['attrs']['description'] ?? '',
                            '_handler'    => $handlerKey,
                        ];
                        break;
                    case 'prompt':
                        $this->prompts[] = [
                            'name'        => $ann['attrs']['name']        ?? $method->getName(),
                            'description' => $ann['attrs']['description'] ?? '',
                            '_handler'    => $handlerKey,
                        ];
                        break;
                }
            }
        }

        return $this;
    }

    public function getTools(): array     { return $this->tools; }
    public function getResources(): array { return $this->resources; }
    public function getPrompts(): array   { return $this->prompts; }

    public function callHandler(string $handlerKey, array $params = [])
    {
        if (!isset($this->handlers[$handlerKey])) {
            throw new \Taphra\Ai\AiException("MCP handler not found: $handlerKey");
        }
        return ($this->handlers[$handlerKey])($params);
    }
}
