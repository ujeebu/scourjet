<?php
namespace Taphra\Ai\Mcp;

/**
 * Marks a public controller method as an MCP prompt.
 *
 * `arguments` lists the prompt arguments, for example
 *   [['name' => 'id', 'description' => 'Post id', 'required' => true]]
 * The method receives the argument values and may return a string,
 * ['messages' => [...]] or a list of messages.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
class McpPrompt
{
    /**
     * Declared as #[McpPrompt(name: ..., description: ..., arguments: [...])] on the method.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $arguments = [],
        public readonly ?string $title = null
    ) {}
}
