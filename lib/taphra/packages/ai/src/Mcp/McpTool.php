<?php
namespace Taphra\Ai\Mcp;

/**
 * Marks a public controller method as an MCP tool.
 *
 *   #[McpTool(name: 'get_post', description: 'Fetch a post by id',
 *             inputSchema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]])]
 *   public function getPost(array $params): array { ... }
 *
 * `title`, `outputSchema` and `annotations` are optional MCP tool fields
 * (protocol 2025-06-18 and later). When `outputSchema` is set the method
 * must return an associative array that matches it.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
class McpTool
{
    /**
     * Declared as #[McpTool(name: ..., description: ..., inputSchema: [...])] on the method.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema = [],
        public readonly ?string $title = null,
        public readonly array $outputSchema = [],
        public readonly array $annotations = []
    ) {}
}
