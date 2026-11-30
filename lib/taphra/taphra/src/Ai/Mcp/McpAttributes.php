<?php
namespace Taphra\Ai\Mcp;

// Backward-compatibility shim. McpTool, McpResource and McpPrompt live in the
// taphra/ai package (packages/ai/src/Mcp/); loading them here keeps old
// require_once calls on this file working.
\class_exists(\Taphra\Ai\Mcp\McpTool::class);
\class_exists(\Taphra\Ai\Mcp\McpResource::class);
\class_exists(\Taphra\Ai\Mcp\McpPrompt::class);
