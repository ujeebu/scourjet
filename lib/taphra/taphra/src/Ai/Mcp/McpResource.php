<?php
namespace Taphra\Ai\Mcp;

#[\Attribute(\Attribute::TARGET_METHOD)]
class McpResource
{
    public function __construct(
        public readonly string $uri,
        public readonly string $name,
        public readonly string $description
    ) {}
}
