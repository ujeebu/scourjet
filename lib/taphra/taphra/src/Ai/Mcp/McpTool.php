<?php
namespace Taphra\Ai\Mcp;

#[\Attribute(\Attribute::TARGET_METHOD)]
class McpTool
{
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema = []
    ) {}
}
