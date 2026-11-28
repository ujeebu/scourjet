<?php
namespace Taphra\Ai\Mcp;

#[\Attribute(\Attribute::TARGET_METHOD)]
class McpPrompt
{
    public function __construct(
        public readonly string $name,
        public readonly string $description
    ) {}
}
