<?php
namespace Taphra\Ai\Mcp;

/**
 * Marks a public controller method as an MCP resource.
 *
 * The method receives ['uri' => $uri] and may return a string, an array
 * (sent as JSON), or ['contents' => [['text' => ...], ...]].
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
class McpResource
{
    /**
     * Declared as #[McpResource(uri: ..., name: ..., description: ...)] on the method.
     */
    public function __construct(
        public readonly string $uri,
        public readonly string $name,
        public readonly string $description,
        public readonly ?string $mimeType = null,
        public readonly ?string $title = null
    ) {}
}
